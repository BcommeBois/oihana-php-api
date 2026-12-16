<?php

namespace oihana\api\commands\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

use Throwable;

/**
 * Physically deletes revoked sessions older than the configured purge
 * threshold.
 *
 * GDPR retention final step : after sessions have been anonymized by
 * `AuthSessionsAnonymizeCommand`, this command runs at a longer
 * horizon and deletes the rows entirely. Both thresholds (in days)
 * and the target collection are injected via `$init` so the DI
 * definition keeps the project-specific resolution in one place.
 *
 * Invariant : `purgeAfter` MUST be strictly greater than
 * `anonymizeAfter`. The command refuses to run when the override
 * provided by `--older-than` would violate that contract — purging
 * sessions before they are anonymized defeats the audit trail
 * purpose.
 *
 * Mode of operation :
 *
 * - dry-run by default : prints the count of eligible rows without
 *   modifying anything ;
 * - `--yes` (or `-y`) switches to apply mode ;
 * - `--older-than <days>` overrides the configured threshold ;
 * - `--batch-size <n>` limits the number of rows removed per call —
 *   useful on a very large sessions table to avoid a single
 *   long-running AQL transaction ; default unlimited.
 *
 * Usage :
 * ```shell
 * # Preview the scope without writing
 * bin/console.php command:auth:sessions:purge
 *
 * # Apply with the configured threshold
 * bin/console.php command:auth:sessions:purge --yes
 *
 * # Apply with an explicit threshold (must remain > anonymizeAfter)
 * bin/console.php command:auth:sessions:purge --yes --older-than=730
 *
 * # Apply with a row cap to fragment a large purge
 * bin/console.php command:auth:sessions:purge --yes --batch-size=1000
 * ```
 *
 * Recommended cron (daily at 4 AM, one hour after anonymization) :
 * ```
 * 0 4 * * * /usr/bin/php /path/to/api/bin/console.php command:auth:sessions:purge --yes
 * ```
 *
 * @package oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
class AuthSessionsPurgeCommand extends Kernel
{
    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeDatabase( $init , $container ) ;

        $this->anonymizeAfter = (int) ( $init[ self::ANONYMIZE_AFTER ] ?? 30 ) ;
        $this->collection     = $init[ self::COLLECTION ] ?? null ;
        $this->purgeAfter     = (int) ( $init[ self::PURGE_AFTER ] ?? 365 ) ;
    }

    use ArangoTrait ;

    /**
     * `$init` key carrying the anonymization horizon (days). Read for
     * the invariant check only — the purge command never anonymizes.
     */
    public const string ANONYMIZE_AFTER = 'anonymizeAfter' ;

    /**
     * `$init` key carrying the Arango collection holding the sessions.
     */
    public const string COLLECTION = 'collection' ;

    /**
     * `$init` key carrying the physical deletion horizon (days).
     * Defaults to 365.
     */
    public const string PURGE_AFTER = 'purgeAfter' ;

    public const string OPTION_BATCH_SIZE = 'batch-size' ;
    public const string OPTION_OLDER_THAN = 'older-than' ;
    public const string OPTION_YES        = 'yes' ;

    /**
     * Number of days after revocation before anonymization. Read from
     * `$init[ self::ANONYMIZE_AFTER ]` and used to enforce the
     * `purgeAfter > anonymizeAfter` invariant at runtime.
     */
    public int $anonymizeAfter = 30 ;

    /**
     * Number of days after revocation before physical deletion.
     * Hydrated from `$init[ self::PURGE_AFTER ]`, overridable per-call
     * via the `--older-than` CLI option.
     */
    public int $purgeAfter = 365 ;

    protected function configure() :void
    {
        $this->addOption
        (
            name        : self::OPTION_YES ,
            shortcut    : 'y' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Switch from dry-run to apply mode and physically delete eligible session rows.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_OLDER_THAN ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Override the configured purgeAfter delay (in days). Must remain strictly greater than anonymizeAfter.'
        ) ;

        $this->addOption
        (
            name        : self::OPTION_BATCH_SIZE ,
            mode        : InputOption::VALUE_REQUIRED ,
            description : 'Cap the number of rows removed per call. Default : unlimited.'
        ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Sessions Purge (GDPR)' ) ;

        $yes       = (bool) $input->getOption( self::OPTION_YES ) ;
        $rawDays   = $input->getOption( self::OPTION_OLDER_THAN ) ;
        $days      = $rawDays !== null ? (int) $rawDays : $this->purgeAfter ;
        $rawBatch  = $input->getOption( self::OPTION_BATCH_SIZE ) ;
        $batchSize = $rawBatch !== null ? max( 0 , (int) $rawBatch ) : 0 ;

        if( $days <= $this->anonymizeAfter )
        {
            $io->error( sprintf
            (
                'Invariant violation : purgeAfter (%d days) must be strictly greater than anonymizeAfter (%d days).' ,
                $days ,
                $this->anonymizeAfter
            ) ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->writeln( "  Purging sessions revoked more than <comment>$days</comment> days ago." ) ;

        if( !$yes )
        {
            $io->writeln( '  <comment>DRY-RUN</comment> — no changes will be made. Re-run with <info>--yes</info> to execute.' ) ;
        }

        if( $batchSize > 0 )
        {
            $io->writeln( "  Batch size cap : <info>$batchSize</info> row(s) per call." ) ;
        }

        $io->newLine() ;

        if( !$this->collection )
        {
            $io->warning( 'No sessions collection configured — pass it via the `' . self::COLLECTION . '` init key.' ) ;
            return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
        }

        try
        {
            $collection = $this->collection ;

            $count = $this->countEligibleSessions( $collection , $days ) ;

            if( $count === 0 )
            {
                $io->writeln( '  <info>No sessions to purge.</info>' ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $io->writeln( "  Found <comment>$count</comment> session(s) eligible for physical deletion." ) ;

            if( !$yes )
            {
                $io->newLine() ;
                $io->success( "Dry run complete. $count session(s) would be purged." ) ;
                return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
            }

            $removed = $this->purgeEligibleSessions( $collection , $days , $batchSize ) ;

            $io->newLine() ;
            $io->success( "$removed session(s) physically deleted." ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Purge failed : ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        return $this->endCommand( $input , $output , ExitCode::SUCCESS , $timestamp ) ;
    }

    /**
     * Counts the eligible rows without modifying them. Always called
     * (before dry-run AND before apply) so the operator sees the
     * scope in either mode.
     *
     * @throws Throwable
     */
    private function countEligibleSessions( string $collection , int $days ) :int
    {
        $query = 'FOR s IN @@collection'
               . ' FILTER s.active == false'
               . ' AND s.revokedAt != null'
               . ' AND DATE_DIFF( s.revokedAt , DATE_NOW() , "d" ) >= @days'
               . ' COLLECT WITH COUNT INTO total'
               . ' RETURN total' ;

        $binds =
        [
            '@collection' => $collection ,
            'days'        => $days ,
        ] ;

        $results = $this->getDocuments( $query , $binds , [] , true ) ;

        return (int) ( $results[ 0 ] ?? 0 ) ;
    }

    /**
     * Physically removes the eligible rows from the sessions
     * collection. Returns the actual number of rows removed.
     *
     * AQL string is isolated here (rather than expressed at the
     * Documents level) because `Documents::delete()` only supports
     * single-key deletions ; on a large purge this would mean N
     * round-trips. The `LIMIT @batchSize` clause is conditional so
     * the AQL planner picks the right execution plan when no cap is
     * requested.
     *
     * @throws Throwable
     */
    private function purgeEligibleSessions( string $collection , int $days , int $batchSize ) :int
    {
        $query = 'FOR s IN @@collection'
               . ' FILTER s.active == false'
               . ' AND s.revokedAt != null'
               . ' AND DATE_DIFF( s.revokedAt , DATE_NOW() , "d" ) >= @days'
               . ( $batchSize > 0 ? ' LIMIT @batchSize' : '' )
               . ' REMOVE s IN @@collection'
               . ' RETURN OLD' ;

        $binds =
        [
            '@collection' => $collection ,
            'days'        => $days ,
        ] ;

        if( $batchSize > 0 )
        {
            $binds[ 'batchSize' ] = $batchSize ;
        }

        $rows = $this->getDocuments( $query , $binds , [] , true ) ;

        return count( $rows ) ;
    }
}
