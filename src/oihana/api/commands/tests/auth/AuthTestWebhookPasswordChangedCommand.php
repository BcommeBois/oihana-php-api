<?php

namespace oihana\api\commands\tests\auth ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\commands\tests\auth\traits\ApiAssertionsTrait;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

use oihana\api\webhooks\ZitadelSignatureVerifier;
use oihana\commands\enums\ExitCode;
use oihana\commands\Kernel;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\GuzzleOption;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\files\enums\FileMimeType;

use org\iso\Iso8601Format;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use Throwable;

/**
 * Integration test for the Zitadel `user.human.password.changed` webhook
 * receiver.
 *
 * Performs real HTTP calls against a running API and exercises every
 * branch of {@see \oihana\api\controllers\auth\webhooks\ZitadelPasswordChangedWebhookController}:
 *
 *  Step 1  — Valid signature + unknown user           → 200 (acknowledge)
 *  Step 2  — Missing signature header                 → 401
 *  Step 3  — Bad signature (random hex)               → 401
 *  Step 4  — Stale timestamp (10 min in the past)     → 401
 *  Step 5  — Malformed JSON body                      → 400
 *  Step 6  — Missing aggregate_id in payload          → 400
 *  Step 7  — Idempotency replay (same event twice)     → 200, 200
 *  Step 8  — (optional, --user-identifier) real user  → 200 + sessions
 *           revoked side effect AND the in-house "password changed"
 *           notification mail is dispatched to that user (verify with a
 *           follow-up `bun auth:test:users:status`, by inspecting the
 *           audit collection — look for `mailSent` — or by checking the
 *           recipient's inbox)
 *
 * The HMAC secret and the API base URL are both injected via the DI
 * container (`WEBHOOK_SECRET` + `BASE_URL` init keys). The DI definition
 * resolves them from `[zitadel.webhooks].password_changed` and
 * `[app] baseUrl` respectively. If the secret is empty the command
 * refuses to run — without a configured secret the API would reject
 * every signed request with `bad_signature` and the test would be
 * meaningless.
 *
 * Side effects: when `--user-identifier` is passed, every active session
 * of that user is soft-cancelled. Use a disposable test account.
 *
 * Usage:
 * ```shell
 * bun auth:test:webhook:password-changed
 * bun auth:test:webhook:password-changed --user-identifier 12345678901234567
 * bun auth:test:webhook:password-changed --url https://api.example.com
 * ```
 *
 * @package oihana\api\commands\tests\auth
 * @author  Marc Alcaraz
 */
class AuthTestWebhookPasswordChangedCommand extends Kernel
{
    use ApiAssertionsTrait ;

    /**
     * Creates a new AuthTestWebhookPasswordChangedCommand instance.
     *
     * @param string|null          $name      The name of the command.
     * @param Container|null       $container The container.
     * @param array<string, mixed> $init      The options : {@see self::BASE_URL} and {@see self::WEBHOOK_SECRET}.
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ?string $name , ?Container $container = null , array $init = [] )
    {
        parent::__construct( $name , $container , $init ) ;

        $this->baseUrl       = is_string( $init[ self::BASE_URL        ] ?? null ) ? rtrim( $init[ self::BASE_URL ] , '/' ) : null ;
        $this->webhookSecret = is_string( $init[ self::WEBHOOK_SECRET  ] ?? null ) ? $init[ self::WEBHOOK_SECRET ] : '' ;
    }

    /**
     * Init key for the API base URL injected by the DI container.
     */
    public const string BASE_URL = 'baseUrl' ;

    /**
     * Webhook endpoint path served by the API.
     */
    public const string ENDPOINT = '/webhooks/zitadel/password-changed' ;

    /**
     * Zitadel event type carried by every payload of this test.
     */
    public const string EVENT_TYPE = 'user.human.password.changed' ;

    /**
     * Name of the `--url` option overriding the DI-injected base URL on the fly.
     */
    public const string OPTION_URL = 'url' ;

    /**
     * Name of the `--user-identifier` option enabling Step 8 (real-user
     * revocation). Sessions of that user WILL be revoked — use a
     * disposable account.
     */
    public const string OPTION_USER_IDENTIFIER = 'user-identifier' ;

