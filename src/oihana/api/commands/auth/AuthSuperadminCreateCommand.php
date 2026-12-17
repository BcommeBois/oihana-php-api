<?php

namespace oihana\api\commands\auth ;

use DateInvalidTimeZoneException;
use DateMalformedStringException;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\enums\RoleName;
use oihana\arango\auth\traits\models\RolesModelTrait;
use oihana\arango\auth\traits\edges\UserHasRolesTrait;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use oihana\exceptions\BindException;
use oihana\exceptions\http\Error409;
use oihana\exceptions\UnsupportedOperationException;
use oihana\zitadel\schema\constants\Zitadel;
use oihana\zitadel\traits\ZitadelClientTrait;

use org\iso\Iso8601Format;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use ReflectionException;
use RuntimeException;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use org\schema\constants\Prop;
use org\schema\constants\Schema;

use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\InvitationStatus;
use xyz\oihana\schema\constants\UserStatus;

use function oihana\api\helpers\zitadel\zitadelStateIsActive;
use function oihana\api\helpers\zitadel\zitadelStateIsDisabled;

/**
 * Provisions a superadmin user.
 *
 * Bootstraps the very first holder of the canonical superadmin role.
 * Idempotent : if any user already holds the role, the command
 * short-circuits silently (so it can be safely chained from
 * `auth:setup`). It therefore cannot add a *second* superadmin — promote
 * additional users through the REST API / admin UI instead.
 *
 * Steps :
 *
 * 1. Ask for the email (or read it from `--email`).
 * 2. Look up the matching Zitadel user ; create one when missing
 *    (interactive `--no-zitadel` skips this branch entirely for
 *    setups without OIDC).
 * 3. Insert the Arango user document — or patch an existing match
 *    to materialise `activated`, `firstLoginAt`, `status`,
 *    `invitationStatus`, `loginsCount` and the Zitadel `identifier`
 *    when they are missing. `maxLevel` is recomputed automatically
 *    by `UserMaxLevelResolver` once the `user_has_roles` edge is
 *    inserted in step 4.
 * 4. Attach the canonical superadmin role via the
 *    `user_has_roles` edge.
 *
 * Without the superadmin role or the `user_has_roles` model, the command
 * refuses before any write. It ends in failure whenever the role could not
 * be attached, so a scripted bootstrap never reports a superadmin nobody holds.
 *
 * The canonical superadmin role name is injected via
 * `$init[ self::SUPERADMIN_ROLE_NAME ]` (defaults to `'superadmin'`)
 * so a project can rename the role without forking the command.
 *
 * Usage :
 *
 * ```shell
 * # Fully interactive
 * bin/console.php command:auth:superadmin:create
 *
 * # Non-interactive (CI / scripted bootstrap)
 * bin/console.php command:auth:superadmin:create \
 *     --email=admin@example.com --given-name=Marc --family-name=Alcaraz --yes
 *
 * # Skip the Zitadel branch (local-only install, no OIDC)
 * bin/console.php command:auth:superadmin:create --no-zitadel
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthSuperadminCreateCommand extends Kernel
{
    /**
     * Creates a new AuthSuperadminCreateCommand instance.
     *
     * @param string|null    $name
     * @param Container|null $container
     * @param array          $init
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeRolesModel    ( $init , $container ) ;
        $this->initializeUsersModel    ( $init , $container ) ;
        $this->initializeUserHasRoles  ( $init , $container ) ;
        $this->initializeZitadelClient ( $init , $container ) ;

        $this->superadminRoleName = (string) ( $init[ self::SUPERADMIN_ROLE_NAME ] ?? RoleName::SUPERADMIN ) ;
    }

    use RolesModelTrait     ,
        UserHasRolesTrait   ,
        UsersModelTrait     ,
        ZitadelClientTrait  ;

    public const string OPTION_EMAIL       = 'email' ;
    public const string OPTION_FAMILY_NAME = 'family-name' ;
    public const string OPTION_FORCE       = 'force' ;
    public const string OPTION_GIVEN_NAME  = 'given-name' ;
    public const string OPTION_NO_ZITADEL  = 'no-zitadel' ;
    public const string OPTION_YES         = 'yes' ;

    /**
     * `$init` key carrying the canonical superadmin role name. The
     * command looks the role up in `roles` by `name` and assigns it to
     * the bootstrap user. Defaults to `'superadmin'`.
     */
    public const string SUPERADMIN_ROLE_NAME = 'superadminRoleName' ;
    
    /**
     * The canonical superadmin role name. Hydrated from
     * `$init[ self::SUPERADMIN_ROLE_NAME ]`.
     */
    public string $superadminRoleName = RoleName::SUPERADMIN ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_EMAIL ,
            shortcut    : 'e' ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Email of the superadmin to provision (interactive prompt when omitted).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_GIVEN_NAME ,
            shortcut    : 'g' ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'First name (interactive prompt when omitted).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_FAMILY_NAME ,
            shortcut    : 'f' ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Last name (interactive prompt when omitted).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_NO_ZITADEL ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Skip the Zitadel resolve / create step (use for installs without OIDC).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_FORCE ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Provision the superadmin even when the matched Zitadel account is disabled (locked / inactive / deleted).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Skip the interactive Zitadel-creation confirmation prompt.'
        ) ;
    }

    /**
     * Executes the current command.
     *
     * @param InputInterface  $input
     * @param OutputInterface $output
     *
     * @return int
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws ArangoException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Auth Superadmin Create' ) ;

        // ---- Skip if a superadmin already exists

        $superadminRole = $this->rolesModel->get([ Arango::KEY => Schema::NAME , Arango::VALUE => $this->superadminRoleName ]) ;

        if( $superadminRole && $this->userHasRoles?->existEdgeTo( $superadminRole->_key ) )
        {
            $io->writeln( '  <comment>·</comment> A superadmin user already exists. Skipping.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        // ---- Refuse before any write when the role cannot be attached

        if( !$superadminRole || !$this->userHasRoles )
        {
            $io->error( !$superadminRole
                ? "The `$this->superadminRoleName` role is missing from the roles collection — import the seeds first."
                : 'The user_has_roles model is not wired — the superadmin role cannot be attached.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        // ---- Resolve identity (CLI options first, interactive fallback)

        $email      = (string) ( $input->getOption( self::OPTION_EMAIL       ) ?? '' ) ;
        $givenName  = (string) ( $input->getOption( self::OPTION_GIVEN_NAME  ) ?? '' ) ;
        $familyName = (string) ( $input->getOption( self::OPTION_FAMILY_NAME ) ?? '' ) ;
        $noZitadel  = (bool)     $input->getOption( self::OPTION_NO_ZITADEL ) ;
        $yes        = (bool)     $input->getOption( self::OPTION_YES         ) ;
        $force      = (bool)     $input->getOption( self::OPTION_FORCE       ) ;

        if( $email === '' )
        {
            $email = (string) $io->ask( 'Superadmin email' , null , function( ?string $value ) :string
            {
                $value = strtolower( trim( $value ?? '' ) ) ;

                if( !filter_var( $value , FILTER_VALIDATE_EMAIL ) )
                {
                    throw new RuntimeException( 'Invalid email address.' ) ;
                }

                return $value ;
            }) ;
        }
        else
        {
            $email = strtolower( trim( $email ) ) ;
        }

        if( $email === '' )
        {
            $io->warning( 'Skipping superadmin creation (missing email).' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        // ---- Resolve Zitadel user

        $zitadelId    = null ;
        $matchedState = null ;

        if( !$noZitadel && $this->zitadelClient )
        {
            [ $zitadelId , $givenName , $familyName , $matchedState ] = $this->resolveZitadel( $io , $email , $givenName , $familyName , $yes ) ;

            // ---- Refuse to bootstrap a superadmin onto a disabled account.
            //
            // When the email matched a pre-existing Zitadel account that has
            // been locked / deactivated / deleted, the resulting superadmin
            // could never log in — a "phantom admin" that silently locks the
            // install out. Block unless the operator explicitly forces it.
            // A merely not-yet-activated account (INITIAL) or a freshly
            // created one is fine: the invitation flow will activate it.
            if( zitadelStateIsDisabled( $matchedState ) && !$force )
            {
                $io->error
                ([
                    "The Zitadel account for \"$email\" is disabled (state=$matchedState).",
                    'It cannot log in, so it would become an unusable superadmin and may lock you out of the install.',
                    'Re-enable the account in Zitadel, or pass --force to provision it anyway.',
                ]) ;

                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }
        }
        elseif( $noZitadel )
        {
            $io->writeln( '  <comment>·</comment> Zitadel step skipped (--no-zitadel).' ) ;
        }
        else
        {
            $io->writeln( '  <comment>·</comment> Zitadel client not available. Creating local user only.' ) ;
        }

        if( $givenName === '' )
        {
            $givenName = (string) $io->ask( 'First name' ) ;
        }

        if( $familyName === '' )
        {
            $familyName = (string) $io->ask( 'Last name' ) ;
        }

        if( $givenName === '' || $familyName === '' )
        {
            $io->warning( 'Skipping superadmin creation (missing info).' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        // ---- Create or update ArangoDB user, then assign role

        $userKey = $this->upsertUser( $io , $email , $givenName , $familyName , $zitadelId ) ;

        if( !$userKey )
        {
            $io->error( "The user $email could not be read back from ArangoDB — the superadmin role is not attached." ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        try
        {
            $this->userHasRoles->insertEdge( $userKey , $superadminRole->_key ) ;
            $io->writeln( "  <info>✓</info> Superadmin role assigned to <comment>$email</comment>" ) ;
        }
        catch( Error409 )
        {
            $io->writeln( "  <comment>·</comment> Superadmin role already assigned" ) ;
        }
        catch( Throwable $e )
        {
            $io->writeln( '  <error>✗</error> Error assigning role: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    // =========================================================================
    // Protected
    // =========================================================================

    /**
     * Resolves or creates the Zitadel user matching the given email.
     * Returns the tuple `[ zitadelId, givenName, familyName ]` — every
     * member may stay null/empty when the OIDC user is unknown and no
     * creation was requested.
     *
     * @param SymfonyStyle $io
     * @param string       $email
     * @param string       $givenName  Pre-filled value (CLI option) — preserved when set.
     * @param string       $familyName Pre-filled value (CLI option) — preserved when set.
     * @param bool         $yes        Skip the interactive confirmation prompt.
     *
     * @return array{0: string|null, 1: string, 2: string, 3: string|null} The
     *         tuple `[ zitadelId, givenName, familyName, matchedState ]`.
     *         `matchedState` is the Zitadel `state` of a pre-existing account
     *         matched by email (e.g. `USER_STATE_LOCKED`), or `null` when the
     *         user was not found or was freshly created.
     */
    protected function resolveZitadel( SymfonyStyle $io , string $email , string $givenName , string $familyName , bool $yes ) :array
    {
        $io->writeln( "  Searching Zitadel for <comment>$email</comment>..." ) ;

        $zitadelUser = $this->zitadelClient->findUserByEmail( $email ) ;

        if( $zitadelUser )
        {
            $zitadelId  = $zitadelUser->id ?? null ;
            $givenName  = $givenName  !== '' ? $givenName  : (string) ( $zitadelUser->human->profile->firstName ?? '' ) ;
            $familyName = $familyName !== '' ? $familyName : (string) ( $zitadelUser->human->profile->lastName  ?? '' ) ;

            $io->writeln( "  <info>✓</info> Found in Zitadel: <comment>$givenName $familyName</comment> (ID: $zitadelId)" ) ;

            // Sanity check — warn loudly if the user cannot log in yet.
            // Zitadel states come as strings like `USER_STATE_ACTIVE`,
            // `USER_STATE_INITIAL`, `USER_STATE_LOCKED`, etc. A disabled
            // state is rejected upstream in execute() (unless --force).
            $state = (string) ( $zitadelUser->state ?? '' ) ;

            if( $state !== '' && !zitadelStateIsActive( $state ) )
            {
                $io->warning
                (
                    "Zitadel reports state=$state for this user — they may not be able to log in until the state becomes ACTIVE. "
                  . 'Check the Zitadel console (typical causes: INITIAL = needs first password, LOCKED = disabled by admin).'
                ) ;
            }
            elseif( $state !== '' )
            {
                $io->writeln( "  <info>✓</info> Zitadel state: <comment>$state</comment>" ) ;
            }

            return [ $zitadelId , $givenName , $familyName , $state ] ;
        }

        $io->writeln( '  <comment>·</comment> Not found in Zitadel.' ) ;

        if( $givenName === '' )
        {
            $givenName = (string) $io->ask( 'First name' ) ;
        }

        if( $familyName === '' )
        {
            $familyName = (string) $io->ask( 'Last name' ) ;
        }

        $zitadelId = null ;

        if( $givenName !== '' && $familyName !== '' && ( $yes || $io->confirm( 'Create this user in Zitadel?' ) ) )
        {
            $created = $this->zitadelClient->createUser( $email , $givenName , $familyName ) ;

            if( $created )
            {
                $zitadelId = $created->{ Zitadel::USER_ID } ?? null ;
                $io->writeln( "  <info>✓</info> User created in Zitadel (ID: $zitadelId)" ) ;
            }
            else
            {
                $io->writeln( '  <error>✗</error> Failed to create user in Zitadel' ) ;
            }
        }

        // Not-found / freshly-created path carries no pre-existing state.
        return [ $zitadelId , $givenName , $familyName , null ] ;
    }

    /**
     * Inserts the Arango user document or patches an existing match
     * with the missing lifecycle fields. Returns the user `_key` for
     * the role-assignment step that follows.
     *
     * Superadmins provisioned through this command already have (or
     * will have) a Zitadel password — they are considered fully
     * activated out of the gate. Stamping `activated = true` and
     * `firstLoginAt = now` avoids the silent mismatch that would
     * otherwise cause `/password-reset` (public) to skip them until
     * their first OIDC callback.
     *
     * The lifecycle fields introduced by the U1.8 phase
     * (`status`, `invitationStatus`, `loginsCount`) are stamped at
     * creation so the freshly provisioned superadmin clears the
     * authentication gate on its very first login. Without these
     * defaults, `status` would read as `null` and the gate would
     * reject the session with `account_disabled`.
     *
     * @param SymfonyStyle $io
     * @param string       $email
     * @param string       $givenName
     * @param string       $familyName
     * @param string|null  $zitadelId
     *
     * @return string|null The Arango `_key` of the user document, or null on failure.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws ArangoException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    protected function upsertUser( SymfonyStyle $io , string $email , string $givenName , string $familyName , ?string $zitadelId ) :?string
    {
        $now = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;

        $existing = $this->usersModel->get([ Arango::KEY => Prop::EMAIL , Arango::VALUE => $email ]) ;

        if( $existing )
        {
            $io->writeln( "  <comment>·</comment> User <comment>$email</comment> already exists in ArangoDB" ) ;

            $patch = [] ;

            if( $zitadelId && empty( $existing->identifier ) )
            {
                $patch[ Prop::IDENTIFIER ] = $zitadelId ;
            }

            if( ( $existing->activated ?? false ) !== true )
            {
                $patch[ User::ACTIVATED ] = true ;
            }

            if( empty( $existing->firstLoginAt ) )
            {
                $patch[ User::FIRST_LOGIN_AT ] = $existing->lastLogin ?? $existing->created ?? $now ;
            }

            if( empty( $existing->status ) )
            {
                $patch[ User::STATUS ] = UserStatus::ACTIVE ;
            }

            if( empty( $existing->invitationStatus ) )
            {
                $patch[ User::INVITATION_STATUS ] = InvitationStatus::ACCEPTED ;
            }

            if( !isset( $existing->loginsCount ) )
            {
                $patch[ User::LOGINS_COUNT ] = 0 ;
            }

            if( !empty( $patch ) )
            {
                $this->usersModel->update
                ([
                    Arango::KEY   => Schema::_KEY ,
                    Arango::VALUE => $existing->_key ,
                    Arango::DOC   => $patch ,
                ]) ;

                $io->writeln( '  <info>✓</info> Updated fields: <comment>' . implode( ', ' , array_keys( $patch ) ) . '</comment>' ) ;
            }

            return (string) ( $existing->_key ?? '' ) ?: null ;
        }

        $doc =
        [
            Prop::GIVEN_NAME        => $givenName ,
            Prop::FAMILY_NAME       => $familyName ,
            Prop::EMAIL             => $email ,
            User::ACTIVATED         => true ,
            User::FIRST_LOGIN_AT    => $now ,
            User::INVITATION_STATUS => InvitationStatus::ACCEPTED ,
            User::LOGINS_COUNT      => 0 ,
            User::STATUS            => UserStatus::ACTIVE ,
        ] ;

        if( $zitadelId )
        {
            $doc[ Prop::IDENTIFIER ] = $zitadelId ;
        }

        $this->usersModel->insert([ Arango::DOC => $doc ]) ;

        $io->writeln( "  <info>✓</info> User <comment>$email</comment> created in ArangoDB" . ( $zitadelId ? " (identifier: $zitadelId)" : '' ) ) ;

        $created = $this->usersModel->get([ Arango::KEY => Prop::EMAIL , Arango::VALUE => $email ]) ;

        return (string) ( $created->_key ?? '' ) ?: null ;
    }
}
