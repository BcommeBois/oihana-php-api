<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\enums\RoleName;
use oihana\arango\auth\traits\models\RolesModelTrait;
use oihana\arango\auth\traits\models\SessionsModelTrait;
use oihana\arango\auth\traits\edges\UserHasRolesTrait;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\reflect\exceptions\ConstantException;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\traits\ZitadelClientTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use ReflectionException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use org\iso\Iso8601Format;

use org\schema\constants\Schema;
use xyz\oihana\schema\constants\SessionRevocationReason;

use function oihana\arango\helpers\edgeEndKeys;

/**
 * Panic — Revoke ALL active user sessions in one pass.
 *
 * Reserved for security incidents (credential leak, suspected mass
 * compromise, post-attack lockdown). The command :
 *
 * - soft-deletes every active row in the `sessions` collection except
 *   those belonging to a superadmin (so the operator running the
 *   command keeps their shell access and can investigate) ;
 * - stamps `tokensInvalidBefore = now()` on every Arango user row
 *   except superadmins, so any access token issued before the incident
 *   is rejected by `CheckJwtAuthentication` at the next hit ;
 * - propagates the revocation to Zitadel by calling
 *   `DELETE /v2/sessions/{sid}` on every Arango session row that
 *   carries a captured `sid` (Option C — sessions without a sid fall
 *   back to the API-side cutoff alone, which is the case for legacy
 *   rows pre-session-sync chantier and for M2M sessions that never
 *   produce an id_token).
 *
 * Mode of operation :
 *
 * - dry-run by default : prints the scope (counts of sessions, users
 *   and Zitadel propagations that would occur) without modifying
 *   anything ;
 * - `--yes` switches to apply mode and prompts for a typed
 *   `REVOKE-ALL` confirmation. The prompt is **required** and cannot
 *   be bypassed by any flag — there is no automation path for this
 *   command. The command also refuses to run unless the terminal is
 *   interactive.
 * - `--skip-zitadel` skips the propagation step (firefighter mode
 *   when Zitadel is unreachable — the API-side cutoff alone is
 *   sufficient to invalidate every existing access token).
 *
 * Superadmin protection :
 *
 * The list of users to spare is derived from the canonical
 * `superadmin` role through the `user_has_roles` edge collection,
 * not from a hardcoded email. The fetched user `_key`s are used as a
 * `NOT IN` bind in both bulk UPDATEs. This keeps the protection
 * future-proof against role renaming, additional superadmins, and
 * superadmin onboarding/offboarding.
 *
 * Usage :
 *
 * ```shell
 * # Preview the scope without writing
 * bin/console.php command:auth:sessions:revoke:all
 *
 * # Apply (will prompt for REVOKE-ALL)
 * bin/console.php command:auth:sessions:revoke:all --yes
 *
 * # Apply without touching Zitadel (Zitadel is down)
 * bin/console.php command:auth:sessions:revoke:all --yes --skip-zitadel
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthSessionsRevokeAllCommand extends Kernel
{
    use ArangoTrait        ,
        RolesModelTrait    ,
        SessionsModelTrait ,
        UserHasRolesTrait  ,
        UsersModelTrait    ,
        ZitadelClientTrait ;

    public const string OPTION_SKIP_ZITADEL = 'skip-zitadel' ;
    public const string OPTION_YES          = 'yes' ;

    /**
     * `$init` key carrying the canonical superadmin role name. Used to
     * exclude superadmin-owned sessions and users from the
     * revocation (the operator who fires the command must remain
     * authenticated to debug the incident).
     */
    public const string SUPERADMIN_ROLE_NAME = 'superadminRoleName' ;

    /**
     * `$init` key carrying the per-call Zitadel propagation timeout
     * (seconds). Aligned on
     * `SessionsRevokerTrait::DEFAULT_ZITADEL_PROPAGATION_TIMEOUT_SECONDS`.
     */
    public const string ZITADEL_PROPAGATION_TIMEOUT_SECONDS = 'zitadelPropagationTimeoutSeconds' ;

    /**
     * The literal phrase the operator must type to confirm the panic
     * revocation. Intentionally not localised and intentionally not
     * bypass-able through a flag — typing it is the last line of
     * defence between a slip of the finger and a flotte-wide logout.
     */
    public const string CONFIRMATION_PHRASE = 'REVOKE-ALL' ;

    /**
     * The keys of a session row the command reads : its Arango key and its Zitadel id.
     */
    private const string ROW_SESSION_KEY = 'sessionKey' ;
    private const string ROW_SID         = 'sid'        ;

    /**
     * Canonical superadmin role name. Hydrated from
     * `$init[ self::SUPERADMIN_ROLE_NAME ]`.
     */
    public string $superadminRoleName = RoleName::SUPERADMIN ;

    /**
     * Per-call Zitadel propagation timeout (seconds). Hydrated from
     * `$init[ self::ZITADEL_PROPAGATION_TIMEOUT_SECONDS ]`.
     */
    public int $zitadelPropagationTimeoutSeconds = 2 ;

    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeDatabase      ( $init , $container )
             ->initializeRolesModel    ( $init , $container )
             ->initializeSessionsModel ( $init , $container )
             ->initializeUserHasRoles  ( $init , $container )
             ->initializeUsersModel    ( $init , $container )
             ->initializeZitadelClient ( $init , $container ) ;

        $this->superadminRoleName               = (string) ( $init[ self::SUPERADMIN_ROLE_NAME                ] ?? RoleName::SUPERADMIN ) ;
        $this->zitadelPropagationTimeoutSeconds = (int)    ( $init[ self::ZITADEL_PROPAGATION_TIMEOUT_SECONDS ] ?? 2 ) ;
    }

    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Switch from dry-run to apply mode. A REVOKE-ALL confirmation is still required.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_SKIP_ZITADEL ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Skip the Zitadel propagation step (use when Zitadel is unreachable).'
        ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Panic — Revoke ALL active user sessions' ) ;

        if( !$this->sessionsModel || !$this->usersModel || !$this->rolesModel || !$this->userHasRoles )
        {
            $io->error( 'One or more required models are not wired — check the DI definition.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $yes         = (bool) $input->getOption( self::OPTION_YES          ) ;
        $skipZitadel = (bool) $input->getOption( self::OPTION_SKIP_ZITADEL ) ;

        try
        {
            $superadminKeys = $this->fetchSuperadminUserKeys() ;
            $sessionsCount  = $this->countTargetSessions ( $superadminKeys ) ;
            $usersCount     = $this->countTargetUsers    ( $superadminKeys ) ;
            $toPropagate    = $skipZitadel ? [] : $this->listSessionsWithSid( $superadminKeys ) ;

            $this->displayPreview
            (
                $io ,
                $superadminKeys ,
                $sessionsCount ,
                $usersCount ,
                $toPropagate ,
                $skipZitadel ,
                $yes
            ) ;

            if( !$yes )
            {
                $io->writeln( '  <comment>DRY-RUN</comment> — no changes applied. Re-run with <info>--yes</info> to execute.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if( !$this->guardInteractiveTty( $input , $io ) )
            {
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            if( !$this->promptRevokeAllConfirmation( $io ) )
            {
                $io->writeln( '  <comment>Aborted.</comment>' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            // ---- Apply --------------------------------------------------

            $sessionsRevoked = $this->bulkRevokeSessions( $superadminKeys ) ;
            $io->writeln( sprintf( '  <info>✓</info> %d active sessions revoked.' , $sessionsRevoked ) ) ;

            $usersStamped = $this->bulkStampTokensInvalidBefore( $superadminKeys ) ;
            $io->writeln( sprintf( '  <info>✓</info> %d users stamped with <comment>tokensInvalidBefore</comment>.' , $usersStamped ) ) ;

            [ $zitadelOk , $zitadelKo ] = $skipZitadel
                ? [ 0 , 0 ]
                : $this->propagateToZitadel( $output , $toPropagate ) ;

            $this->displayReport( $io , $sessionsRevoked , $usersStamped , $zitadelOk , $zitadelKo , $skipZitadel ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Panic revocation failed : ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    // =========================================================================
    // Private — AQL string isolated bulk UPDATEs
    // =========================================================================

    /**
     * AQL bulk #1 — soft-delete every active session row owned by a
     * non-superadmin user. Returns the number of rows touched.
     *
     * AQL string is isolated here (rather than expressed at the
     * Documents level) because `Documents::update()` only supports
     * single-key updates ; on a flotte of N users this would mean N
     * round-trips and a non-atomic race window.
     *
     * @param list<string> $superadminKeys User `_key`s to exclude.
     *
     * @throws Throwable
     */
    private function bulkRevokeSessions( array $superadminKeys ) :int
    {
        $sessions = $this->sessionsModel?->collection ?? '' ;
        if( $sessions === '' )
        {
            return 0 ;
        }

        $query = '
            FOR s IN @@sessions
                FILTER s.active == true
                FILTER s.userId NOT IN @superadminKeys
                UPDATE s WITH {
                    active           : false ,
                    revokedAt        : @revokedAt ,
                    revocationReason : @reason
                } IN @@sessions
                COLLECT WITH COUNT INTO total
                RETURN total
        ' ;

        $binds =
        [
            '@sessions'      => $sessions ,
            'superadminKeys' => $superadminKeys ,
            'revokedAt'      => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
            'reason'         => SessionRevocationReason::EMERGENCY_REVOKE ,
        ] ;

        $results = $this->getDocuments( $query , $binds , [] , true ) ;

        return (int) ( $results[ 0 ] ?? 0 ) ;
    }

    /**
     * AQL bulk #2 — stamp `tokensInvalidBefore = now()` (epoch
     * seconds) on every non-superadmin user row. Returns the number
     * of rows touched.
     *
     * @param list<string> $superadminKeys User `_key`s to exclude.
     *
     * @throws Throwable
     */
    private function bulkStampTokensInvalidBefore( array $superadminKeys ) :int
    {
        $users = $this->usersModel?->collection ?? '' ;
        if( $users === '' )
        {
            return 0 ;
        }

        $query = '
            FOR u IN @@users
                FILTER u._key NOT IN @superadminKeys
                UPDATE u WITH {
                    tokensInvalidBefore : @cutoff
                } IN @@users
                COLLECT WITH COUNT INTO total
                RETURN total
        ' ;

        $binds =
        [
            '@users'         => $users ,
            'superadminKeys' => $superadminKeys ,
            'cutoff'         => time() ,
        ] ;

        $results = $this->getDocuments( $query , $binds , [] , true ) ;

        return (int) ( $results[ 0 ] ?? 0 ) ;
    }

    // =========================================================================
    // Private — Documents-level reads
    // =========================================================================

    /**
     * Counts the active sessions that would be revoked (excludes
     * sessions owned by a superadmin user `_key`).
     *
     * @param list<string> $superadminKeys
     *
     * @return int
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ArangoException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function countTargetSessions( array $superadminKeys ) :int
    {
        if( !$this->sessionsModel )
        {
            return 0 ;
        }

        return $this->sessionsModel->count
        ([
            Arango::CONDITIONS =>
            [
                'doc.active == true' ,
                'doc.userId NOT IN @superadminKeys' ,
            ] ,
            Arango::BINDS =>
            [
                'superadminKeys' => $superadminKeys ,
            ] ,
        ]) ;
    }

    /**
     * Counts the users that would be stamped (excludes superadmins).
     *
     * @param list<string> $superadminKeys
     *
     * @return int
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ArangoException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function countTargetUsers( array $superadminKeys ) :int
    {
        if( !$this->usersModel )
        {
            return 0 ;
        }

        return $this->usersModel->count
        ([
            Arango::CONDITIONS =>
            [
                'doc._key NOT IN @superadminKeys' ,
            ] ,
            Arango::BINDS =>
            [
                'superadminKeys' => $superadminKeys ,
            ] ,
        ]) ;
    }

    /**
     * Fetches the Arango `_key` of every user holding the canonical
     * superadmin role through the `user_has_roles` edge. The list is
     * used as a `NOT IN` bind in every subsequent step so operators
     * keep their access during incident response.
     *
     * @return list<string>
     *
     * @throws BindException
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ArangoException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ConstantException
     */
    private function fetchSuperadminUserKeys() :array
    {
        if( !$this->rolesModel || !$this->userHasRoles )
        {
            return [] ;
        }

        $role = $this->rolesModel->get
        ([
            Arango::KEY   => Schema::NAME ,
            Arango::VALUE => $this->superadminRoleName ,
        ]) ;

        // The Role schema preserves `_key` but NOT `_id` through the
        // `alter()` pipeline, so we rebuild the Arango full identifier
        // from the collection name + `_key`.
        $roleKey = is_object( $role ) ? ( $role->_key ?? '' ) : '' ;
        if( !is_string( $roleKey ) || $roleKey === '' )
        {
            return [] ;
        }

        $rolesCollection = $this->rolesModel->collection ?? '' ;
        if( $rolesCollection === '' )
        {
            return [] ;
        }

        $roleId = $rolesCollection . '/' . $roleKey ;

        $edges = $this->userHasRoles->list
        ([
            Arango::CONDITIONS =>
            [
                'doc._to == @roleId' ,
            ] ,
            Arango::BINDS =>
            [
                'roleId' => $roleId ,
            ] ,
            // RAW is mandatory : without it, the `alter()` pipeline
            // strips `_from` / `_to` from edge documents (only
            // mapped schema fields survive) and the extraction
            // below would silently return an empty key list.
            Arango::RAW => true ,
        ]) ;

        return edgeEndKeys( $edges , Schema::_FROM ) ;
    }

    /**
     * Lists every active session row that carries a non-empty
     * Zitadel `sid`, ready for the Zitadel-side propagation step.
     * Sessions without a `sid` (legacy pre-session-sync rows + M2M
     * sessions) are intentionally skipped — the API-side cutoff
     * stamped by `bulkStampTokensInvalidBefore()` covers them.
     *
     * @param list<string> $superadminKeys
     *
     * @return list<array{sessionKey:string,sid:string}>
     *
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ArangoException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     */
    private function listSessionsWithSid( array $superadminKeys ) :array
    {
        if( !$this->sessionsModel )
        {
            return [] ;
        }

        $rows = $this->sessionsModel->list
        ([
            Arango::CONDITIONS =>
            [
                'doc.active == true' ,
                'doc.userId NOT IN @superadminKeys' ,
                'doc.id != null' ,
                'doc.id != ""' ,
            ] ,
            Arango::BINDS =>
            [
                'superadminKeys' => $superadminKeys ,
            ] ,
            // RAW guarantees `_key` and `id` (the captured Zitadel
            // sid) survive the `alter()` pipeline.
            Arango::RAW => true ,
        ]) ;

        $result = [] ;

        foreach( $rows as $row )
        {
            $sessionKey = is_object( $row ) ? ( $row->_key ?? null ) : ( $row[ Schema::_KEY ] ?? null ) ;
            $sid        = is_object( $row ) ? ( $row->id    ?? null ) : ( $row[ Schema::ID   ] ?? null ) ;

            if( is_string( $sessionKey ) && $sessionKey !== '' && is_string( $sid ) && $sid !== '' )
            {
                $result[] = [ self::ROW_SESSION_KEY => $sessionKey , self::ROW_SID => $sid ] ;
            }
        }

        return $result ;
    }

    // =========================================================================
    // Private — display / prompts
    // =========================================================================

    /**
     * Renders the dry-run preview header that summarises the scope
     * of the panic revocation before any modification.
     *
     * @param list<string>                                   $superadminKeys
     * @param list<array{sessionKey:string,sid:string}>      $toPropagate
     */
    private function displayPreview
    (
        SymfonyStyle $io ,
        array        $superadminKeys ,
        int          $sessionsCount ,
        int          $usersCount ,
        array        $toPropagate ,
        bool         $skipZitadel ,
        bool         $yes
    )
    :void
    {
        $superadminCount = count( $superadminKeys ) ;

        $io->writeln( '  <comment>Scope</comment>' ) ;
        $io->writeln( sprintf( '    Active sessions (excluding superadmin)    : <info>%d</info>' , $sessionsCount ) ) ;
        $io->writeln( sprintf( '    Users to stamp (excluding superadmin)     : <info>%d</info>' , $usersCount ) ) ;
        $io->writeln( sprintf( '    Sessions with Zitadel sid (to propagate)  : <info>%d</info>' , count( $toPropagate ) ) ) ;
        $io->writeln( sprintf( '    Superadmin user keys preserved            : <info>%d</info>' , $superadminCount ) ) ;
        $io->writeln(
            '    Zitadel propagation                       : '
            . ( $skipZitadel
                ? '<comment>skipped</comment>'
                : '<info>enabled</info>' . sprintf( ' (timeout %ds)' , $this->zitadelPropagationTimeoutSeconds )
            )
        ) ;
        $io->newLine() ;

        if( $superadminCount === 0 )
        {
            $io->warning
            ([
                'No superadmin user keys were detected. EVERY user (including the operator running this command) is in scope and would be logged out.' ,
                'Double-check the `' . $this->superadminRoleName . '` role exists and that at least one user has a `user_has_roles` edge pointing to it before applying.' ,
            ]) ;
        }
        else if( $io->isVerbose() )
        {
            $sample   = array_slice( $superadminKeys , 0 , 10 ) ;
            $suffix   = $superadminCount > count( $sample ) ? sprintf( ' (+%d more)' , $superadminCount - count( $sample ) ) : '' ;
            $rendered = implode( ' , ' , array_map( fn( string $key ) => "<info>$key</info>" , $sample ) ) ;
            $io->writeln( '  <comment>Superadmin user keys preserved</comment> : ' . $rendered . $suffix ) ;
            $io->newLine() ;
        }

        if( $yes )
        {
            $io->writeln( '  <comment>APPLY</comment> mode — about to flip the scope above.' ) ;
            $io->newLine() ;
        }
    }

    /**
     * Renders the post-execution summary report.
     */
    private function displayReport
    (
        SymfonyStyle $io ,
        int          $sessionsRevoked ,
        int          $usersStamped ,
        int          $zitadelOk ,
        int          $zitadelKo ,
        bool         $skipZitadel
    )
    :void
    {
        $io->newLine() ;
        $io->section( 'Summary' ) ;
        $io->writeln( sprintf( '  <comment>•</comment> <info>%d</info> active sessions revoked.' , $sessionsRevoked ) ) ;
        $io->writeln( sprintf( '  <comment>•</comment> <info>%d</info> users stamped with tokensInvalidBefore.' , $usersStamped ) ) ;

        if( $skipZitadel )
        {
            $io->writeln( '  <comment>•</comment> Zitadel propagation : <comment>skipped</comment> (--skip-zitadel).' ) ;
        }
        else
        {
            $io->writeln( sprintf
            (
                '  <comment>•</comment> Zitadel : <info>%d</info> sessions revoked / <error>%d</error> failed.' ,
                $zitadelOk ,
                $zitadelKo
            ) ) ;
        }

        $io->success( 'Panic revocation completed.' ) ;
    }

    /**
     * Refuses to apply the panic revocation when the command is run
     * outside of an interactive terminal. The REVOKE-ALL prompt is
     * the last line of defence and must not be bypassed by piping
     * `yes` or running under a CI driver.
     */
    private function guardInteractiveTty( InputInterface $input , SymfonyStyle $io ) :bool
    {
        if( $input->isInteractive() )
        {
            return true ;
        }

        $io->error( 'This command requires an interactive terminal. The REVOKE-ALL confirmation cannot be bypassed.' ) ;
        return false ;
    }

    /**
     * @param list<array{sessionKey:string,sid:string}> $toPropagate
     *
     * @return array{0:int,1:int} Tuple [ ok , ko ].
     */
    private function propagateToZitadel( OutputInterface $output , array $toPropagate ) :array
    {
        if( !$this->zitadelClient || empty( $toPropagate ) )
        {
            return [ 0 , 0 ] ;
        }

        $progressBar = $this->createProgressBar( $output , count( $toPropagate ) ) ;
        $progressBar->setMessage( 'Propagating revocations to Zitadel...' ) ;
        $progressBar->start() ;

        $ok = 0 ;
        $ko = 0 ;

        foreach( $toPropagate as $row )
        {
            try
            {
                $result = $this->zitadelClient->revokeSession( $row[ self::ROW_SID ] , $this->zitadelPropagationTimeoutSeconds ) ;
                ( $result[ ZitadelOutput::SUCCESS ] ?? false ) ? $ok++ : $ko++ ;
            }
            catch( Throwable )
            {
                $ko++ ;
            }

            $progressBar->advance() ;
        }

        $progressBar->setMessage( 'Zitadel propagation complete.' ) ;
        $progressBar->finish() ;
        $output->writeln( '' ) ;

        return [ $ok , $ko ] ;
    }

    /**
     * Prompts the operator for the literal `REVOKE-ALL` phrase.
     * Returns true only when the typed answer matches exactly.
     */
    private function promptRevokeAllConfirmation( SymfonyStyle $io ) :bool
    {
        $io->warning( 'This will revoke ALL active sessions and invalidate ALL access tokens (except superadmins\'). The Zitadel session chain will be cut for every captured sid.' ) ;
        $answer = (string) $io->ask( 'Type ' . self::CONFIRMATION_PHRASE . ' to confirm' ) ;
        return $answer === self::CONFIRMATION_PHRASE ;
    }
}
