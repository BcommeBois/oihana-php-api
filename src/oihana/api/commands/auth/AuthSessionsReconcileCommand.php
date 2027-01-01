<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\auth\traits\models\SessionsModelTrait;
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

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use ReflectionException;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\constants\SessionRevocationReason;

/**
 * Reconcile the Arango sessions store against Zitadel.
 *
 * Detects rows that are `active=true` with a captured Zitadel `sid`
 * whose corresponding Zitadel session no longer exists (`GET
 * /v2/sessions/{sid}` returns `404`) and flips them to
 * `active=false` with `revocationReason=orphaned`. These rows
 * accumulate over time as a side effect of out-of-band Zitadel
 * activity (admin console revocations, organisation cleanup, IdP
 * sweeps) and quietly inflate the active session count without ever
 * being usable — the underlying token chain is already dead.
 *
 * Cases by Arango row shape :
 *
 * - **active=true, sid known** : audited against Zitadel. Status
 *   `200` → session still exists, untouched. Status `404` →
 *   orphaned, flipped to `active=false`. Transient `5xx` /
 *   transport KO → logged warning, NOT flipped (false positives
 *   from a Zitadel outage would mass-revoke legitimate sessions).
 * - **active=true, no sid, no userId** : M2M session (the
 *   `client_credentials` grant never produces an id_token, so no
 *   sid was ever captured). Counted in the report, untouched.
 * - **active=true, no sid, userId populated** : legacy row
 *   pre-session-sync chantier (the lazy backfill repairs them on
 *   the next hit with an id_token), bug in the PKCE wrapper that
 *   forgets `X-Id-Token`, or transient Zitadel outage that omitted
 *   the id_token on the token response. Counted in the report and
 *   logged as a warning, untouched.
 * - **active=false** : already revoked, ignored entirely.
 *
 * Mode of operation :
 *
 * - Dry-run by default : prints the scope (counts of audited rows,
 *   orphans detected, transient Zitadel errors observed, rows
 *   without sid by category) and exits without writing anything.
 * - `--yes` switches to apply mode and bulk-flips every detected
 *   orphan in a single AQL `UPDATE` round-trip.
 * - `--scope=arango-only` skips the Zitadel audit step entirely.
 *   Useful when Zitadel is unreachable — only the report on rows
 *   without sid is produced.
 * - `--limit <n>` caps the number of sids audited per run. Default
 *   unlimited.
 * - `--timeout <seconds>` overrides the per-call Zitadel timeout
 *   (default 2s).
 *
 * Usage :
 *
 * ```shell
 * # Preview the scope without writing
 * bin/console.php command:auth:sessions:reconcile
 *
 * # Apply (bulk-flip the detected orphans)
 * bin/console.php command:auth:sessions:reconcile --yes
 *
 * # Run the observability report only (Zitadel is down)
 * bin/console.php command:auth:sessions:reconcile --scope=arango-only
 * ```
 *
 * Recommended cron (daily at 5 AM, well clear of the purge run) :
 * ```
 * 0 5 * * * /usr/bin/php /path/to/api/bin/console.php command:auth:sessions:reconcile --yes
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthSessionsReconcileCommand extends Kernel
{
    use ArangoTrait        ,
        SessionsModelTrait ,
        ZitadelClientTrait ;

    public const string OPTION_LIMIT   = 'limit' ;
    public const string OPTION_SCOPE   = 'scope' ;
    public const string OPTION_TIMEOUT = 'timeout' ;
    public const string OPTION_YES     = 'yes' ;

    public const string SCOPE_ARANGO_ONLY = 'arango-only' ;
    public const string SCOPE_FULL        = 'full' ;

    /**
     * `$init` key carrying the default per-call Zitadel timeout
     * (seconds). Overridable via `--timeout`.
     */
    public const string ZITADEL_TIMEOUT_SECONDS = 'zitadelTimeoutSeconds' ;

    /**
     * The keys of the audit of the sessions against Zitadel : the orphaned keys, and the number of
     * sessions still alive or that could not be checked.
     */
    private const string AUDIT_ALIVE   = 'alive'   ;
    private const string AUDIT_ERRORS  = 'errors'  ;
    private const string AUDIT_ORPHANS = 'orphans' ;

    /**
     * The two kinds of sessions without a Zitadel id : machine-to-machine ones, and those of a user.
     */
    private const string CATEGORY_M2M  = 'm2m'  ;
    private const string CATEGORY_USER = 'user' ;

    /**
     * The keys of a session row the command reads : its Arango key and its Zitadel id.
     */
    private const string ROW_SESSION_KEY = 'sessionKey' ;
    private const string ROW_SID         = 'sid'        ;

    /**
     * Default per-call Zitadel timeout (seconds). Hydrated from
     * `$init[ self::ZITADEL_TIMEOUT_SECONDS ]`.
     */
    public int $zitadelTimeoutSeconds = 2 ;

    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeDatabase     ( $init , $container )
             ->initializeSessionsModel( $init , $container )
             ->initializeZitadelClient( $init , $container ) ;

        $this->zitadelTimeoutSeconds = (int) ( $init[ self::ZITADEL_TIMEOUT_SECONDS ] ?? 2 ) ;
    }

    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Switch from dry-run to apply mode and flip the detected orphans.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_SCOPE ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Audit scope : `full` (audit Zitadel + report rows without sid) or `arango-only` (report only).' ,
            default     : self::SCOPE_FULL
        ) ;

        $this->addOption
        (
            name        : self::OPTION_LIMIT ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Cap the number of sids audited against Zitadel per run. Default : unlimited.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_TIMEOUT ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Override the per-call Zitadel timeout in seconds. Default : ' . self::class . '::ZITADEL_TIMEOUT_SECONDS.'
        ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Sessions Reconcile (Arango ↔ Zitadel)' ) ;

        if( !$this->sessionsModel )
        {
            $io->error( 'Sessions model is not wired — check the DI definition.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $yes      = (bool) $input->getOption( self::OPTION_YES ) ;
        $scope    = $this->resolveScope( $input ) ;
        $rawLimit = $input->getOption( self::OPTION_LIMIT ) ;
        $limit    = $rawLimit !== null ? max( 0 , (int) $rawLimit ) : 0 ;
        $rawTo    = $input->getOption( self::OPTION_TIMEOUT ) ;
        $timeout  = $rawTo !== null ? max( 1 , (int) $rawTo ) : $this->zitadelTimeoutSeconds ;

        if( $scope === null )
        {
            $io->error( 'Invalid --scope value. Expected `full` or `arango-only`.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        try
        {
            $withSid      = $this->listSessionsWithSid() ;
            $withoutSid   = $this->listSessionsWithoutSid() ;
            $auditTargets = $limit > 0 ? array_slice( $withSid , 0 , $limit ) : $withSid ;

            $audit = [ self::AUDIT_ORPHANS => [] , self::AUDIT_ALIVE => 0 , self::AUDIT_ERRORS => 0 ] ;

            if( $scope === self::SCOPE_FULL && !empty( $auditTargets ) && $this->zitadelClient )
            {
                $audit = $this->auditAgainstZitadel( $output , $auditTargets , $timeout ) ;
            }

            $this->displayPreview
            (
                $io ,
                count( $withSid ) ,
                count( $auditTargets ) ,
                $audit ,
                $withoutSid ,
                $scope ,
                $yes ,
                $limit ,
                $timeout
            ) ;

            if( $scope === self::SCOPE_ARANGO_ONLY )
            {
                $io->writeln( '  <comment>SCOPE</comment> arango-only — no Zitadel audit performed.' ) ;
                $this->displayReport( $io , 0 , 0 , 0 , count( $withoutSid ) , true , true ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            if( !$yes )
            {
                $io->writeln( '  <comment>DRY-RUN</comment> — no changes applied. Re-run with <info>--yes</info> to flip the detected orphans.' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $orphaned = $this->bulkFlipOrphans( $audit[ self::AUDIT_ORPHANS ] ) ;

            $this->displayReport
            (
                $io ,
                count( $auditTargets ) ,
                $audit[ self::AUDIT_ALIVE ] ,
                $orphaned ,
                count( $withoutSid ) ,
                $audit[ self::AUDIT_ERRORS ] > 0 ,
                false
            ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Reconcile failed : ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    /**
     * Audits each `sid` against Zitadel and classifies the result.
     *
     * - `200` → alive (incremented counter)
     * - `404` → orphaned (`sessionKey` captured in `orphans[]`)
     * - other → transient (incremented counter, no flip)
     *
     * @param list<array{sessionKey:string,sid:string}> $targets
     *
     * @return array{orphans:list<string>,alive:int,errors:int}
     *
     * @throws Throwable
     */
    private function auditAgainstZitadel( OutputInterface $output , array $targets , int $timeout ) :array
    {
        $progressBar = $this->createProgressBar( $output , count( $targets ) ) ;
        $progressBar->setMessage( 'Auditing sids against Zitadel...' ) ;
        $progressBar->start() ;

        $orphans = [] ;
        $alive   = 0 ;
        $errors  = 0 ;

        foreach( $targets as $row )
        {
            try
            {
                $result = $this->zitadelClient->getSessionRaw( $row[ self::ROW_SID ] , $timeout ) ;
                $status = (int) ( $result[ ZitadelOutput::STATUS ] ?? 0 ) ;

                if( $status === 200 )
                {
                    $alive++ ;
                }
                else if( $status === 404 )
                {
                    $orphans[] = $row[ self::ROW_SESSION_KEY ] ;
                }
                else
                {
                    $errors++ ;
                }
            }
            catch( Throwable )
            {
                $errors++ ;
            }

            $progressBar->advance() ;
        }

        $progressBar->setMessage( 'Zitadel audit complete.' ) ;
        $progressBar->finish() ;
        $output->writeln( '' ) ;

        return [ self::AUDIT_ORPHANS => $orphans , self::AUDIT_ALIVE => $alive , self::AUDIT_ERRORS => $errors ] ;
    }

    /**
     * Bulk-flips the detected orphans in a single AQL round-trip.
     * Returns the number of rows actually flipped (counted on the
     * AQL side via `COLLECT WITH COUNT`).
     *
     * `expiresAt` is emptied, as for any session closed : the base removes a session at that date, and the reason of its closing
     * with it.
     *
     * @param list<string> $orphanKeys
     *
     * @throws Throwable
     */
    private function bulkFlipOrphans( array $orphanKeys ) :int
    {
        if( empty( $orphanKeys ) )
        {
            return 0 ;
        }

        $collection = $this->sessionsModel?->collection ?? '' ;
        if( $collection === '' )
        {
            return 0 ;
        }

        $query = 'FOR s IN @@sessions'
               . ' FILTER s._key IN @keys'
               . ' FILTER s.active == true'
               . ' UPDATE s WITH {'
               . '   active           : false ,'
               . '   revokedAt        : @revokedAt ,'
               . '   expiresAt        : null ,'
               . '   revocationReason : @reason'
               . ' } IN @@sessions'
               . ' COLLECT WITH COUNT INTO total'
               . ' RETURN total' ;

        $binds =
        [
            '@sessions' => $collection ,
            'keys'      => $orphanKeys ,
            'revokedAt' => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
            'reason'    => SessionRevocationReason::ORPHANED ,
        ] ;

        $rows = $this->getDocuments( $query , $binds , [] , true ) ;

        return (int) ( $rows[ 0 ] ?? 0 ) ;
    }

    /**
     * Renders the pre-write summary.
     * @param SymfonyStyle $io
     * @param int $withSidCount
     * @param int $auditedCount
     * @param array $audit
     * @param array $withoutSid
     * @param string $scope
     * @param bool $yes
     * @param int $limit
     * @param int $timeout
     * @return void
     */
    private function displayPreview
    (
        SymfonyStyle $io ,
        int          $withSidCount ,
        int          $auditedCount ,
        array        $audit ,
        array        $withoutSid ,
        string       $scope ,
        bool         $yes ,
        int          $limit ,
        int          $timeout
    )
    :void
    {
        $withoutSidByCategory = $this->classifyRowsWithoutSid( $withoutSid ) ;

        $io->writeln( '  <comment>Scope</comment>' ) ;
        $io->writeln( sprintf( '    Active sessions with captured sid       : <info>%d</info>' , $withSidCount ) ) ;

        if( $scope === self::SCOPE_FULL )
        {
            $io->writeln( sprintf( '    Audited against Zitadel%s : <info>%d</info>' ,
                $limit > 0 ? sprintf( ' (capped at %d)' , $limit ) : ''                    ,
                $auditedCount
            ) ) ;
            $io->writeln( sprintf( '      ↳ still alive on Zitadel              : <info>%d</info>' , $audit[ self::AUDIT_ALIVE ] ) ) ;
            $io->writeln( sprintf( '      ↳ orphaned (404 from Zitadel)         : <info>%d</info>' , count( $audit[ self::AUDIT_ORPHANS ] ) ) ) ;
            $io->writeln( sprintf( '      ↳ transient (skipped, no flip)        : %s' ,
                $audit[ self::AUDIT_ERRORS ] === 0 ? '<info>0</info>' : sprintf( '<comment>%d</comment>' , $audit[ self::AUDIT_ERRORS ] )
            ) ) ;
        }
        else
        {
            $io->writeln( '    Audited against Zitadel                 : <comment>skipped (--scope=arango-only)</comment>' ) ;
        }

        $io->writeln( sprintf( '    Active sessions without sid             : <info>%d</info>' , count( $withoutSid ) ) ) ;
        $io->writeln( sprintf( '      ↳ M2M-like (no userId)                : <info>%d</info>' , $withoutSidByCategory[ self::CATEGORY_M2M ] ) ) ;
        $io->writeln( sprintf( '      ↳ user-bound (userId populated)       : %s' ,
            $withoutSidByCategory[ self::CATEGORY_USER ] === 0 ? '<info>0</info>' : sprintf( '<comment>%d</comment>' , $withoutSidByCategory[ self::CATEGORY_USER ] )
        ) ) ;
        $io->writeln( sprintf( '    Zitadel timeout per call                : <info>%ds</info>' , $timeout ) ) ;
        $io->newLine() ;

        if( $withoutSidByCategory[ self::CATEGORY_USER ] > 0 )
        {
            $io->warning(
                $withoutSidByCategory[ self::CATEGORY_USER ]
                . ' active user-bound session(s) lack a captured sid. Likely causes : legacy pre-session-sync rows (auto-repair on next hit), a PKCE wrapper bug forgetting `X-Id-Token`, or a transient Zitadel outage on the token response. These rows are NOT flipped — only logged.'
            ) ;
        }

        if( $scope === self::SCOPE_FULL && $audit[ self::AUDIT_ERRORS ] > 0 )
        {
            $io->warning(
                $audit[ self::AUDIT_ERRORS ]
                . ' Zitadel call(s) returned a non-200/404 status. These sids are not flipped — re-run later when Zitadel is healthy.'
            ) ;
        }

        if( $yes && $scope === self::SCOPE_FULL )
        {
            $io->writeln( '  <comment>APPLY</comment> mode — about to flip the orphans above.' ) ;
            $io->newLine() ;
        }
    }

    /**
     * Renders the post-apply summary report.
     */
    private function displayReport
    (
        SymfonyStyle $io ,
        int          $auditedCount ,
        int          $aliveCount ,
        int          $orphanedCount ,
        int          $withoutSidCount ,
        bool         $hadTransientErrors ,
        bool         $arangoOnly
    )
    :void
    {
        $io->newLine() ;
        $io->section( 'Summary' ) ;

        if( $arangoOnly )
        {
            $io->writeln( sprintf( '  <comment>•</comment> <info>%d</info> active session(s) without sid (observability only).' , $withoutSidCount ) ) ;
            $io->success( 'Reconcile (arango-only) completed.' ) ;
            return ;
        }

        $io->writeln( sprintf( '  <comment>•</comment> <info>%d</info> sid(s) audited / <info>%d</info> alive / <info>%d</info> orphan(s) flipped to active=false.' ,
            $auditedCount , $aliveCount , $orphanedCount
        ) ) ;
        $io->writeln( sprintf( '  <comment>•</comment> <info>%d</info> active session(s) without sid (observability only).' , $withoutSidCount ) ) ;

        if( $hadTransientErrors )
        {
            $io->writeln( '  <comment>•</comment> some sids could not be audited (transient Zitadel errors). Re-run later.' ) ;
        }

        $io->success( 'Reconcile completed.' ) ;
    }

    /**
     * Splits rows-without-sid into the two reportable categories.
     * @param array $rows
     * @return array
     */
    private function classifyRowsWithoutSid( array $rows ) :array
    {
        $m2m  = 0 ;
        $user = 0 ;

        foreach( $rows as $row )
        {
            $userId = $row[ Oihana::USER_ID ] ?? null ;
            if( is_string( $userId ) && $userId !== '' )
            {
                $user++ ;
            }
            else
            {
                $m2m++ ;
            }
        }

        return [ self::CATEGORY_M2M => $m2m , self::CATEGORY_USER => $user ] ;
    }

    /**
     * Lists every active session row carrying a non-empty Zitadel
     * `sid`. Aligned on the pattern shipped by Lot A
     * ({@see AuthSessionsRevokeAllCommand::listSessionsWithSid()}),
     * minus the superadmin exclusion : reconcile flips a session
     * only when Zitadel itself reports the sid as gone, so a
     * superadmin session whose Zitadel side has died is fair game
     * — it would silently sit as a dead row otherwise.
     *
     * `Arango::RAW => true` is mandatory : without it, the `alter()`
     * pipeline strips `_key` and the captured `id` (sid) from the
     * returned objects.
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
    private function listSessionsWithSid() :array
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
                'doc.id != null' ,
                'doc.id != ""' ,
            ] ,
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

    /**
     * Lists every active session row WITHOUT a captured Zitadel
     * `sid`. Used for the observability report : these rows are
     * never flipped, only categorised (M2M-like vs user-bound) and
     * logged.
     *
     * @return array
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
    private function listSessionsWithoutSid() :array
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
                '(doc.id == null OR doc.id == "")' ,
            ] ,
            Arango::RAW => true ,
        ]) ;

        $result = [] ;

        foreach( $rows as $row )
        {
            $userId   = is_object( $row ) ? ( $row->userId ?? null ) : ( $row[ Oihana::USER_ID ] ?? null ) ;
            $result[] = [ Oihana::USER_ID => is_string( $userId ) ? $userId : null ] ;
        }

        return $result ;
    }

    /**
     * Validates and normalises the `--scope` option. Returns `null`
     * when the value is unrecognised so the caller can surface a
     * proper error.
     */
    private function resolveScope( InputInterface $input ) :?string
    {
        $raw = (string) ( $input->getOption( self::OPTION_SCOPE ) ?? self::SCOPE_FULL ) ;

        return match( $raw )
        {
            self::SCOPE_FULL        => self::SCOPE_FULL ,
            self::SCOPE_ARANGO_ONLY => self::SCOPE_ARANGO_ONLY ,
            default                 => null ,
        } ;
    }
}
