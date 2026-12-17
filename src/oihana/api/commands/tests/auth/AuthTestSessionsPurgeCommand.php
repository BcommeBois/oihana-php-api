<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\enums\Arango;
use oihana\arango\models\traits\ArangoTrait;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use xyz\oihana\schema\auth\Session;
use xyz\oihana\schema\constants\SessionRevocationReason;

/**
 * End-to-end smoke for the GDPR sessions purge command.
 *
 * Inserts a deterministic set of fake session rows in the Arango
 * `sessions` collection — some retro-dated past the purge threshold,
 * some too young to be eligible, plus one row whose `active=true`
 * status keeps it out of scope regardless of age — then invokes
 * `command:auth:sessions:purge` with a short `--older-than` value
 * (chosen above the default `anonymizeAfter` so the invariant guard
 * does not trip). Asserts that exactly the eligible rows have
 * disappeared and that the ineligible ones survive.
 *
 * The fixtures are tracked in `$fakeKeys` and dropped in a `finally`
 * block so a partial failure cannot leak rows.
 *
 * Usage :
 *
 * ```shell
 * bin/console.php command:auth:test:sessions:purge
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestSessionsPurgeCommand extends Kernel
{
    use ArangoTrait ;

    /**
     * `$init` key carrying the Arango collection holding session rows.
     */
    public const string SESSIONS_COLLECTION = 'sessionsCollection' ;

    /**
     * `$init` key carrying the container service id of the sessions
     * model used to insert and drop the fixtures.
     */
    public const string SESSIONS_MODEL = 'sessionsModel' ;

    /**
     * `$init` key carrying the canonical name of the purge command
     * (so this E2E does not have to depend on the project-specific
     * Commands enum).
     */
    public const string PURGE_COMMAND = 'purgeCommand' ;

    /**
     * The `--older-than` value passed to the purge command. Set well
     * above the default `anonymizeAfter` of 30 so the invariant guard
     * stays green. Values below 30 are ineligible by construction.
     */
    public const int PURGE_THRESHOLD_DAYS = 60 ;

    /**
     * Number of days back used to retro-date the rows that MUST be
     * purged. Comfortably above `PURGE_THRESHOLD_DAYS`.
     */
    public const int OLD_REVOKED_AT_DAYS = 400 ;

    /**
     * Number of days back used to retro-date the row that MUST
     * survive because it is too young. Below `PURGE_THRESHOLD_DAYS`.
     */
    public const int RECENT_REVOKED_AT_DAYS = 20 ;

    /**
     * Fake session keys inserted during the run. Cleaned up in the
     * `finally` block so a partial failure cannot leak rows.
     *
     * @var array<int, string>
     */
    protected array $fakeKeys = [] ;

    /**
     * Resolved canonical name of the purge command.
     */
    protected ?string $purgeCommandName = null ;

    /**
     * Resolved sessions collection name.
     */
    protected ?string $sessionsCollection = null ;

    /**
     * Resolved container service id of the sessions model.
     */
    protected ?string $sessionsModel = null ;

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

        $this->purgeCommandName   = is_string( $init[ self::PURGE_COMMAND       ] ?? null ) ? $init[ self::PURGE_COMMAND       ] : null ;
        $this->sessionsCollection = is_string( $init[ self::SESSIONS_COLLECTION ] ?? null ) ? $init[ self::SESSIONS_COLLECTION ] : null ;
        $this->sessionsModel      = is_string( $init[ self::SESSIONS_MODEL      ] ?? null ) ? $init[ self::SESSIONS_MODEL      ] : null ;
    }

    protected function configure() :void
    {
        $this->addOption
        (
            name        : 'keep-fixtures' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Skip the cleanup phase. Useful when debugging an assertion failure interactively.'
        ) ;
    }

    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'E2E — auth:sessions:purge smoke' ) ;

        $keepFixtures = (bool) $input->getOption( 'keep-fixtures' ) ;

        if( $this->sessionsModel === null || $this->sessionsCollection === null || $this->purgeCommandName === null )
        {
            $io->error( 'Sessions model / collection / purge command name are missing — check the DI definition.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $passed = 0 ;
        $errors = [] ;

        try
        {
            $io->section( 'Setup — inserting fixtures' ) ;

            $oldKeys =
            [
                $this->insertFakeSession( $io , revokedDaysAgo : self::OLD_REVOKED_AT_DAYS , active : false , tag : 'old-1' ) ,
                $this->insertFakeSession( $io , revokedDaysAgo : self::OLD_REVOKED_AT_DAYS , active : false , tag : 'old-2' ) ,
                $this->insertFakeSession( $io , revokedDaysAgo : self::OLD_REVOKED_AT_DAYS , active : false , tag : 'old-3' ) ,
            ] ;

            $youngKey  = $this->insertFakeSession( $io , revokedDaysAgo : self::RECENT_REVOKED_AT_DAYS , active : false , tag : 'young' ) ;
            $activeKey = $this->insertFakeSession( $io , revokedDaysAgo : self::OLD_REVOKED_AT_DAYS    , active : true  , tag : 'active' ) ;

            $oldKeys = array_values( array_filter( $oldKeys , fn( ?string $k ) => is_string( $k ) && $k !== '' ) ) ;

            if( count( $oldKeys ) !== 3 || $youngKey === null || $activeKey === null )
            {
                $io->error( 'Failed to insert one or more fixtures — aborting.' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->writeln( sprintf( '  <info>·</info> inserted %d retro-dated fixtures', count( $this->fakeKeys ) ) ) ;
            $io->newLine() ;

            $io->section( 'Run — command:auth:sessions:purge --yes --older-than=' . self::PURGE_THRESHOLD_DAYS ) ;

            $purgeStatus = $this->invokePurge( $output ) ;

            $io->writeln( sprintf( '  <info>·</info> purge exit code : %d', $purgeStatus ) ) ;
            $io->newLine() ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                $purgeStatus === ExitCode::SUCCESS ,
                'purge command returned SUCCESS' ,
                $passed , $errors
            ) ;

            $io->section( 'Asserting fixture state' ) ;

            $remainingOld = $this->countMatchingKeys( $oldKeys ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $remainingOld === 0 ,
                sprintf( 'all %d eligible rows physically deleted (got %d remaining)' , count( $oldKeys ) , $remainingOld ) ,
                $passed , $errors
            ) ;

            $youngStillThere = $this->countMatchingKeys( [ $youngKey ] ) === 1 ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $youngStillThere ,
                'too-young row survived (revokedAt within threshold)' ,
                $passed , $errors
            ) ;

            $activeStillThere = $this->countMatchingKeys( [ $activeKey ] ) === 1 ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $activeStillThere ,
                'active=true row survived regardless of age' ,
                $passed , $errors
            ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'E2E run failed : ' . $e->getMessage() ) ;
            $errors[] = $e->getMessage() ;
        }
        finally
        {
            if( $keepFixtures )
            {
                $io->warning( '--keep-fixtures was provided — leaving '
                    . count( $this->fakeKeys )
                    . ' fixture(s) in place. Drop them manually before the next run.' ) ;
            }
            else
            {
                $this->cleanup( $io ) ;
            }
        }

        $this->displayReport( $io , $passed , $errors ) ;

        return $this->endCommand
        (
            $input ,
            $output ,
            empty( $errors ) ? ExitCode::SUCCESS : ExitCode::FAILURE ,
            $timestamp
        ) ;
    }

    /**
     * Asserts a condition and records the pass / failure on the
     * provided counters. Returns the updated tuple.
     *
     * @param list<string> $errors
     *
     * @return array{0:int,1:list<string>}
     */
    private function check( SymfonyStyle $io , bool $condition , string $label , int $passed , array $errors ) :array
    {
        if( $condition )
        {
            $io->writeln( '  <info>✓</info> ' . $label ) ;
            return [ $passed + 1 , $errors ] ;
        }

        $io->writeln( '  <error>✗</error> ' . $label ) ;
        $errors[] = $label ;
        return [ $passed , $errors ] ;
    }

    /**
     * Drops every fixture inserted during the run. Best-effort —
     * failures are swallowed because the rows might already have been
     * purged by the command under test.
     */
    private function cleanup( SymfonyStyle $io ) :void
    {
        if( $this->sessionsModel === null || empty( $this->fakeKeys ) )
        {
            return ;
        }

        $io->section( 'Cleanup' ) ;

        $dropped = 0 ;

        foreach( $this->fakeKeys as $key )
        {
            try
            {
                $this->container->get( $this->sessionsModel )->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $key ]) ;
                $dropped++ ;
            }
            catch( Throwable )
            {
                // Best-effort — the row was probably purged.
            }
        }

        $io->writeln( sprintf( '  <comment>·</comment> dropped %d residual fixture(s)' , $dropped ) ) ;
    }

    /**
     * Counts how many of the provided keys are still present in the
     * sessions collection.
     *
     * @param list<string> $keys
     *
     * @throws Throwable
     */
    private function countMatchingKeys( array $keys ) :int
    {
        if( empty( $keys ) || $this->sessionsCollection === null )
        {
            return 0 ;
        }

        $query = 'FOR s IN @@collection'
               . ' FILTER s._key IN @keys'
               . ' COLLECT WITH COUNT INTO total'
               . ' RETURN total' ;

        $binds =
        [
            '@collection' => $this->sessionsCollection ,
            'keys'        => $keys ,
        ] ;

        $rows = $this->getDocuments( $query , $binds , [] , true ) ;

        return (int) ( $rows[ 0 ] ?? 0 ) ;
    }

    /**
     * Renders the final report.
     *
     * @param list<string> $errors
     */
    private function displayReport( SymfonyStyle $io , int $passed , array $errors ) :void
    {
        $io->newLine() ;
        $io->section( 'Report' ) ;
        $io->writeln( sprintf( '  <info>✓</info> %d assertion(s) passed' , $passed ) ) ;

        if( !empty( $errors ) )
        {
            $io->writeln( sprintf( '  <error>✗</error> %d assertion(s) failed :' , count( $errors ) ) ) ;
            foreach( $errors as $error )
            {
                $io->writeln( '    · ' . $error ) ;
            }
            return ;
        }

        $io->success( 'auth:sessions:purge end-to-end smoke green.' ) ;
    }

    /**
     * Inserts a single fake session row matching the requested age +
     * active flag. Returns the new `_key` or `null` on error.
     */
    private function insertFakeSession( SymfonyStyle $io , int $revokedDaysAgo , bool $active , string $tag ) :?string
    {
        if( $this->sessionsModel === null )
        {
            return null ;
        }

        try
        {
            $sessionsModel = $this->container->get( $this->sessionsModel ) ;

            $now       = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
            $revokedAt = gmdate( Iso8601Format::DATE_TIME_ZULU , time() - ( $revokedDaysAgo * 86400 ) ) ;

            $doc =
            [
                Schema::NAME               => '__test_sessions_purge_' . $tag ,
                Session::USER_ID           => '__test_sessions_purge_user' ,
                Schema::IDENTIFIER         => '__test_sessions_purge_identifier_' . $tag ,
                Session::CLIENT_ID         => 'test-sessions-purge' ,
                Session::IP                => '203.0.113.99' ,
                Session::USER_AGENT        => 'AuthTestSessionsPurgeCommand/1.0/' . $tag ,
                Session::TOKEN_HASH        => 'fake-purge-hash-' . bin2hex( random_bytes( 8 ) ) ,
                Schema::ACTIVE             => $active ,
                Session::REVOKED_AT        => $active ? null : $revokedAt ,
                Session::REVOCATION_REASON => $active ? null : SessionRevocationReason::EMERGENCY_REVOKE ,
                Session::METADATA          => (object) [] ,
                Schema::CREATED            => $now ,
                Schema::MODIFIED           => $now ,
            ] ;

            $inserted = $sessionsModel->insert([ Arango::DOC => $doc ]) ;

            $key = is_object( $inserted ) ? ( $inserted->_key ?? null ) : null ;

            if( is_string( $key ) && $key !== '' )
            {
                $this->fakeKeys[] = $key ;
                return $key ;
            }

            return null ;
        }
        catch( Throwable $e )
        {
            $io->writeln( '  <comment>·</comment> insert error (' . $tag . ') : ' . $e->getMessage() ) ;
            return null ;
        }
    }

    /**
     * Invokes the purge command in-process via the Symfony
     * Application registry. Returns its exit code.
     *
     * @throws Throwable
     */
    private function invokePurge( OutputInterface $output ) :int
    {
        $command = $this->getApplication()?->find( $this->purgeCommandName ) ;

        if( $command === null )
        {
            throw new \RuntimeException( 'Purge command "' . $this->purgeCommandName . '" is not registered.' ) ;
        }

        $input = new ArrayInput
        ([
            '--yes'        => true ,
            '--older-than' => (string) self::PURGE_THRESHOLD_DAYS ,
        ]) ;

        $input->setInteractive( false ) ;

        return $command->run( $input , $output ) ;
    }
}
