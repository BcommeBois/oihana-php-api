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
 * End-to-end smoke for the sessions reconcile command.
 *
 * Inserts a deterministic set of fake session rows in the Arango
 * `sessions` collection :
 *
 * - one `active=true` with a fake Zitadel sid (manufactured so it
 *   does not exist on the real Zitadel — `GET /v2/sessions/{sid}`
 *   answers `404`). MUST be detected as orphaned and flipped to
 *   `active=false` with `revocationReason=orphaned` after `--yes`.
 * - one `active=true` without sid and without userId. MUST be
 *   counted as an M2M-like row in the report and left untouched.
 * - one `active=true` without sid but with a non-empty userId.
 *   MUST be counted as a user-bound legacy row in the report and
 *   left untouched.
 * - one `active=false` with a fake sid. MUST be ignored entirely
 *   (the reconcile sweep only audits active rows).
 *
 * Fixtures are tracked in `$fakeKeys` and dropped in a `finally`
 * block so a partial failure cannot leak rows.
 *
 * Usage :
 *
 * ```shell
 * bin/console.php command:auth:test:sessions:reconcile
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestSessionsReconcileCommand extends Kernel
{
    use ArangoTrait ;

    /**
     * `$init` key carrying the canonical name of the reconcile
     * command to invoke (so this E2E does not have to depend on
     * the project-specific Commands enum).
     */
    public const string RECONCILE_COMMAND = 'reconcileCommand' ;

    /**
     * `$init` key carrying the Arango collection holding session
     * rows.
     */
    public const string SESSIONS_COLLECTION = 'sessionsCollection' ;

    /**
     * `$init` key carrying the container service id of the sessions
     * model used to insert and drop the fixtures.
     */
    public const string SESSIONS_MODEL = 'sessionsModel' ;

    /**
     * Fake session keys inserted during the run. Cleaned up in the
     * `finally` block so a partial failure cannot leak rows.
     *
     * @var array<int, string>
     */
    protected array $fakeKeys = [] ;

    /**
     * Resolved canonical name of the reconcile command.
     */
    protected ?string $reconcileCommandName = null ;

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

        $this->reconcileCommandName = is_string( $init[ self::RECONCILE_COMMAND   ] ?? null ) ? $init[ self::RECONCILE_COMMAND   ] : null ;
        $this->sessionsCollection   = is_string( $init[ self::SESSIONS_COLLECTION ] ?? null ) ? $init[ self::SESSIONS_COLLECTION ] : null ;
        $this->sessionsModel        = is_string( $init[ self::SESSIONS_MODEL      ] ?? null ) ? $init[ self::SESSIONS_MODEL      ] : null ;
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

        $io->title( 'E2E — auth:sessions:reconcile smoke' ) ;

        $keepFixtures = (bool) $input->getOption( 'keep-fixtures' ) ;

        if( $this->sessionsModel === null || $this->sessionsCollection === null || $this->reconcileCommandName === null )
        {
            $io->error( 'Sessions model / collection / reconcile command name are missing — check the DI definition.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $passed = 0 ;
        $errors = [] ;

        try
        {
            $io->section( 'Setup — inserting fixtures' ) ;

            $orphanSid     = 'fake-zitadel-sid-orphan-' . bin2hex( random_bytes( 8 ) ) ;
            $alreadyDeadSid = 'fake-zitadel-sid-dead-' . bin2hex( random_bytes( 8 ) ) ;

            $orphanKey      = $this->insertFakeSession( $io , active : true  , sid : $orphanSid     , userId : 'fake-user-orphan' , tag : 'orphan'    ) ;
            $m2mKey         = $this->insertFakeSession( $io , active : true  , sid : null           , userId : null               , tag : 'm2m'       ) ;
            $userNoSidKey   = $this->insertFakeSession( $io , active : true  , sid : null           , userId : 'fake-user-legacy' , tag : 'user-bound') ;
            $alreadyDeadKey = $this->insertFakeSession( $io , active : false , sid : $alreadyDeadSid , userId : 'fake-user-dead'  , tag : 'dead'      ) ;

            if( !$orphanKey || !$m2mKey || !$userNoSidKey || !$alreadyDeadKey )
            {
                $io->error( 'Failed to insert one or more fixtures — aborting.' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->writeln( sprintf( '  <info>·</info> inserted %d fixtures' , count( $this->fakeKeys ) ) ) ;
            $io->newLine() ;

            $io->section( 'Run — command:auth:sessions:reconcile --yes' ) ;

            $reconcileStatus = $this->invokeReconcile( $output ) ;
            $io->writeln( sprintf( '  <info>·</info> reconcile exit code : %d' , $reconcileStatus ) ) ;
            $io->newLine() ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                $reconcileStatus === ExitCode::SUCCESS ,
                'reconcile command returned SUCCESS' ,
                $passed , $errors
            ) ;

            $io->section( 'Asserting fixture state' ) ;

            $orphan = $this->fetchRow( $orphanKey ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $orphan !== null && ( $orphan[ Schema::ACTIVE ] ?? null ) === false ,
                'orphan row was flipped to active=false' ,
                $passed , $errors
            ) ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                $orphan !== null && ( $orphan[ Session::REVOCATION_REASON ] ?? null ) === SessionRevocationReason::ORPHANED ,
                'orphan row carries revocationReason=orphaned' ,
                $passed , $errors
            ) ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                $orphan !== null && is_string( $orphan[ Session::REVOKED_AT ] ?? null ) && ( $orphan[ Session::REVOKED_AT ] !== '' ) ,
                'orphan row carries a non-empty revokedAt timestamp' ,
                $passed , $errors
            ) ;

            $m2m = $this->fetchRow( $m2mKey ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $m2m !== null && ( $m2m[ Schema::ACTIVE ] ?? null ) === true ,
                'M2M-like row (no sid, no userId) survived untouched' ,
                $passed , $errors
            ) ;

            $userNoSid = $this->fetchRow( $userNoSidKey ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $userNoSid !== null && ( $userNoSid[ Schema::ACTIVE ] ?? null ) === true ,
                'user-bound legacy row (no sid, with userId) survived untouched' ,
                $passed , $errors
            ) ;

            $dead = $this->fetchRow( $alreadyDeadKey ) ;
            [ $passed , $errors ] = $this->check
            (
                $io ,
                $dead !== null && ( $dead[ Schema::ACTIVE ] ?? null ) === false ,
                'already-revoked row (active=false) stays as-is' ,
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
     * failures are swallowed because the row might have been
     * touched / removed by the command under test.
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
                // Best-effort — the row may already be gone.
            }
        }

        $io->writeln( sprintf( '  <comment>·</comment> dropped %d residual fixture(s)' , $dropped ) ) ;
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

        $io->success( 'auth:sessions:reconcile end-to-end smoke green.' ) ;
    }

    /**
     * Reads a session row by `_key`. Returns the row as an
     * associative array or `null` when the row is missing /
     * on AQL error.
     *
     * @return array<string,mixed>|null
     */
    private function fetchRow( string $key ) :?array
    {
        if( $this->sessionsCollection === null )
        {
            return null ;
        }

        try
        {
            $query = 'FOR s IN @@collection FILTER s._key == @key LIMIT 1 RETURN s' ;
            $binds =
            [
                '@collection' => $this->sessionsCollection ,
                'key'         => $key ,
            ] ;

            $rows = $this->getDocuments( $query , $binds , [] , true ) ;
            $row  = $rows[ 0 ] ?? null ;

            if( is_object( $row ) )
            {
                return json_decode( json_encode( $row ) , true ) ;
            }

            return is_array( $row ) ? $row : null ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }

    /**
     * Inserts a single fake session row matching the requested
     * shape. Returns the new `_key` or `null` on error.
     */
    private function insertFakeSession
    (
        SymfonyStyle $io ,
        bool         $active ,
        ?string      $sid ,
        ?string      $userId ,
        string       $tag
    )
    :?string
    {
        if( $this->sessionsModel === null )
        {
            return null ;
        }

        try
        {
            $sessionsModel = $this->container->get( $this->sessionsModel ) ;

            $now       = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
            $revokedAt = $active ? null : gmdate( Iso8601Format::DATE_TIME_ZULU , time() - 86400 ) ;

            $doc =
            [
                Schema::NAME               => '__test_sessions_reconcile_' . $tag ,
                Session::USER_ID           => $userId ?? '' ,
                Schema::IDENTIFIER         => '__test_sessions_reconcile_identifier_' . $tag ,
                Session::CLIENT_ID         => 'test-sessions-reconcile' ,
                Session::IP                => '203.0.113.77' ,
                Session::USER_AGENT        => 'AuthTestSessionsReconcileCommand/1.0/' . $tag ,
                Session::TOKEN_HASH        => 'fake-reconcile-hash-' . bin2hex( random_bytes( 8 ) ) ,
                Schema::ACTIVE             => $active ,
                Session::REVOKED_AT        => $revokedAt ,
                Session::REVOCATION_REASON => $active ? null : SessionRevocationReason::ADMIN_REVOKED ,
                Session::METADATA          => (object) [] ,
                Schema::CREATED            => $now ,
                Schema::MODIFIED           => $now ,
            ] ;

            if( is_string( $sid ) && $sid !== '' )
            {
                $doc[ Schema::ID ] = $sid ;
            }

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
     * Invokes the reconcile command in-process via the Symfony
     * Application registry. Returns its exit code.
     *
     * @throws Throwable
     */
    private function invokeReconcile( OutputInterface $output ) :int
    {
        $command = $this->getApplication()?->find( $this->reconcileCommandName ) ;

        if( $command === null )
        {
            throw new \RuntimeException( 'Reconcile command "' . $this->reconcileCommandName . '" is not registered.' ) ;
        }

        $input = new ArrayInput
        ([
            '--yes' => true ,
        ]) ;

        $input->setInteractive( false ) ;

        return $command->run( $input , $output ) ;
    }
}
