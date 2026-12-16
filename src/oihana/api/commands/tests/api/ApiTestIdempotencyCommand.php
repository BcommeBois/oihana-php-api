<?php

namespace oihana\api\commands\tests\api ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Random\RandomException;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;
use oihana\api\commands\tests\auth\traits\ApiClientTrait;
use oihana\api\commands\tests\traits\ApiTestStepsTrait;
use oihana\api\enums\ApiReason;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\enums\Boolean;
use oihana\enums\http\GuzzleOption;
use oihana\enums\http\HttpHeader;
use oihana\enums\Output;

use org\schema\constants\Schema;

/**
 * Live E2E test of the `Idempotency-Key` guard, on a real write : the creation of a meeting.
 *
 * A meeting is the right write to replay because nothing else makes it unique : without the
 * guard, every replay books one more. Each step draws its own keys and creates its own
 * meetings, so `--step` may run any of them alone ; every meeting created is removed at the
 * end, whatever the steps answered.
 *
 * Steps :
 * - **Step 1** — a first send runs the action : `2xx`, no `Idempotent-Replayed`, one meeting more.
 * - **Step 2** — a replay serves the first answer : same status, same body byte for byte, same
 *   key, `Idempotent-Replayed: true`, and still ONE meeting more — counted on the collection.
 * - **Step 3** — the same key with another body is refused : `422 idempotency_key_reused`.
 * - **Step 4** — a write without key passes as before : two sends, two meetings.
 * - **Step 5** — a key of 300 characters is refused : `400 idempotency_key_invalid`, no meeting.
 *
 * 🚨 The counts read the whole collection : another write landing on the same server during the
 * run shifts them. Run it on a quiet server (the staging), and run it again before reading a red.
 *
 * Usage :
 * ```shell
 * bun api:test:idempotency --token <access_token>
 * bun api:test:idempotency --token <access_token> --step=2
 * ```
 *
 * @package oihana\api\commands\tests\api
 * @author  Marc Alcaraz
 */
class ApiTestIdempotencyCommand extends Kernel
{
    /**
     * Creates a new ApiTestIdempotencyCommand instance.
     *
     * @param string|null          $name      The command name.
     * @param Container            $container The DI container.
     * @param array<string, mixed> $init      Supports {@see self::APPOINTMENTS_PATH}, {@see self::ME_PATH} and the API client keys.
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , Container $container , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;
        $this->initializeApiClient( $init ) ;

        $appointmentsPath = $init[ self::APPOINTMENTS_PATH ] ?? null ;
        $mePath           = $init[ self::ME_PATH           ] ?? null ;

        $this->appointmentsPath = is_string( $appointmentsPath ) && $appointmentsPath !== '' ? $appointmentsPath : $this->appointmentsPath ;
        $this->mePath           = is_string( $mePath           ) && $mePath           !== '' ? $mePath           : $this->mePath ;
    }

    use ApiAssertionsTrait ,
        ApiClientTrait     ,
        ApiTestStepsTrait  ;

    /**
     * Initialization key for the path of the meetings.
     */
    public const string APPOINTMENTS_PATH = 'appointmentsPath' ;

    /**
     * Total number of steps exposed by the `--step` option.
     */
    public const int MAX_STEP = 5 ;

    /**
     * Initialization key for the path the caller reads its own account on.
     */
    public const string ME_PATH = 'mePath' ;

    /**
     * The name prefix of every meeting this test creates.
     */
    public const string TEST_PREFIX = '__test_idem_' ;

    /**
     * The slot of the meetings — far in the future, out of any real diary.
     */
    private const string SLOT_START = '2035-10-01T09:00:00+02:00' ;

    /**
     * The path of the meetings.
     */
    protected string $appointmentsPath = '/appointments' ;

    /**
     * The keys of the meetings created by the run, removed at the end.
     *
     * @var list<string>
     */
    protected array $created = [] ;

    /**
     * The path the caller reads its own account on.
     */
    protected string $mePath = '/me' ;

    /**
     * The Arango `_key` of the caller's account, the organizer of every meeting.
     */
    protected string $organizer = '' ;

    /**
     * Configures the current command.
     */
    protected function configure() :void
    {
        $this->configureApiClientOptions() ;
        $this->configureStepOption( self::MAX_STEP ) ;
    }