    /**
     * Init key for the HMAC secret of the password-changed webhook,
     * resolved from `[zitadel.webhooks].password_changed` on the
     * DI side.
     */
    public const string WEBHOOK_SECRET = 'webhookSecret' ;

    /**
     * The account the event is about.
     */
    private const string EVENT_AGGREGATE_ID = 'aggregateID' ;

    /**
     * The type of what the event is about.
     */
    private const string EVENT_AGGREGATE_TYPE = 'aggregateType' ;

    /**
     * When the event happened.
     */
    private const string EVENT_CREATED_AT = 'created_at' ;

    /**
     * The instance of Zitadel that sends the event.
     */
    private const string EVENT_INSTANCE_ID = 'instanceID' ;

    /**
     * The rank of the event in the history of the account.
     */
    private const string EVENT_SEQUENCE = 'sequence' ;

    /**
     * The type of the event.
     */
    private const string EVENT_TYPE_FIELD = 'event_type' ;

    /**
     * The instance the forged events come from : none of Zitadel has this name.
     */
    private const string INSTANCE_ID = 'auth-test' ;

    /**
     * The API base URL injected from the DI container.
     */
    protected ?string $baseUrl = null ;

    /**
     * The HMAC secret used to sign every payload of this test.
     */
    protected string $webhookSecret = '' ;

    /**
     * Declares the options of the command.
     *
     * @return void
     */
    protected function configure() :void
    {
        $this->addOption( self::OPTION_URL             , 'u' , InputOption::VALUE_OPTIONAL , 'API base URL (overrides the configured baseUrl)' ) ;
        $this->addOption( self::OPTION_USER_IDENTIFIER , 'i' , InputOption::VALUE_OPTIONAL , 'Zitadel user identifier (sub) for the happy-path step. Sessions of that user WILL be revoked.' ) ;
    }

