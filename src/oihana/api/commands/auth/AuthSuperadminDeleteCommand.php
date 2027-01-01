<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use Exception;

use oihana\arango\auth\traits\models\AuditLogsModelTrait;
use oihana\arango\auth\traits\models\InvitationsModelTrait;
use oihana\arango\auth\traits\models\RolesModelTrait;
use oihana\api\commands\traits\EagerServicesTrait;
use oihana\api\controllers\auth\traits\SessionsRevokerTrait;
use oihana\api\enums\AuditResource;
use oihana\api\enums\RoleName;
use oihana\api\middlewares\traits\AuditRetentionTrait;
use oihana\arango\auth\traits\edges\UserHasRolesTrait;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\enums\Arango;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\zitadel\traits\ZitadelClientTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use RuntimeException;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use xyz\oihana\schema\constants\JwtClaim;
use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\constants\SessionRevocationReason;
use xyz\oihana\schema\enumerations\AuditActionType;

use org\schema\constants\Schema;

use function oihana\auth\jwt\helpers\decodeJwtClaims;
use function oihana\commands\helpers\askSecret;

/**
 * Break-glass deletion of a superadmin user.
 *
 * Bypasses the API guard `superadmin_immutable_via_api` (which refuses
 * every public-API mutation on a user holding the `superadmin` role)
 * and performs the destructive cascade that `DELETE /users/{id}` would
 * normally run :
 *
 * - cancel any pending invitation targeting the user ;
 * - revoke and anonymise every session bound to the user ;
 * - delete the user from Zitadel (best-effort — the run continues if
 *   the OIDC side is already gone or unreachable) ;
 * - delete the Arango user document — the model's `afterDelete`
 *   signal cascades the cleanup to `user_has_roles` and
 *   `user_has_permissions` edges plus the Casbin `rbac` collection, once
 *   the services of the {@see EagerServicesTrait::EAGERS} init key are
 *   resolved : they wire the listeners, as the HTTP entry point does at
 *   boot. Without that key, the console wires none of them.
 *
 * The command is reserved for the legitimate cases where a superadmin
 * really must be removed — typically a former employee, a compromised
 * account, or a duplicated bootstrap account during a migration. Every
 * run produces a single audit log entry that records the actor, the
 * target, the IP, the free-text reason and the outcome ; the audit row
 * is written **before** any destructive step so a partial cascade
 * (Zitadel down, Arango lock, …) still leaves a forensic trace. With
 * {@see self::PURGE_AFTER}, a number of days, that entry is removed by
 * the TTL index of the audit ; without it, it is kept for ever.
 *
 * Authentication :
 *
 * - The command asks for the actor token, without showing it. It is
 *   **never** read from the command line : it would leak through
 *   `ps aux` and the shell history.
 * - A script gives it in the environment variable
 *   `SUPERADMIN_ACTOR_TOKEN`, loaded from a vault. Nothing is then asked.
 * - The token is decoded locally to extract the `sub` claim ; the
 *   matching Arango user is then verified to be an active member of
 *   the `superadmin` role. Signature verification is skipped — this
 *   command runs on the API host where the operator already has shell
 *   access ; the actor identity check is a coherence verification, not
 *   a hardened authentication boundary.
 *
 * Usage :
 *
 * ```shell
 * # Preview without writing
 * bin/console.php command:auth:superadmin:delete --user-key=100003 \
 *     --reason="Départ X — turnover Q2 2026" --dry-run
 *
 * # Apply
 * bin/console.php command:auth:superadmin:delete --user-key=100003 \
 *     --reason="Départ X — turnover Q2 2026" --yes
 *
 * # Skip the Zitadel step (OIDC already cleaned)
 * bin/console.php command:auth:superadmin:delete --user-key=100003 \
 *     --reason="Compte Zitadel déjà supprimé" --no-zitadel --yes
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthSuperadminDeleteCommand extends Kernel
{
    use AuditLogsModelTrait    ,
        AuditRetentionTrait    ,
        EagerServicesTrait     ,
        InvitationsModelTrait  ,
        RolesModelTrait        ,
        SessionsRevokerTrait   ,
        UserHasRolesTrait      ,
        UsersModelTrait        ,
        ZitadelClientTrait     ;

    public const string OPTION_DRY_RUN    = 'dry-run' ;
    public const string OPTION_NO_ZITADEL = 'no-zitadel' ;
    public const string OPTION_REASON     = 'reason' ;
    public const string OPTION_USER_KEY   = 'user-key' ;
    public const string OPTION_YES        = 'yes' ;

    /**
     * Environment variable carrying the actor's superadmin JWT, for a
     * script : without it, the command asks for the token. Never read the
     * token from `argv` — it would leak through `ps aux` / shell history.
     */
    public const string ENV_ACTOR_TOKEN = 'SUPERADMIN_ACTOR_TOKEN' ;

    /**
     * Stable event name for the audit log. Single sink for every
     * break-glass deletion of a superadmin via this command.
     */
    public const string AUDIT_EVENT = 'superadmin.deleted_via_cli' ;

    /**
     * `$init` key carrying the canonical superadmin role name. The
     * actor and the target are both validated against this role.
     * Defaults to `'superadmin'`.
     */
    public const string SUPERADMIN_ROLE_NAME = 'superadminRoleName' ;

    private const string AUDIT_FIELD_EVENT   = 'event' ;
    private const string AUDIT_FIELD_OUTCOME = 'outcome' ;
    private const string AUDIT_FIELD_REASON  = 'reason' ;
    private const string AUDIT_FIELD_ACTOR   = 'actor' ;
    private const string AUDIT_FIELD_TARGET  = 'target' ;

    /**
     * The field the failure of a deletion is written in, on its audit row.
     */
    public const string AUDIT_FIELD_ERROR_MESSAGE = 'errorMessage' ;

    /**
     * The `method` of the audit row : the deletion goes through the console, not through HTTP.
     */
    private const string AUDIT_METHOD = 'CLI' ;

    private const string OUTCOME_SUCCESS = 'success' ;
    private const string OUTCOME_FAILURE = 'failure' ;

    /**
     * The canonical superadmin role name. Hydrated from
     * `$init[ self::SUPERADMIN_ROLE_NAME ]`.
     */
    public string $superadminRoleName = RoleName::SUPERADMIN ;

    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeAuditLogsModel    ( $init , $container )
             ->initializeEagers            ( $init )
             ->initializeInvitationsModel  ( $init , $container )
             ->initializePurgeAfter        ( $init )
             ->initializeRolesModel        ( $init , $container )
             ->initializeSessionsModel     ( $init , $container )
             ->initializeUserHasRoles      ( $init , $container )
             ->initializeUsersModel        ( $init , $container )
             ->initializeZitadelClient     ( $init , $container ) ;

        $this->superadminRoleName = (string) ( $init[ self::SUPERADMIN_ROLE_NAME ] ?? RoleName::SUPERADMIN ) ;
    }

    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_USER_KEY ,
            shortcut    : 'k' ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Arango _key of the superadmin to delete.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_REASON ,
            shortcut    : 'r' ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Free-text reason recorded in the audit log (mandatory).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_NO_ZITADEL ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Skip the Zitadel deletion step (use when the OIDC user is already gone).'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_DRY_RUN ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Preview the cascade without writing.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Skip the interactive confirmation prompt.'
        ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Break-glass deletion of a superadmin' ) ;

        $userKey   = (string) ( $input->getOption( self::OPTION_USER_KEY ) ?? '' ) ;
        $reason    = (string) ( $input->getOption( self::OPTION_REASON   ) ?? '' ) ;
        $noZitadel = (bool)     $input->getOption( self::OPTION_NO_ZITADEL ) ;
        $dryRun    = (bool)     $input->getOption( self::OPTION_DRY_RUN    ) ;
        $yes       = (bool)     $input->getOption( self::OPTION_YES        ) ;

        // ---- Mandatory options ------------------------------------------

        if( $userKey === '' )
        {
            $io->error( 'Missing required --user-key <_key>.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if( $reason === '' )
        {
            $io->error( 'Missing required --reason "<text>". A free-text justification is mandatory and recorded in the audit log.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        if( !$this->usersModel || !$this->rolesModel || !$this->userHasRoles
            || !$this->sessionsModel || !$this->invitationsModel || !$this->auditLogsModel )
        {
            $io->error( 'One or more required models are not wired — check the DI definition.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $actorToken = $this->actorToken( $input , $io ) ;

        if( $actorToken === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        try
        {
            // ---- Actor identity & authorisation -------------------------

            $actorClaims = decodeJwtClaims( $actorToken ) ;
            $actorSub    = is_array( $actorClaims ) ? ( $actorClaims[ JwtClaim::SUBJECT ] ?? null ) : null ;

            if( !is_string( $actorSub ) || $actorSub === '' )
            {
                $io->error( 'Actor token is malformed — could not extract a `sub` claim.' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $actor = $this->usersModel->get([ Arango::KEY => Schema::IDENTIFIER , Arango::VALUE => $actorSub ]) ;

            if( !$actor )
            {
                $io->error( "Actor token does not match any user in Arango (sub=$actorSub)." ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $superadminRole = $this->rolesModel->get([ Arango::KEY => Schema::NAME , Arango::VALUE => $this->superadminRoleName ]) ;

            if( !$superadminRole || empty( $superadminRole->_id ) )
            {
                $io->error( 'The `' . $this->superadminRoleName . '` role is missing from the roles collection — cannot validate the actor.' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            if( !$this->userHoldsRole( (string) ( $actor->_key ?? '' ) , (string) $superadminRole->_id ) )
            {
                $io->error( 'Actor token belongs to a non-superadmin user. This command is reserved for superadmins.' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            // ---- Resolve target -----------------------------------------

            $target = $this->usersModel->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $userKey ]) ;

            if( !$target )
            {
                $io->error( "No user found with _key=$userKey." ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            if( !$this->userHoldsRole( $userKey , (string) $superadminRole->_id ) )
            {
                $io->error( "User $userKey is not a superadmin. Delete a regular user with the force-delete command of the users, or the standard `DELETE /users/{id}` route." ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            // Self-delete short-circuit — even break-glass should not let
            // the operator delete their own account in a single shot. The
            // safer recovery path is to ask another superadmin to do it.
            if( (string) ( $target->_key ?? '' ) === (string) ( $actor->_key ?? '' ) )
            {
                $io->error( 'Refusing to break-glass-delete your own account. Ask another superadmin to do it.' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $targetId    = (string) ( $target->identifier ?? '' ) ;
            $targetEmail = (string) ( $target->email      ?? '' ) ;
            $targetGiven = (string) ( $target->givenName  ?? '' ) ;
            $targetFam   = (string) ( $target->familyName ?? '' ) ;

            // ---- Recap --------------------------------------------------

            $io->writeln( '  <comment>Actor</comment>' ) ;
            $io->writeln( '    _key  : <info>' . ( $actor->_key ?? '' ) . '</info>' ) ;
            $io->writeln( '    email : <info>' . ( $actor->email ?? '(no email)' ) . '</info>' ) ;
            $io->newLine() ;

            $io->writeln( '  <comment>Target superadmin</comment>' ) ;
            $io->writeln( "    _key       : <info>$userKey</info>" ) ;
            $io->writeln( "    name       : <info>$targetGiven $targetFam</info>" ) ;
            $io->writeln( "    email      : <info>$targetEmail</info>" ) ;
            $io->writeln( '    identifier : <info>' . ( $targetId !== '' ? $targetId : '(none)' ) . '</info>' ) ;
            $io->writeln( '    protected  : <info>' . ( ( $target->protected ?? false ) ? 'true' : 'false' ) . '</info>' ) ;
            $io->newLine() ;

            $io->writeln( "  <comment>Reason</comment>  <info>$reason</info>" ) ;
            $io->newLine() ;

            if( $dryRun )
            {
                $io->writeln( '  <comment>DRY RUN</comment> — no audit log, no Zitadel call, no Arango write.' ) ;
                $io->success( "Would break-glass-delete superadmin $userKey." ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if( !$yes && !$io->confirm( "Break-glass-delete superadmin $userKey ? Cascade : invitations + sessions + Zitadel" . ( $noZitadel ? ' <comment>(skipped)</comment>' : '' ) . ' + Arango doc.' , false ) )
            {
                $io->writeln( '  <comment>Aborted.</comment>' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            // ---- Audit log (BEFORE any destructive step) ----------------
            //
            // We write the audit row first so a partial cascade still
            // leaves a forensic trace. The outcome is finalised at the
            // very end of the run.
            $auditKey = $this->writeAuditLog
            (
                actor  : $actor ,
                target : $target ,
                reason : $reason ,
                outcome: self::OUTCOME_SUCCESS // optimistic — corrected to FAILURE on throw below
            ) ;

            // ---- Cascade ------------------------------------------------

            try
            {
                $this->cancelPendingInvitations( $userKey , loggable : false ) ;
                $io->writeln( "  <info>✓</info> Pending invitations cancelled." ) ;

                $this->revokeActiveSessions
                (
                    $userKey ,
                    reason    : SessionRevocationReason::USER_DELETED ,
                    anonymize : true
                ) ;
                $io->writeln( "  <info>✓</info> Sessions revoked + anonymised." ) ;

                if( !$noZitadel && $this->zitadelClient && $targetId !== '' )
                {
                    try
                    {
                        if( $this->zitadelClient->deleteUser( $targetId ) === null )
                        {
                            $io->writeln( "  <comment>·</comment> Zitadel deletion failed (best-effort) : refused by Zitadel (see the log) — the account <comment>$targetId</comment> may stay on Zitadel." ) ;
                        }
                        else
                        {
                            $io->writeln( "  <info>✓</info> Zitadel user <comment>$targetId</comment> deleted." ) ;
                        }
                    }
                    catch( Throwable $e )
                    {
                        $io->writeln( '  <comment>·</comment> Zitadel deletion failed (best-effort) : ' . $e->getMessage() ) ;
                    }
                }
                else if( $noZitadel )
                {
                    $io->writeln( '  <comment>·</comment> Zitadel deletion skipped (--no-zitadel).' ) ;
                }
                else if( $targetId === '' )
                {
                    $io->writeln( '  <comment>·</comment> No Zitadel identifier on the target — nothing to delete on the OIDC side.' ) ;
                }
                else
                {
                    $io->writeln( "  <comment>·</comment> Zitadel client not configured — the account <comment>$targetId</comment> stays on Zitadel." ) ;
                }

                // Arango deletion. The listeners of the eager services
                // cascade, on the afterDelete signal, to the user_has_roles /
                // user_has_permissions edges and to the Casbin `rbac` rows
                // keyed on the user.
                $this->loadEagers( $this->container ) ;

                $this->usersModel->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $userKey ]) ;

                $io->writeln
                (
                    empty( $this->eagers )
                    ? "  <comment>·</comment> Arango user row <comment>$userKey</comment> deleted — no eager service given (`" . self::EAGERS . "`) : its edges and Casbin rows may stay."
                    : "  <info>✓</info> Arango user row <comment>$userKey</comment> deleted (edges + Casbin policies cascaded)."
                ) ;
            }
            catch( Throwable $e )
            {
                // Update the audit row with the actual outcome so the
                // forensic record matches reality.
                $this->updateAuditOutcome( $auditKey , self::OUTCOME_FAILURE , $e->getMessage() ) ;
                $io->error( 'Break-glass deletion failed mid-cascade : ' . $e->getMessage() ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->newLine() ;
            $io->success( "Superadmin $userKey deleted ( reason: $reason )." ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Break-glass setup failed : ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Gives the token of the superadmin who deletes : the one of the environment, or the answer to the question.
     *
     * @param InputInterface $input The input of the command.
     * @param SymfonyStyle   $io    The style the question is asked with.
     *
     * @return string|null The token, or null when there is none — the error is then written on `$io`.
     */
    private function actorToken( InputInterface $input , SymfonyStyle $io ) :?string
    {
        $token = (string) getenv( self::ENV_ACTOR_TOKEN ) ;

        if( $token !== '' )
        {
            return $token ;
        }

        try
        {
            $token = askSecret( '  Token of the superadmin who deletes (hidden) : ' , $input , $io->getErrorStyle() ) ;
        }
        catch( RuntimeException $e )
        {
            $io->error( $e->getMessage() ) ;

            return null ;
        }

        if( $token === null )
        {
            $io->error( 'Missing actor token. Answer the question, or give it to a script in ' . self::ENV_ACTOR_TOKEN . '. It is never read from the command line.' ) ;
        }

        return $token ;
    }

    /**
     * Returns true when the user keyed by `$userKey` has an outbound
     * `user_has_roles` edge towards the role identified by `$roleId`
     * (a full Arango `_id`, e.g. `roles/sa-key`).
     * @param string $userKey
     * @param string $roleId
     * @return bool
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function userHoldsRole( string $userKey , string $roleId ) :bool
    {
        if( $userKey === '' || $roleId === '' || !$this->userHasRoles )
        {
            return false ;
        }

        try
        {
            $count = $this->userHasRoles->count
            ([
                Arango::CONDITIONS => [ 'doc._from == @userId AND doc._to == @roleId' ] ,
                Arango::BINDS      =>
                [
                    'userId' => 'users/' . $userKey ,
                    'roleId' => $roleId ,
                ] ,
            ]) ;
        }
        catch( Exception )
        {
            return false ;
        }

        return $count > 0 ;
    }

    /**
     * Writes the audit row that records the break-glass attempt.
     *
     * The row is inserted **before** any destructive step — a partial
     * cascade (Zitadel down, Arango lock, …) still leaves a forensic
     * trace. The `outcome` field is later corrected by
     * {@see self::updateAuditOutcome()} when the cascade fails.
     *
     * @return string|null The audit row `_key`, or null when the
     *                     insertion itself failed (in that case the
     *                     command keeps going — better cascade
     *                     without a journal than refuse the
     *                     legitimate operation).
     */
    private function writeAuditLog( object $actor , object $target , string $reason , string $outcome ) :?string
    {
        if( !$this->auditLogsModel )
        {
            return null ;
        }

        try
        {
            $doc =
            [
                Schema::ADDITIONAL_TYPE   => AuditActionType::DELETE ,
                Schema::IDENTIFIER        => $target->identifier ?? null ,
                self::AUDIT_FIELD_EVENT   => self::AUDIT_EVENT ,
                self::AUDIT_FIELD_OUTCOME => $outcome ,
                self::AUDIT_FIELD_REASON  => $reason ,
                self::AUDIT_FIELD_ACTOR   =>
                [
                    Schema::_KEY       => $actor->_key       ?? null ,
                    Schema::IDENTIFIER => $actor->identifier ?? null ,
                    Schema::EMAIL      => $actor->email      ?? null ,
                ] ,
                self::AUDIT_FIELD_TARGET  =>
                [
                    Schema::_KEY       => $target->_key       ?? null ,
                    Schema::IDENTIFIER => $target->identifier ?? null ,
                    Schema::EMAIL      => $target->email      ?? null ,
                    Oihana::ROLES      => [ $this->superadminRoleName ] ,
                ] ,
                Oihana::METHOD            => self::AUDIT_METHOD ,
                Oihana::PATH              => 'command:auth:superadmin:delete' ,
                Oihana::RESOURCE          => AuditResource::USERS ,
                Oihana::RESOURCE_ID       => $target->_key ?? null ,
            ] ;

            $inserted = $this->auditLogsModel->insert([ Arango::DOC => $this->withPurgeAt( $doc ) ]) ;

            return is_object( $inserted ) && isset( $inserted->_key ) && is_string( $inserted->_key )
                ? $inserted->_key
                : null ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }

    /**
     * Patches the audit row's `outcome` (and stores the failure
     * message when relevant). Never throws — a journal hiccup must
     * not derail the cleanup itself.
     */
    private function updateAuditOutcome( ?string $key , string $outcome , ?string $errorMessage = null ) :void
    {
        if( $key === null || !$this->auditLogsModel )
        {
            return ;
        }

        try
        {
            $patch = [ self::AUDIT_FIELD_OUTCOME => $outcome ] ;

            if( $errorMessage !== null && $errorMessage !== '' )
            {
                $patch[ self::AUDIT_FIELD_ERROR_MESSAGE ] = $errorMessage ;
            }

            $this->auditLogsModel->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $key ,
                Arango::DOC   => $patch ,
            ]) ;
        }
        catch( Throwable )
        {
            // Audit follow-up failure — already logged, nothing to do.
        }
    }
}