    /**
     * Executes the current command.
     *
     * @param InputInterface  $input  The console input.
     * @param OutputInterface $output The console output.
     *
     * @return int The exit code.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Idempotency-Key — Live E2E' ) ;

        $client = $this->buildApiClient( $input , $io ) ;

        if( $client === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $steps = $this->resolveRequestedSteps( $input , $io , self::MAX_STEP ) ;

        if( $steps === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $errors = 0 ;
        $passed = 0 ;

        try
        {
            $io->section( 'Setup — the organizer of the meetings' ) ;

            $me  = $this->apiGet( $client , $this->mePath ) ;
            $key = is_array( $me ) ? ( $me[ Schema::_KEY ] ?? null ) : null ;

            if( !is_string( $key ) || $key === '' )
            {
                $io->error( "Authentication failed — $this->mePath did not return an account" ) ;
                return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
            }

            $this->organizer = $key ;

            $io->writeln( "  <info>✓</info> The meetings are organized by <comment>$key</comment>" ) ;

            [ $passed , $errors ] = $this->runRequestedSteps
            (
                $io ,
                $steps ,
                fn( int $step , int $passed , int $errors ) :array => match( $step )
                {
                    1 => $this->runStep1( $io , $client , $passed , $errors ) ,
                    2 => $this->runStep2( $io , $client , $passed , $errors ) ,
                    3 => $this->runStep3( $io , $client , $passed , $errors ) ,
                    4 => $this->runStep4( $io , $client , $passed , $errors ) ,
                    5 => $this->runStep5( $io , $client , $passed , $errors ) ,
                    default => $this->refuseStepWithoutABranch( $step ) ,
                } ,
                $passed ,
                $errors
            ) ;
        }
        catch( Throwable $exception )
        {
            $io->error( 'Unexpected error: ' . $exception->getMessage() ) ;
            $errors++ ;
        }
        finally
        {
            $errors += $this->cleanup( $io , $client ) ;
        }

        $io->writeln( '' ) ;

        $report = $this->reportStepsRun( $io , count( $steps ) ) ;

        if( $report === null )
        {
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $report .= " — $passed check(s) passed" ;

        if( $errors === 0 )
        {
            $io->success( $report ) ;
        }
        else
        {
            $io->warning( "$report · $errors FAILED" ) ;
        }

        return $this->endCommand( $input , $output , $errors === 0 ? ExitCode::SUCCESS : ExitCode::FAILURE , $timestamp ) ;
    }

    // =========================================================================
    // Steps
    // =========================================================================

    /**
     * Step 1 — a first send runs the action.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws RandomException
     * @throws Throwable
     */
    protected function runStep1( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 1 — a first send runs the action' ) ;

        $before = $this->count( $client ) ;

        [ $status , $replayed , $data ] = $this->send( $io , $client , $this->body( 'first' ) , $this->newKey() ) ;

        [ $passed , $errors ] = $this->check( $io , $this->isSuccess( $status ) , "the creation answers 2xx ($status)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $replayed === '' , 'a first send is not marked as a replay' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $this->keyOf( $data ) !== null , 'the new meeting key is answered' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $before !== null && $this->count( $client ) === $before + 1 , 'one meeting more' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 2 — a replay serves the first answer, and books nothing.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws RandomException
     * @throws Throwable
     */
    protected function runStep2( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 2 — a replay serves the first answer' ) ;

        $before = $this->count( $client ) ;
        $key    = $this->newKey() ;
        $body   = $this->body( 'replayed' ) ;

        [ $firstStatus , , $firstData , $firstRaw ] = $this->send( $io , $client , $body , $key ) ;
        [ $status , $replayed , $data , $raw ]      = $this->send( $io , $client , $body , $key ) ;

        [ $passed , $errors ] = $this->check( $io , $this->isSuccess( $firstStatus ) , "the first send answers 2xx ($firstStatus)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $status === $firstStatus , "the replay answers the same status ($status)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $replayed === Boolean::TRUE , 'the replay is marked `Idempotent-Replayed: true`' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $raw === $firstRaw , 'the replay answers the same body, byte for byte' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $this->keyOf( $data ) !== null && $this->keyOf( $data ) === $this->keyOf( $firstData ) , 'the replay answers the same meeting key' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $before !== null && $this->count( $client ) === $before + 1 , 'ONE meeting more, not two' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 3 — the same key with another body is refused.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws RandomException
     * @throws Throwable
     */
    protected function runStep3( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 3 — another body under the same key is refused' ) ;

        $before = $this->count( $client ) ;
        $key    = $this->newKey() ;

        $this->send( $io , $client , $this->body( 'reused' ) , $key ) ;

        [ $status , , $data ] = $this->send( $io , $client , $this->body( 'reused_other' ) , $key ) ;

        [ $passed , $errors ] = $this->check( $io , $status === 422 , "the second body answers 422 ($status)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , ( $data[ Output::REASON ] ?? null ) === ApiReason::IDEMPOTENCY_KEY_REUSED , 'with the reason `idempotency_key_reused`' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $before !== null && $this->count( $client ) === $before + 1 , 'only the first body booked a meeting' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 4 — a write without key passes as before.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws Throwable
     */
    protected function runStep4( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 4 — a write without key passes as before' ) ;

        $before = $this->count( $client ) ;
        $body   = $this->body( 'unguarded' ) ;

        [ $firstStatus , $firstReplayed , $firstData ] = $this->send( $io , $client , $body , null ) ;
        [ $status , $replayed , $data ]                = $this->send( $io , $client , $body , null ) ;

        [ $passed , $errors ] = $this->check( $io , $this->isSuccess( $firstStatus ) && $this->isSuccess( $status ) , "both sends answer 2xx ($firstStatus, $status)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $firstReplayed === '' && $replayed === '' , 'neither is marked as a replay' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $this->keyOf( $firstData ) !== $this->keyOf( $data ) , 'two different meetings are answered' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $before !== null && $this->count( $client ) === $before + 2 , 'two meetings more' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    /**
     * Step 5 — a key longer than accepted is refused.
     *
     * @return array{0: int, 1: int} `[passed, errors]`.
     *
     * @throws Throwable
     */
    protected function runStep5( SymfonyStyle $io , Client $client , int $passed , int $errors ) :array
    {
        $io->section( 'Step 5 — a key of 300 characters is refused' ) ;

        $before = $this->count( $client ) ;

        [ $status , , $data ] = $this->send( $io , $client , $this->body( 'invalid' ) , str_repeat( 'k' , 300 ) ) ;

        [ $passed , $errors ] = $this->check( $io , $status === 400 , "the write answers 400 ($status)" , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , ( $data[ Output::REASON ] ?? null ) === ApiReason::IDEMPOTENCY_KEY_INVALID , 'with the reason `idempotency_key_invalid`' , $passed , $errors ) ;
        [ $passed , $errors ] = $this->check( $io , $before !== null && $this->count( $client ) === $before , 'no meeting is booked' , $passed , $errors ) ;

        return [ $passed , $errors ] ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * The body of a meeting the test books.
     *
     * @param string $suffix The end of its name.
     *
     * @return array<string, string> The body.
     */
    private function body( string $suffix ) :array
    {
        return
        [
            Schema::ORGANIZER  => $this->organizer ,
            Schema::START_DATE => self::SLOT_START ,
            Schema::NAME       => self::TEST_PREFIX . $suffix ,
        ] ;
    }

    /**
     * Removes every meeting the run created.
     *
     * @return int The number of meetings that could not be removed.
     */
    private function cleanup( SymfonyStyle $io , Client $client ) :int
    {
        // 🚨 A replay answers the key of the meeting it did not book again : the list holds it twice.
        $keys = array_values( array_unique( $this->created ) ) ;

        $io->section( 'Cleanup — ' . count( $keys ) . ' meeting(s) to remove' ) ;

        $failures = 0 ;

        foreach( $keys as $key )
        {
            $status = $this->apiDeleteStatus( $client , "$this->appointmentsPath/$key" ) ;

            if( $this->isSuccess( $status ) )
            {
                $io->writeln( "  <info>✓</info> $key removed" ) ;
            }
            else
            {
                $io->writeln( "  <error>✗</error> $key could not be removed ($status)" ) ;
                $failures++ ;
            }
        }

        return $failures ;
    }

    /**
     * The number of meetings, read off the `total` of the list.
     *
     * @return int|null The number, or `null` when the list did not answer.
     *
     * @throws Throwable
     */
    private function count( Client $client ) :?int
    {
        [ , $status , $raw ] = $this->apiGetVerbose( $client , "$this->appointmentsPath?metaOnly=true" ) ;

        if( $status !== 200 )
        {
            return null ;
        }

        $envelope = json_decode( $raw , true ) ;
        $total    = is_array( $envelope ) ? ( $envelope[ Output::TOTAL ] ?? null ) : null ;

        return is_int( $total ) ? $total : null ;
    }

    /**
     * Indicates whether a status is a success.
     *
     * @param int $status The HTTP status, `0` when the request never reached the server.
     *
     * @return bool `true` for a `2xx`.
     */
    private function isSuccess( int $status ) :bool
    {
        return $status >= 200 && $status < 300 ;
    }

    /**
     * The meeting key an answer carries in its `result`.
     *
     * @param array<array-key, mixed>|null $data The decoded answer.
     *
     * @return string|null The key, or `null`.
     */
    private function keyOf( ?array $data ) :?string
    {
        $result = $data[ Output::RESULT ] ?? null ;
        $key    = is_array( $result ) ? ( $result[ Schema::_KEY ] ?? null ) : null ;

        return is_string( $key ) ? $key : null ;
    }

    /**
     * Draws a fresh idempotency key, shaped as a UUID v4 — what a client queue sends.
     *
     * @return string The key.
     *
     * @throws RandomException
     */
    private function newKey() :string
    {
        $bytes      = random_bytes( 16 ) ;
        $bytes[ 6 ] = chr( ord( $bytes[ 6 ] ) & 0x0f | 0x40 ) ;
        $bytes[ 8 ] = chr( ord( $bytes[ 8 ] ) & 0x3f | 0x80 ) ;

        return vsprintf( '%s%s-%s-%s-%s-%s%s%s' , str_split( bin2hex( $bytes ) , 4 ) ) ;
    }

    /**
     * Sends the creation of a meeting, with or without an `Idempotency-Key`, and remembers the
     * meeting it booked for the cleanup.
     *
     * @param SymfonyStyle         $io     The console style.
     * @param Client               $client The API client.
     * @param array<string,string> $body   The meeting.
     * @param string|null          $key    The idempotency key, or `null` to send none.
     *
     * @return array{0: int, 1: string, 2: array<array-key, mixed>|null, 3: string} `[ status , Idempotent-Replayed , decoded body , raw body ]`.
     */
    private function send( SymfonyStyle $io , Client $client , array $body , ?string $key ) :array
    {
        $options = [ GuzzleOption::JSON => $body , GuzzleOption::HTTP_ERRORS => false ] ;

        if( $key !== null )
        {
            $options[ GuzzleOption::HEADERS ] = [ HttpHeader::IDEMPOTENCY_KEY => $key ] ;
        }

        try
        {
            $response = $client->post( $this->appointmentsPath , $options ) ;
        }
        catch( GuzzleException $exception )
        {
            $io->writeln( '  <error>·</error> POST ' . $this->appointmentsPath . ' failed : ' . $exception->getMessage() ) ;
            return [ 0 , '' , null , '' ] ;
        }

        $status   = $response->getStatusCode() ;
        $replayed = $response->getHeaderLine( HttpHeader::IDEMPOTENT_REPLAYED ) ;
        $raw      = (string) $response->getBody() ;
        $decoded  = json_decode( $raw , true ) ;
        $data     = is_array( $decoded ) ? $decoded : null ;

        $io->writeln( "  · POST $this->appointmentsPath → $status" . ( $replayed === '' ? '' : " (Idempotent-Replayed: $replayed)" ) ) ;
        $io->writeln( '    body : ' . mb_strimwidth( $raw , 0 , 300 , '…' ) ) ;

        $created = $this->keyOf( $data ) ;

        if( $created !== null )
        {
            $this->created[] = $created ;
        }

        return [ $status , $replayed , $data , $raw ] ;
    }
}
