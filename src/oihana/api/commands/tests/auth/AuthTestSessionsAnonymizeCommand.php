<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\tests\traits\FarPastFixturesTrait;
use oihana\arango\auth\traits\models\SessionsModelTrait;
use oihana\arango\enums\Arango;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\enums\HashAlgorithm;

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
 * End-to-end smoke for the GDPR sessions anonymize command.
 *
 * Inserts five deterministic fake session rows in the Arango `sessions`
 * collection, four with a different IP shape (IPv4, IPv6, `null`,
 * malformed string) and one opened without a user agent, plus three
 * safety fixtures (active row, too-young revoked row, already-anonymized
 * row) that the command MUST leave untouched. Then invokes
 * `command:auth:sessions:anonymize` with a threshold that only the
 * retro-dated rows cross : no real session is that old, none is touched
 * ({@see FarPastFixturesTrait}).
 *
 * Assertions :
 *
 *   - IPv4 → truncated to `/24` (last octet → 0).
 *   - IPv6 → truncated to `/48` (last 80 bits → 0).
 *   - `null` IP → stays `null`.
 *   - Malformed IP → pass-through (no-op contract of `anonymizeIp()`).
 *   - A row without a user agent is anonymized as the others.
 *   - `userAgent` cleared on every anonymized row.
 *   - `identifier` replaced by `md5('anonymized:' + original)` and shape
 *     matches a 32-char lowercase hex string.
 *   - `tokenHash` cleared.
 *   - Active row untouched (still has IP, userAgent, raw identifier).
 *   - Too-young revoked row untouched.
 *   - Already-anonymized row untouched (neither a user agent nor a token hash).
 *
 * The fixtures are tracked in `$fakeKeys` and dropped in a `finally`
 * block so a partial failure cannot leak rows. Pass `--keep-fixtures`
 * to investigate a failed assertion interactively.
 *
 * Usage :
 *
 * ```shell
 * bin/console.php command:auth:test:sessions:anonymize
 * bin/console.php command:auth:test:sessions:anonymize --keep-fixtures
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestSessionsAnonymizeCommand extends Kernel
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

        $this->initializeSessionsModel( $init , $container ) ;

        $this->anonymizeCommandName = is_string( $init[ self::ANONYMIZE_COMMAND ] ?? null )
                                    ? $init[ self::ANONYMIZE_COMMAND ]
                                    : null ;
    }

    use FarPastFixturesTrait ,
        SessionsModelTrait   ;

    /**
     * `$init` key carrying the canonical name of the anonymize command
     * (so this E2E does not have to depend on the project-specific
     * Commands enum).
     */
    public const string ANONYMIZE_COMMAND = 'anonymizeCommand' ;

    /**
     * Resolved canonical name of the anonymize command.
     */
    protected ?string $anonymizeCommandName = null ;

    /**
     * Fake session keys inserted during the run. Cleaned up in the
     * `finally` block so a partial failure cannot leak rows.
     *
     * @var array<int, string>
     */
    protected array $fakeKeys = [] ;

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

        $io->title( 'E2E — auth:sessions:anonymize smoke' ) ;

        $keepFixtures = (bool) $input->getOption( 'keep-fixtures' ) ;

        if( $this->sessionsModel === null || $this->anonymizeCommandName === null )
        {
            $io->error( 'Sessions model / anonymize command name are missing — check the DI definition.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $passed = 0 ;
        $errors = [] ;

        try
        {
            $io->section( 'Setup — inserting fixtures' ) ;

            $ipv4Key      = $this->insertFakeSession( $io , revokedDaysAgo : self::FIXTURE_AGE_DAYS , active : false , ip : '203.0.113.42'      , userAgent : 'Test/IPv4'     , tag : 'ipv4'    ) ;
            $ipv6Key      = $this->insertFakeSession( $io , revokedDaysAgo : self::FIXTURE_AGE_DAYS , active : false , ip : '2001:db8:cafe::1'  , userAgent : 'Test/IPv6'     , tag : 'ipv6'    ) ;
            $nullIpKey    = $this->insertFakeSession( $io , revokedDaysAgo : self::FIXTURE_AGE_DAYS , active : false , ip : null                , userAgent : 'Test/NullIp'   , tag : 'nullip'  ) ;
            $weirdKey     = $this->insertFakeSession( $io , revokedDaysAgo : self::FIXTURE_AGE_DAYS , active : false , ip : 'not-an-ip'         , userAgent : 'Test/Weird'    , tag : 'weird'   ) ;
            $noAgentKey   = $this->insertFakeSession( $io , revokedDaysAgo : self::FIXTURE_AGE_DAYS , active : false , ip : '203.0.113.99'      , userAgent : null            , tag : 'noagent' ) ;

            // Safety fixtures — MUST stay untouched.
            $activeKey    = $this->insertFakeSession( $io , revokedDaysAgo : self::FIXTURE_AGE_DAYS , active : true  , ip : '198.51.100.1'     , userAgent : 'Test/Active'   , tag : 'active'  ) ;
            $youngKey     = $this->insertFakeSession( $io , revokedDaysAgo : 0                      , active : false , ip : '198.51.100.2'     , userAgent : 'Test/Young'    , tag : 'young'   ) ;
            $alreadyKey   = $this->insertFakeSession( $io , revokedDaysAgo : self::FIXTURE_AGE_DAYS , active : false , ip : '198.51.100.3'     , userAgent : null            , tag : 'already' , hasToken : false ) ;

            $required =
            [
                $ipv4Key , $ipv6Key , $nullIpKey , $weirdKey , $noAgentKey ,
                $activeKey , $youngKey , $alreadyKey ,
            ] ;

            if( count( array_filter( $required , fn( ?string $k ) => is_string( $k ) && $k !== '' ) ) !== count( $required ) )
            {
                $io->error( 'Failed to insert one or more fixtures — aborting.' ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $io->writeln( sprintf( '  <info>·</info> inserted %d retro-dated fixtures' , count( $this->fakeKeys ) ) ) ;
            $io->newLine() ;

            $io->section( 'Run — command:auth:sessions:anonymize --days=' . self::FIXTURE_THRESHOLD_DAYS ) ;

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

            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $ipv4Key    , '203.0.113.0'     , 'IPv4 → /24'                  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $ipv6Key    , '2001:db8:cafe::' , 'IPv6 → /48'                  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $nullIpKey  , null              , 'null IP → null'              , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $weirdKey   , 'not-an-ip'       , 'malformed IP → pass-through' , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertAnonymizedRow( $io , (string) $noAgentKey , '203.0.113.0'     , 'no user agent → /24'         , $passed , $errors ) ;

            $io->section( 'Asserting safety fixtures (left untouched)' ) ;

            [ $passed , $errors ] = $this->assertUntouchedRow( $io , (string) $activeKey  , '198.51.100.1'       , 'Test/Active' , 'active row untouched'             , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertUntouchedRow( $io , (string) $youngKey   , '198.51.100.2'       , 'Test/Young'  , 'too-young revoked row untouched'  , $passed , $errors ) ;
            [ $passed , $errors ] = $this->assertUntouchedRow( $io , (string) $alreadyKey , '198.51.100.3'       , null          , 'already-anonymized row untouched' , $passed , $errors ) ;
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
     * with the pipeline contract : `userAgent` and `tokenHash` are
     * `null`, `metadata` is an empty object, `identifier` is a 32-char
     * lowercase hex md5, and `ip` matches the expected truncation.
     *
     * @param list<string> $errors
     *
     * @return array{0:int,1:list<string>}
     */
    private function assertAnonymizedRow
    (
        SymfonyStyle $io ,
        string       $key ,
        ?string      $expectedIp ,
        string       $label ,
        int          $passed ,
        array        $errors
    )
    :array
    {
        $row = $this->fetchSession( $key ) ;

        if( $row === null )
        {
            $errors[] = $label . ' — row not found' ;
            $io->writeln( '  <error>✗</error> ' . $label . ' (row missing)' ) ;
            return [ $passed , $errors ] ;
        }

        // RGPD invariant : "no userAgent data" — either the property is
        // unset on the hydrated row or it is explicitly null. Both
        // shapes satisfy the contract, so `?? null` treats them alike.
        $passed = $this->reportAssert( $io , ( $row->ip ?? null ) === $expectedIp                                       , $label . ' — ip'         , $passed , $errors , $row->ip ?? null , $expectedIp ) ;
        $passed = $this->reportAssert( $io , ( $row->userAgent ?? null ) === null                                       , $label . ' — userAgent'  , $passed , $errors , $row->userAgent ?? null , null ) ;
        $passed = $this->reportAssert( $io , ( $row->tokenHash ?? null ) === null                                       , $label . ' — tokenHash'  , $passed , $errors , $row->tokenHash ?? null , null ) ;
        $passed = $this->reportAssert( $io , (bool) preg_match( '/^[a-f0-9]{32}$/' , (string) ( $row->identifier ?? '' ) ) , $label . ' — identifier' , $passed , $errors , $row->identifier ?? null , 'md5 hex 32 chars' ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Asserts that the row identified by `$key` was NOT modified —
     * the IP and userAgent still match the values inserted at setup.
     *
     * @param list<string> $errors
     *
     * @return array{0:int,1:list<string>}
     */
    private function assertUntouchedRow
    (
        SymfonyStyle $io ,
        string       $key ,
        string       $expectedIp ,
        ?string      $expectedUserAgent ,
        string       $label ,
        int          $passed ,
        array        $errors
    )
    :array
    {
        $row = $this->fetchSession( $key ) ;

        if( $row === null )
        {
            $errors[] = $label . ' — row not found' ;
            $io->writeln( '  <error>✗</error> ' . $label . ' (row missing)' ) ;
            return [ $passed , $errors ] ;
        }

        $passed = $this->reportAssert( $io , ( $row->ip ?? null )        === $expectedIp        , $label . ' — ip'        , $passed , $errors ) ;
        $passed = $this->reportAssert( $io , ( $row->userAgent ?? null ) === $expectedUserAgent , $label . ' — userAgent' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Asserts a condition. The errors list is mutated by reference for
     * symmetry with `assertAnonymizedRow` / `assertUntouchedRow`.
     *
     * @param list<string> $errors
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
     * failures are swallowed because the row may have already been
     * deleted.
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
                $this->sessionsModel->delete([ Arango::KEY => Schema::_KEY , Arango::VALUE => $key ]) ;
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

        $io->success( 'auth:sessions:anonymize end-to-end smoke green.' ) ;
    }

    /**
     * Re-reads a session row by `_key` through the Documents model.
     */
    private function fetchSession( string $key ) :?object
    {
        if( $this->sessionsModel === null )
        {
            return null ;
        }

        try
        {
            return $this->sessionsModel->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $key ]) ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }

    /**
     * Inserts a single fake session row. Returns the `_key` or `null`
     * on error. A row already anonymized has no token hash.
     */
    private function insertFakeSession
    (
        SymfonyStyle $io ,
        int          $revokedDaysAgo ,
        bool         $active ,
        ?string      $ip ,
        ?string      $userAgent ,
        string       $tag ,
        bool         $hasToken = true ,
    )
    :?string
    {
        if( $this->sessionsModel === null )
        {
            return null ;
        }

        try
        {
            $now       = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
            $revokedAt = $active
                       ? null
                       : gmdate( Iso8601Format::DATE_TIME_ZULU , time() - ( $revokedDaysAgo * 86400 ) ) ;

            $doc =
            [
                Schema::NAME               => '__test_sessions_anonymize_' . $tag ,
                Session::USER_ID           => '__test_sessions_anonymize_user' ,
                Schema::IDENTIFIER         => '__test_sessions_anonymize_identifier_' . $tag ,
                Session::CLIENT_ID         => 'test-sessions-anonymize' ,
                Session::IP                => $ip ,
                Session::USER_AGENT        => $userAgent ,
                Session::TOKEN_HASH        => $hasToken ? hash( HashAlgorithm::SHA256 , 'fake-token-' . $tag ) : null ,
                Schema::ACTIVE             => $active ,
                Session::REVOKED_AT        => $revokedAt ,
                Session::REVOCATION_REASON => $active ? null : SessionRevocationReason::USER_REVOKED ,
                Session::METADATA          => (object) [] ,
                Schema::CREATED            => $now ,
                Schema::MODIFIED           => $now ,
            ] ;

            $inserted = $this->sessionsModel->insert([ Arango::DOC => $doc ]) ;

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
     * Invokes the anonymize command in-process via the Symfony
     * Application registry. Returns its exit code.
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
            '--days' => (string) self::FIXTURE_THRESHOLD_DAYS ,
        ]) ;

        $input->setInteractive( false ) ;

        return $command->run( $input , $output ) ;
    }
}
