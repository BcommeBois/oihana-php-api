<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\auth\AuthAuditAnonymizeCommand;
use oihana\api\commands\auth\AuthSuperadminDeleteCommand;
use oihana\api\commands\tests\traits\FarPastFixturesTrait;
use oihana\api\controllers\auth\PasswordResetConfirmController;
use oihana\api\enums\AuditResource;
use oihana\arango\auth\traits\models\AuditLogsModelTrait;
use oihana\arango\enums\Arango;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\enums\Char;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;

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

use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\enumerations\AuditActionType;

/**
 * End-to-end smoke for the GDPR audit logs anonymize command.
 *
 * Inserts nine deterministic fake audit log rows in the Arango
 * `audit_logs` collection : four carrying a different IP shape (IPv4,
 * IPv6, `null`, malformed string), three without an agent (the try of a
 * password, the trace of a command, the deletion of a superadmin), one
 * about an account, and one old enough to lose what was sent, not to be anonymized. Three
 * safety fixtures (too-young row, already-anonymized row, trace of a
 * command as old as the latter) MUST stay untouched.
 * Then invokes `command:auth:audit:anonymize` with two thresholds that only
 * the retro-dated rows cross : no real audit log is that old, none is
 * touched ({@see FarPastFixturesTrait}).
 *
 * Assertions :
 *
 *   - IPv4 → truncated to `/24` (last octet → 0).
 *   - IPv6 → truncated to `/48` (last 80 bits → 0).
 *   - `null` IP → stays `null`.
 *   - Malformed IP → pass-through (no-op contract of `anonymizeIp()`).
 *   - `agent` cleared on every anonymized row.
 *   - `identifier` cleared on every anonymized row.
 *   - `actor`, `errorMessage`, `object`, `reason`, `result`, `target` and
 *     `zitadelMessage` cleared on every anonymized row.
 *   - `anonymized` carries the date on every anonymized row.
 *   - `outcome` kept.
 *   - The key of an account gone from `path` and from `resourceId` ; the
 *     key of another resource kept.
 *   - `object` alone cleared on the row between the two thresholds.
 *   - Too-young row untouched.
 *   - Already-anonymized row untouched (it carries `anonymized`).
 *
 * The fixtures are tracked in `$fakeKeys` and dropped in a `finally`
 * block so a partial failure cannot leak rows. Pass `--keep-fixtures`
 * to investigate a failed assertion interactively.
 *
 * Usage :
 *
 * ```shell
 * bin/console.php command:auth:test:audit:anonymize
 * bin/console.php command:auth:test:audit:anonymize --keep-fixtures
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestAuditAnonymizeCommand extends Kernel
{
    /**
     * Creates a new AuthTestAuditAnonymizeCommand instance.
     *
     * @param string|null          $name      The name of the command.
     * @param Container|null       $container The container the model is read from, when `$init` gives its name.
     * @param array<string, mixed> $init      Supports :
     *                                        - {@see self::ANONYMIZE_COMMAND} : the name of the real command
     *                                        - {@see self::AUDIT_LOGS_MODEL} : the model of the audit logs, or its name in the container
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->initializeAuditLogsModel( $init , $container ) ;

        $this->anonymizeCommandName = is_string( $init[ self::ANONYMIZE_COMMAND ] ?? null )
                                    ? $init[ self::ANONYMIZE_COMMAND ]
                                    : null ;
    }

    use AuditLogsModelTrait  ,
        FarPastFixturesTrait ;

    /**
     * The key of the account one fixture is about. No account has it.
     */
    private const string ACCOUNT_KEY = '__test_audit_anonymize_account' ;

    /**
     * The path of the fixture about an account, the key left out.
     */
    private const string ACCOUNT_PATH = '/users/%s/roles/7' ;

    /**
     * The date the already-anonymized fixture carries, and must keep.
     */
    private const string ALREADY_ANONYMIZED = '2001-01-01T00:00:00Z' ;

    /**
     * `$init` key carrying the canonical name of the anonymize command.
     */
    public const string ANONYMIZE_COMMAND = 'anonymizeCommand' ;

    /**
     * How many days ago the fixture that loses what was sent, and nothing else, is dated.
     */
    private const int BODY_AGE_DAYS = 9000 ;

    /**
     * The threshold of what was sent, in days : about twenty-two years, older than any real row.
     */
    public const int BODY_THRESHOLD_DAYS = 8000 ;

    /**
     * What must be gone from every anonymized row.
     *
     * @var list<string>
     */
    private const array CLEARED =
    [
        Schema::ACTOR  ,
        AuthSuperadminDeleteCommand::AUDIT_FIELD_ERROR_MESSAGE ,
        PasswordResetConfirmController::AUDIT_FIELD_ZITADEL_MESSAGE ,
        Schema::OBJECT ,
        Oihana::REASON ,
        Schema::RESULT ,
        Schema::TARGET ,
    ] ;

    /**
     * Where the path of the fixtures starts : their tag follows, and is their `resourceId` too.
     */
    private const string FIXTURE_PATH = '/__test_audit_anonymize__/' ;

    /**
     * The outcome every fixture carries : the anonymization keeps it.
     */
    private const string OUTCOME = 'success' ;

    /**
     * Resolved canonical name of the anonymize command.
     */
    protected ?string $anonymizeCommandName = null ;

    /**
     * Fake audit log keys inserted during the run. Cleaned up in the
     * `finally` block so a partial failure cannot leak rows.
     *
     * @var array<int, string>
     */
    protected array $fakeKeys = [] ;

    /**
     * Declares the option `--keep-fixtures`.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addOption
        (
            name        : 'keep-fixtures' ,
            mode        : InputOption::VALUE_NONE ,
            description : 'Skip the cleanup phase. Useful when debugging an assertion failure interactively.'
        ) ;
    }

    /**
     * Inserts the fixtures, runs the real command, reads each row again, then deletes the fixtures.
     *
     * @param InputInterface  $input  The options of the run.
     * @param OutputInterface $output Where the report is written.
     *
     * @return int {@see ExitCode::SUCCESS} when every assertion holds, {@see ExitCode::FAILURE} otherwise.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'E2E — auth:audit:anonymize smoke' ) ;

        $keepFixtures = (bool) $input->getOption( 'keep-fixtures' ) ;

        if( $this->auditLogsModel === null || $this->anonymizeCommandName === null )
        {
            $io->error( 'Audit logs model / anonymize command name are missing — check the DI definition.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $passed = 0 ;
        $errors = [] ;

        try
        {
            $io->section( 'Setup — inserting fixtures' ) ;

            $ipv4Key    = $this->insertFakeAuditLog( $io , createdDaysAgo : self::FIXTURE_AGE_DAYS , agent : 'agent-ipv4'   , identifier : 'sub-ipv4'   , ip : '203.0.113.42'     , tag : 'ipv4'    ) ;
            $ipv6Key    = $this->insertFakeAuditLog( $io , createdDaysAgo : self::FIXTURE_AGE_DAYS , agent : 'agent-ipv6'   , identifier : 'sub-ipv6'   , ip : '2001:db8:cafe::1' , tag : 'ipv6'    ) ;
            $nullIpKey  = $this->insertFakeAuditLog( $io , createdDaysAgo : self::FIXTURE_AGE_DAYS , agent : 'agent-nullip' , identifier : null         , ip : null               , tag : 'nullip'  ) ;
            $weirdKey   = $this->insertFakeAuditLog( $io , createdDaysAgo : self::FIXTURE_AGE_DAYS , agent : 'agent-weird'  , identifier : 'sub-weird'  , ip : 'not-an-ip'        , tag : 'weird'   ) ;

            // Without an agent.
            $passwordKey   = $this->insertFakeAuditLog( $io , createdDaysAgo : self::FIXTURE_AGE_DAYS , agent : null , identifier : 'sub-password'   , ip : '203.0.113.77' , tag : 'password' ) ;

            $commandKey    = $this->insertFakeAuditLog( $io , createdDaysAgo : self::FIXTURE_AGE_DAYS , agent : null , identifier : null             , ip : null           , tag : 'command'    , extra :
            [
                Schema::ACTOR  => (object) [ Schema::NAME => 'account-of-the-server' ] ,
                Schema::RESULT => (object) [ Schema::NAME => 'result'                ] ,
            ]) ;

            $superadminKey = $this->insertFakeAuditLog( $io , createdDaysAgo : self::FIXTURE_AGE_DAYS , agent : null , identifier : 'sub-superadmin' , ip : null           , tag : 'superadmin' , extra :
            [
                Schema::ACTOR  => (object) [ Schema::EMAIL => 'actor@example.com'  ] ,
                Schema::TARGET => (object) [ Schema::EMAIL => 'target@example.com' ] ,
                Oihana::REASON => 'A reason written by hand' ,
                AuthSuperadminDeleteCommand::AUDIT_FIELD_ERROR_MESSAGE      => 'target@example.com was not found' ,
                PasswordResetConfirmController::AUDIT_FIELD_ZITADEL_MESSAGE => 'target@example.com : password too short' ,
            ]) ;

            // Between the two thresholds.
            $bodyKey  = $this->insertFakeAuditLog( $io , createdDaysAgo : self::BODY_AGE_DAYS , agent : 'agent-body'  , identifier : 'sub-body' , ip : '198.51.100.4' , tag : 'body'  ) ;
            $eventKey = $this->insertFakeAuditLog( $io , createdDaysAgo : self::BODY_AGE_DAYS , agent : 'agent-event' , identifier : null       , ip : '198.51.100.5' , tag : 'event' , extra : [ Oihana::EVENT => 'test.command' ] ) ;

            // Safety fixtures — MUST stay untouched.
            $youngKey   = $this->insertFakeAuditLog( $io , createdDaysAgo : 0                      , agent : 'agent-young'  , identifier : 'sub-young'  , ip : '198.51.100.2' , tag : 'young'   ) ;
            $alreadyKey = $this->insertFakeAuditLog( $io , createdDaysAgo : self::FIXTURE_AGE_DAYS , agent : null            , identifier : null         , ip : '198.51.100.3' , tag : 'already' , extra : [ AuthAuditAnonymizeCommand::ANONYMIZED => self::ALREADY_ANONYMIZED ] ) ;

            // About an account : its key is in the path, and in `resourceId`.
            $accountKey = $this->insertFakeAuditLog( $io , createdDaysAgo : self::FIXTURE_AGE_DAYS , agent : 'agent-account' , identifier : 'sub-account' , ip : '203.0.113.88' , tag : 'account' , extra :
            [
                Oihana::PATH        => sprintf( self::ACCOUNT_PATH , self::ACCOUNT_KEY ) ,
                Oihana::RESOURCE    => AuditResource::USERS ,
                Oihana::RESOURCE_ID => self::ACCOUNT_KEY ,
            ]) ;

            $required =
            [
                $ipv4Key     , $ipv6Key    , $nullIpKey , $weirdKey ,
                $passwordKey , $commandKey , $superadminKey ,
                $bodyKey     , $eventKey   ,
                $youngKey    , $alreadyKey ,
                $accountKey  ,
            ] ;

            if( count( array_filter( $required , fn( ?string $k ) => is_string( $k ) && $k !== '' ) ) !== count( $required ) )
            {
                $io->error( 'Failed to insert one or more fixtures — aborting.' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->writeln( sprintf( '  <info>·</info> inserted %d retro-dated fixtures' , count( $this->fakeKeys ) ) ) ;
            $io->newLine() ;

            $io->section( sprintf( 'Run — command:auth:audit:anonymize --days=%d --object-days=%d' , self::FIXTURE_THRESHOLD_DAYS , self::BODY_THRESHOLD_DAYS ) ) ;

            $exitCode = $this->invokeAnonymize( $output ) ;

            $io->writeln( sprintf( '  <info>·</info> anonymize exit code : %d' , $exitCode ) ) ;
            $io->newLine() ;

            [ $passed , $errors ] = $this->check
            (
                $io ,
                $exitCode === ExitCode::SUCCESS ,
                'anonymize command returned SUCCESS' ,
                $passed , $errors
            ) ;

            $io->section( 'Asserting anonymised rows' ) ;

            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $ipv4Key       , '203.0.113.0'     , 'IPv4 → /24'                  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $ipv6Key       , '2001:db8:cafe::' , 'IPv6 → /48'                  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $nullIpKey     , null              , 'null IP → null'              , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $weirdKey      , 'not-an-ip'       , 'malformed IP → pass-through' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $passwordKey   , '203.0.113.0'     , 'try of a password'           , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $commandKey    , null              , 'trace of a command'          , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $superadminKey , null              , 'deletion of a superadmin'    , $passed , $errors ) ;

            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $accountKey    , '203.0.113.0'     , 'about an account'            , $passed , $errors , sprintf( self::ACCOUNT_PATH , Char::ASTERISK ) , null ) ;

            $io->section( 'Asserting what loses its body alone' ) ;

            [ $passed , $errors ] = $this->assertUntouchedRow( $io , (string) $bodyKey , '198.51.100.4' , 'agent-body' , null , 'body cleared, the rest untouched' , $passed , $errors , expectBody : false ) ;

            $io->section( 'Asserting safety fixtures (left untouched)' ) ;

            [ $passed , $errors ] = $this->assertUntouchedRow( $io , (string) $eventKey   , '198.51.100.5' , 'agent-event' , null                     , 'trace of a command, body kept'    , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertUntouchedRow( $io , (string) $youngKey   , '198.51.100.2' , 'agent-young' , null                     , 'too-young row untouched'          , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertUntouchedRow( $io , (string) $alreadyKey , '198.51.100.3' , null          , self::ALREADY_ANONYMIZED , 'already-anonymized row untouched' , $passed , $errors ) ;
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
                $io->warning
                (
                    '--keep-fixtures was provided — leaving '
                    . count( $this->fakeKeys )
                    . ' fixture(s) in place. Drop them manually before the next run.'
                ) ;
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
     * Asserts that the row identified by `$key` was anonymized in line
     * with the pipeline contract : `agent` and what the trace holds about
     * a person are `null`, `anonymized` carries a date, `outcome` stays,
     * `ip` matches the expected truncation, `path` and `resourceId` no
     * longer have the key of an account.
     *
     * @param SymfonyStyle $io                 Where each assertion is written.
     * @param string       $key                The key of the row.
     * @param string|null  $expectedIp         The IP it must have, once truncated.
     * @param string       $label              What the row stands for, in the report.
     * @param int          $passed             How many assertions held so far.
     * @param list<string> $errors             The assertions that did not.
     * @param string|null  $expectedPath       The path it must have. `null` : the one the fixtures are given, whole.
     * @param string|null  $expectedResourceId The key of the resource it must have. Read only with `$expectedPath` : without
     *                                         it, the fixture keeps the one it was given.
     *
     * @return array{0:int,1:list<string>} The assertions that held so far, and the errors.
     */
    private function assertAnonymizedRow
    (
        SymfonyStyle $io ,
        string       $key ,
        ?string      $expectedIp ,
        string       $label ,
        int          $passed ,
        array        $errors ,
        ?string      $expectedPath       = null ,
        ?string      $expectedResourceId = null
    )
    :array
    {
        $row = $this->fetchAuditLog( $key ) ;

        if( $row === null )
        {
            $errors[] = $label . ' — row not found' ;
            $io->writeln( '  <error>✗</error> ' . $label . ' (row missing)' ) ;
            return [ $passed , $errors ] ;
        }

        // RGPD invariant : "no agent / object / identifier data" —
        // either the property is unset on the hydrated row or it is
        // explicitly null. Both shapes satisfy the contract, so
        // `?? null` treats them alike.
        $passed = $this->reportAssert( $io , ( $row->ip ?? null ) === $expectedIp                                                                       , $label . ' — ip'         , $passed , $errors , $row->ip ?? null , $expectedIp ) ;
        $passed = $this->reportAssert( $io , ( $row->agent ?? null ) === null                                                                           , $label . ' — agent'      , $passed , $errors , $row->agent ?? null , null ) ;
        $passed = $this->reportAssert( $io , !empty( $row->anonymized )                                                                                 , $label . ' — anonymized' , $passed , $errors , $row->anonymized ?? null , 'a date' ) ;
        $passed = $this->reportAssert( $io , ( $row->outcome ?? null ) === self::OUTCOME                                                                , $label . ' — outcome'    , $passed , $errors , $row->outcome ?? null , self::OUTCOME ) ;

        $left   = array_filter( self::CLEARED , fn( string $field ) :bool => isset( $row->{ $field } ) ) ;
        $passed = $this->reportAssert( $io , $left === []                                                                                               , $label . ' — cleared'    , $passed , $errors , implode( ', ' , $left ) , '' ) ;

        $path       = (string) ( $row->path ?? Char::EMPTY ) ;
        $resourceId = $row->resourceId ?? null ;
        $kept       = $expectedPath === null
                    ? str_starts_with( $path , self::FIXTURE_PATH ) && $path === self::FIXTURE_PATH . $resourceId
                    : $path === $expectedPath && $resourceId === $expectedResourceId ;

        $passed = $this->reportAssert( $io , ( $row->identifier ?? null ) === null                                                                      , $label . ' — identifier' , $passed , $errors , $row->identifier ?? null , null ) ;
        $passed = $this->reportAssert( $io , $kept                                                                                                      , $label . ' — path'       , $passed , $errors , [ $path , $resourceId ] , [ $expectedPath ?? self::FIXTURE_PATH , $expectedResourceId ] ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Asserts that the row identified by `$key` was NOT modified —
     * the IP, the agent, the body and the date of the anonymization still
     * match the values inserted at setup. With `$expectBody` on `false`,
     * the body alone is gone.
     *
     * @param SymfonyStyle $io                 Where each assertion is written.
     * @param string       $key                The key of the row.
     * @param string       $expectedIp         The IP it was given.
     * @param string|null  $expectedAgent      The agent it was given.
     * @param string|null  $expectedAnonymized The date of the anonymization it was given, `null` for none.
     * @param string       $label              What the row stands for, in the report.
     * @param int          $passed             How many assertions held so far.
     * @param list<string> $errors             The assertions that did not.
     * @param bool         $expectBody         Whether it still has what was sent.
     *
     * @return array{0:int,1:list<string>} The assertions that held so far, and the errors.
     */
    private function assertUntouchedRow
    (
        SymfonyStyle $io ,
        string       $key ,
        string       $expectedIp ,
        ?string      $expectedAgent ,
        ?string      $expectedAnonymized ,
        string       $label ,
        int          $passed ,
        array        $errors ,
        bool         $expectBody = true
    )
    :array
    {
        $row = $this->fetchAuditLog( $key ) ;

        if( $row === null )
        {
            $errors[] = $label . ' — row not found' ;
            $io->writeln( '  <error>✗</error> ' . $label . ' (row missing)' ) ;
            return [ $passed , $errors ] ;
        }

        $passed = $this->reportAssert( $io , ( $row->ip         ?? null ) === $expectedIp         , $label . ' — ip'         , $passed , $errors ) ;
        $passed = $this->reportAssert( $io , ( $row->agent      ?? null ) === $expectedAgent      , $label . ' — agent'      , $passed , $errors ) ;
        $passed = $this->reportAssert( $io , ( $row->anonymized ?? null ) === $expectedAnonymized , $label . ' — anonymized' , $passed , $errors , $row->anonymized ?? null , $expectedAnonymized ) ;
        $passed = $this->reportAssert( $io , isset( $row->object ) === $expectBody                , $label . ' — object'     , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Asserts a sub-condition for row-level assertions. Mutates the
     * errors list by reference.
     *
     * @param SymfonyStyle $io        Where the assertion is written.
     * @param bool         $condition Whether it holds.
     * @param string       $label     What it tells, in the report.
     * @param int          $passed    How many assertions held so far.
     * @param list<string> $errors    The assertions that did not : this one is added when it fails.
     * @param mixed        $actual    What was read, written with a failure.
     * @param mixed        $expected  What was expected, written with a failure.
     *
     * @return int How many assertions held, this one included.
     */
    private function reportAssert( SymfonyStyle $io , bool $condition , string $label , int $passed , array &$errors , mixed $actual = null , mixed $expected = null ) :int
    {
        if( $condition )
        {
            $io->writeln( '  <info>✓</info> ' . $label ) ;
            return $passed + 1 ;
        }

        $io->writeln
        (
            '  <error>✗</error> ' . $label
            . ' <comment>(actual: ' . var_export( $actual , true ) . ', expected: ' . var_export( $expected , true ) . ')</comment>'
        ) ;
        $errors[] = $label ;
        return $passed ;
    }

    /**
     * Top-level boolean assertion (for the command-exit-code check).
     *
     * @param SymfonyStyle $io        Where the assertion is written.
     * @param bool         $condition Whether it holds.
     * @param string       $label     What it tells, in the report.
     * @param int          $passed    How many assertions held so far.
     * @param list<string> $errors    The assertions that did not.
     *
     * @return array{0:int,1:list<string>} The assertions that held so far, and the errors.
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
     * failures are swallowed because the row may have already been
     * deleted.
     *
     * @param SymfonyStyle $io Where the number of rows deleted is written.
     *
     * @return void
     */
    private function cleanup( SymfonyStyle $io ) :void
    {
        if( $this->auditLogsModel === null || empty( $this->fakeKeys ) )
        {
            return ;
        }

        $io->section( 'Cleanup' ) ;

        $dropped = 0 ;

        foreach( $this->fakeKeys as $key )
        {
            try
            {
                $this->auditLogsModel->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $key ]) ;
                $dropped++ ;
            }
            catch( Throwable )
            {
                // Best-effort — the row was probably already dropped.
            }
        }

        $io->writeln( sprintf( '  <comment>·</comment> dropped %d residual fixture(s)' , $dropped ) ) ;
    }

    /**
     * Renders the final report.
     *
     * @param SymfonyStyle $io     Where the report is written.
     * @param int          $passed How many assertions held.
     * @param list<string> $errors The assertions that did not.
     *
     * @return void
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

        $io->success( 'auth:audit:anonymize end-to-end smoke green.' ) ;
    }

    /**
     * Re-reads an audit log row by `_key`, as it is stored : the model
     * serves neither the date of the anonymization nor the attributes of
     * a command, so an assertion on what it answers would prove nothing.
     *
     * @param string $key The key of the row.
     *
     * @return object|null The row, or `null` when it is not there or cannot be read.
     */
    private function fetchAuditLog( string $key ) :?object
    {
        if( $this->auditLogsModel === null )
        {
            return null ;
        }

        try
        {
            $rows = $this->auditLogsModel->getDocuments
            (
                'FOR doc IN @@collection FILTER doc._key == @key RETURN doc' ,
                [ '@collection' => $this->auditLogsModel->collection , 'key' => $key ] ,
                raw : true ,
            ) ;

            return is_object( $rows[ 0 ] ?? null ) ? $rows[ 0 ] : null ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }

    /**
     * Inserts a single fake audit log row. Returns the `_key` or `null`
     * on error.
     *
     * @param SymfonyStyle         $io             Where a failure is written.
     * @param int                  $createdDaysAgo How many days ago the row is dated.
     * @param string|null          $agent          The key of the user.
     * @param string|null          $identifier     The identifier of the user at the identity provider.
     * @param string|null          $ip             The IP of the request.
     * @param string               $tag            What tells the row from the others, in its path and its body.
     * @param array<string, mixed> $extra          The attributes only some traces have.
     *
     * @return string|null
     */
    private function insertFakeAuditLog
    (
        SymfonyStyle $io ,
        int          $createdDaysAgo ,
        ?string      $agent ,
        ?string      $identifier ,
        ?string      $ip ,
        string       $tag ,
        array        $extra = [] ,
    )
    :?string
    {
        if( $this->auditLogsModel === null )
        {
            return null ;
        }

        try
        {
            $created = gmdate( Iso8601Format::DATE_TIME_ZULU , time() - ( $createdDaysAgo * 86400 ) ) ;

            $doc =
            [
                Schema::ADDITIONAL_TYPE => AuditActionType::UPDATE ,
                Schema::AGENT           => $agent ,
                Schema::IDENTIFIER      => $identifier ,
                Oihana::IP              => $ip ,
                Oihana::METHOD          => HttpMethod::POST ,
                Oihana::PATH            => self::FIXTURE_PATH . $tag ,
                Oihana::RESOURCE        => '__test_audit_anonymize__' ,
                Oihana::RESOURCE_ID     => $tag ,
                Oihana::STATUS_CODE     => HttpStatusCode::OK ,
                Schema::OBJECT          => (object) [ 'tag' => $tag ] ,
                Oihana::OUTCOME         => self::OUTCOME ,
                Schema::CREATED         => $created ,
                Schema::MODIFIED        => $created ,
                ...$extra ,
            ] ;

            $inserted = $this->auditLogsModel->insert([ Arango::DOC => $doc ]) ;

            $key = is_object( $inserted ) ? ( $inserted->_key ?? null ) : null ;

            if( is_string( $key ) && $key !== '' )
            {
                $this->fakeKeys[] = $key ;

                // `Documents::insert()` forces `Schema::CREATED` to
                // `now()` via prepareDocumentClause, ignoring any
                // value supplied in the input doc. Reset it explicitly
                // here so the anonymize command's
                // `DATE_DIFF(created, now, 'd') >= N` filter can pick
                // up our retro-dated fixtures. Arango::CONDITIONS =>
                // [] disables the model's null-compression so this
                // single-field update is preserved verbatim.
                $this->auditLogsModel->update
                ([
                    Arango::VALUE      => $key ,
                    Arango::DOC        => [ Schema::CREATED => $created ] ,
                    Arango::CONDITIONS => [] ,
                ]) ;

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
     * Invokes the anonymize command in-process via the Symfony
     * Application registry, with both thresholds : without them it would take
     * the ones of the configuration, and reach the real rows.
     *
     * @param OutputInterface $output Where the command writes.
     *
     * @return int Its exit code.
     *
     * @throws Throwable
     */
    private function invokeAnonymize( OutputInterface $output ) :int
    {
        $command = $this->getApplication()?->find( (string) $this->anonymizeCommandName ) ;

        if( $command === null )
        {
            throw new \RuntimeException
            (
                'Anonymize command "' . $this->anonymizeCommandName . '" is not registered.'
            ) ;
        }

        $input = new ArrayInput
        ([
            '--days'        => (string) self::FIXTURE_THRESHOLD_DAYS ,
            '--object-days' => (string) self::BODY_THRESHOLD_DAYS    ,
        ]) ;

        $input->setInteractive( false ) ;

        return $command->run( $input , $output ) ;
    }
}