    /**
     * Sends the requests, and checks each answer.
     *
     * @param InputInterface  $input  The options of the run.
     * @param OutputInterface $output Where the report is written.
     *
     * @return int {@see ExitCode::SUCCESS}, or {@see ExitCode::FAILURE} when a check failed.
     */
    protected function execute( InputInterface $input , OutputInterface $output ) :int
    {
        [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;

        $io->title( 'Zitadel password-changed webhook integration test' ) ;

        $url     = $input->getOption( self::OPTION_URL ) ;
        $baseUrl = is_string( $url ) && $url !== '' ? rtrim( $url , '/' ) : $this->baseUrl ;

        if( !is_string( $baseUrl ) || $baseUrl === '' )
        {
            $io->error( 'No API base URL resolved — pass --url, or wire AuthTestWebhookPasswordChangedCommand::BASE_URL via the DI container.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $userIdentifier = $input->getOption( self::OPTION_USER_IDENTIFIER ) ;
        $secret         = $this->webhookSecret ;

        if( $secret === '' )
        {
            $io->error( 'No webhook secret configured. Set `[zitadel.webhooks].password_changed` in config.toml before running this command.' ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }

        $io->writeln( "  API:    <comment>$baseUrl" . self::ENDPOINT . '</comment>' ) ;
        $io->writeln( "  Secret: <comment>" . substr( $secret , 0 , 4 ) . '…' . substr( $secret , -4 ) . ' (' . strlen( $secret ) . ' chars)</comment>' ) ;

        if( $userIdentifier )
        {
            $io->warning( "Step 8 will REVOKE every active session of user identifier '$userIdentifier'. Use a disposable account." ) ;
        }
        else
        {
            $io->note( 'No --user-identifier provided — Step 8 will be skipped (rejection-only mode).' ) ;
        }

        $client = new Client
        ([
            GuzzleOption::BASE_URI    => $baseUrl ,
            GuzzleOption::TIMEOUT     => 15 ,
            GuzzleOption::VERIFY      => false ,
            GuzzleOption::HTTP_ERRORS => false ,
        ]) ;

        $errors = 0 ;
        $passed = 0 ;

        try
        {
            // -----------------------------------------------------------------
            // Step 1 — Valid signature + unknown user → 200 (acknowledge).
            // -----------------------------------------------------------------

            $io->section( 'Step 1 — Valid signature + unknown user' ) ;

            $body   = $this->payload( 'unknown-zitadel-sub-' . bin2hex( random_bytes( 4 ) ) ) ;
            $status = $this->postSigned( $client , $body , $secret ) ;

            [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::OK , "Unknown user → expected 200, got $status" , $passed , $errors ) ;

            // -----------------------------------------------------------------
            // Step 2 — Missing signature header → 401.
            // -----------------------------------------------------------------

            $io->section( 'Step 2 — Missing signature header' ) ;

            $body   = $this->payload() ;
            $status = $this->postRaw( $client , $body , [] ) ;

            [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::UNAUTHORIZED , "No signature → expected 401, got $status" , $passed , $errors ) ;

            // -----------------------------------------------------------------
            // Step 3 — Bad signature (random hex) → 401.
            // -----------------------------------------------------------------

            $io->section( 'Step 3 — Bad signature' ) ;

            $body      = $this->payload() ;
            $badHeader = 't=' . time() . ',v1=' . bin2hex( random_bytes( 32 ) ) ;
            $status    = $this->postRaw( $client , $body , [ ZitadelSignatureVerifier::DEFAULT_HEADER_NAME => $badHeader ] ) ;

            [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::UNAUTHORIZED , "Bad signature → expected 401, got $status" , $passed , $errors ) ;

            // -----------------------------------------------------------------
            // Step 4 — Stale timestamp → 401.
            // -----------------------------------------------------------------

            $io->section( 'Step 4 — Stale timestamp (10 min ago)' ) ;

            $body   = $this->payload() ;
            $status = $this->postSigned( $client , $body , $secret , timestamp: time() - 600 ) ;

            [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::UNAUTHORIZED , "Stale timestamp → expected 401, got $status" , $passed , $errors ) ;

            // -----------------------------------------------------------------
            // Step 5 — Malformed JSON → 400.
            // -----------------------------------------------------------------

            $io->section( 'Step 5 — Malformed JSON' ) ;

            $body   = '{ this is not json' ;
            $status = $this->postSigned( $client , $body , $secret ) ;

            [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::BAD_REQUEST , "Malformed JSON → expected 400, got $status" , $passed , $errors ) ;

            // -----------------------------------------------------------------
            // Step 6 — Missing aggregate_id → 400.
            // -----------------------------------------------------------------

            $io->section( 'Step 6 — Missing aggregate_id' ) ;

            $body   = json_encode([ self::EVENT_SEQUENCE => 6 , self::EVENT_TYPE_FIELD => self::EVENT_TYPE ]) ;
            $status = $this->postSigned( $client , $body , $secret ) ;

            [ $passed , $errors ] = $this->check( $io , $status === HttpStatusCode::BAD_REQUEST , "Missing aggregate_id → expected 400, got $status" , $passed , $errors ) ;

            // -----------------------------------------------------------------
            // Step 7 — Idempotency replay → 200 / 200 (second is no-op).
            // -----------------------------------------------------------------

            $io->section( 'Step 7 — Idempotency replay' ) ;

            $body = $this->payload( 'unknown-replay-' . bin2hex( random_bytes( 4 ) ) ) ;

            $first  = $this->postSigned( $client , $body , $secret ) ;
            $second = $this->postSigned( $client , $body , $secret ) ;

            [ $passed , $errors ] = $this->check( $io , $first === HttpStatusCode::OK  , "Replay first call → expected 200, got $first" , $passed , $errors ) ;
            [ $passed , $errors ] = $this->check( $io , $second === HttpStatusCode::OK , "Replay second call → expected 200 (dedup), got $second" , $passed , $errors ) ;

            // -----------------------------------------------------------------
            // Step 8 — Real user happy path (optional, side effect).
            // -----------------------------------------------------------------

            if( $userIdentifier )
            {
                $io->section( "Step 8 — Real user revocation ($userIdentifier)" ) ;

                $body   = $this->payload( (string) $userIdentifier ) ;
                $status = $this->postSigned( $client , $body , $secret ) ;

                [ $passed , $errors ] = $this->check
                (
                    $io ,
                    $status === HttpStatusCode::OK ,
                    "Real user → expected 200, got $status (sessions of $userIdentifier should now all be active=false)" ,
                    $passed , $errors
                ) ;

                $io->note( 'The in-house "password changed" mail was dispatched (best-effort). Check the recipient inbox or the audit log `mailSent` flag.' ) ;
            }

            $this->printSummary( $io , $passed , $errors ) ;

            return $this->endCommand( $input , $output , $errors === 0 ? ExitCode::SUCCESS : ExitCode::FAILURE , $timestamp ) ;
        }
        catch( Throwable $e )
        {
            $io->error( 'Unexpected exception: ' . $e->getMessage() ) ;
            return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
        }
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Builds the body Zitadel sends. It gives no number to an event : the account and the rank tell it from any other.
     *
     * @param string $aggregateId The account the event is about.
     *
     * @return string The body, in JSON.
     */
    private function payload( string $aggregateId = '12345' ) :string
    {
        return (string) json_encode
        ([
            self::EVENT_AGGREGATE_ID   => $aggregateId ,
            self::EVENT_AGGREGATE_TYPE => 'user' ,
            self::EVENT_INSTANCE_ID    => self::INSTANCE_ID ,
            self::EVENT_SEQUENCE       => random_int( 1 , PHP_INT_MAX ) ,
            self::EVENT_TYPE_FIELD     => self::EVENT_TYPE ,
            self::EVENT_CREATED_AT     => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
        ]) ;
    }

    /**
     * POSTs the raw body with the given headers and returns the status code.
     *
     * @param Client               $client  The HTTP client.
     * @param string               $body    The raw body.
     * @param array<string,string> $headers The headers.
     *
     * @return int The status of the answer.
     *
     * @throws GuzzleException
     */
    private function postRaw( Client $client , string $body , array $headers ) :int
    {
        $headers[ HttpHeader::CONTENT_TYPE ] = FileMimeType::JSON ;

        $response = $client->post
        (
            self::ENDPOINT ,
            [
                GuzzleOption::HEADERS => $headers ,
                GuzzleOption::BODY    => $body ,
            ]
        ) ;

        return $response->getStatusCode() ;
    }

    /**
     * POSTs the raw body with a freshly-built signature header.
     *
     * @param Client   $client    The HTTP client.
     * @param string   $body      The raw body.
     * @param string   $secret    The secret of the webhook.
     * @param int|null $timestamp When it is signed ; now by default.
     *
     * @return int The status of the answer.
     *
     * @throws GuzzleException
     */
    private function postSigned( Client $client , string $body , string $secret , ?int $timestamp = null ) :int
    {
        $header = $this->signedHeader( $body , $secret , $timestamp ) ;

        return $this->postRaw( $client , $body , [ ZitadelSignatureVerifier::DEFAULT_HEADER_NAME => $header ] ) ;
    }

    /**
     * Writes how many checks passed.
     *
     * @param SymfonyStyle $io     Where it is written.
     * @param int          $passed The checks that passed.
     * @param int          $errors The checks that failed.
     *
     * @return void
     */
    private function printSummary( SymfonyStyle $io , int $passed , int $errors ) :void
    {
        $io->newLine() ;

        if( $errors === 0 )
        {
            $io->success( "All $passed webhook checks passed." ) ;
        }
        else
        {
            $io->error( "$errors check(s) failed, $passed passed." ) ;
        }
    }

    /**
     * Computes the Zitadel-style signature header for the given body and secret.
     *
     * @param string   $body      The raw body.
     * @param string   $secret    The secret of the webhook.
     * @param int|null $timestamp When it is signed ; now by default.
     *
     * @return string The header.
     */
    private function signedHeader( string $body , string $secret , ?int $timestamp = null ) :string
    {
        $timestamp = $timestamp ?? time() ;
        $signature = hash_hmac( HashAlgorithm::SHA256 , $timestamp . '.' . $body , $secret ) ;

        return 't=' . $timestamp . ',v1=' . $signature ;
    }
}
