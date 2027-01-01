<?php

namespace oihana\api\commands\tests\auth\traits ;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Handler\StreamHandler;
use GuzzleHttp\HandlerStack;

use oihana\enums\http\AuthScheme;
use oihana\enums\http\GuzzleOption;
use oihana\enums\http\HttpHeader;
use oihana\enums\Output;
use oihana\files\enums\FileMimeType;

use Psr\Http\Message\ResponseInterface;

use RuntimeException;
use SensitiveParameter;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Style\SymfonyStyle;

use function oihana\commands\helpers\askSecret;

/**
 * Shared HTTP wiring for integration test commands.
 *
 * Every `auth:test:*` command exposes the same two options (`--token`,
 * `--url`), builds the same Guzzle client (Bearer auth, JSON content type,
 * SSL verify off, errors swallowed), and uses the same helpers to issue
 * requests against the API and parse the JSON envelope (`{ result: ... }`).
 * This trait extracts that boilerplate so each new test command stays
 * focused on its own scenario.
 *
 * Usage in a consumer command :
 *
 * ```php
 * class AuthTestApplicationsCommand extends Kernel
 * {
 *     use ApiClientTrait ;
 *
 *     protected function configure() :void
 *     {
 *         $this->configureApiClientOptions() ;
 *     }
 *
 *     protected function execute( InputInterface $input , OutputInterface $output ) :int
 *     {
 *         [ $io , $timestamp ] = $this->startCommand( $input , $output ) ;
 *
 *         $client = $this->buildApiClient( $input , $io ) ;
 *
 *         if( !$client )
 *         {
 *             return $this->endCommand( $input , $output , ExitCode::FAILURE , $timestamp ) ;
 *         }
 *
 *         // ... use $this->apiGet, $this->apiPost, etc.
 *     }
 * }
 * ```
 *
 * The HTTP helpers all follow the same conventions :
 *
 * - return a "compact" form (`apiGet`, `apiPost`, `apiDelete`) that yields
 *   the unwrapped `result` payload (or `null` / `false` on non-2xx) ;
 * - or a "verbose" form (`apiXxxVerbose`) that yields a tuple
 *   `[ result, status, raw ]` so the caller can assert on the HTTP code
 *   and inspect the raw body envelope (`status`, `code`, `details`,
 *   `reason`, ...) when something goes wrong ;
 * - or a "status" form (`apiXxxStatus`) that yields just the HTTP code
 *   for the cases where the body is not interesting (typically asserting
 *   a 403 / 404 / 409).
 *
 * Network failures (`GuzzleException`) are silently mapped to a default
 * value (`null` / `false` / `0`) on the compact + status forms ; the
 * verbose form returns `[ null, 0, exceptionMessage ]` so the caller
 * still gets a hint.
 *
 * @package oihana\api\commands\tests\auth\traits
 * @author  Marc Alcaraz
 *
 * @see Command::addOption() Used by `configureApiClientOptions()`.
 *
 * @phpstan-require-extends Command
 */
trait ApiClientTrait
{
    /**
     * Initialization key for the API base URL. Consumers must pass the
     * string resolved from the DI container under this key in the `$init`
     * array of their constructor — typically
     * `$container->get( Definition::BASE_URL )` which itself reads
     * `[app] baseUrl` from `config.toml`.
     */
    public const string BASE_URL = 'baseUrl' ;

    /**
     * Name of the `--target-token` option carrying a secondary PKCE access
     * token. Used by commands that need to issue HTTP calls under TWO
     * distinct identities (typically an admin token for positive assertions
     * and a limited-permission token for negative assertions on the same
     * resource — `auth:test:field-gating` is the canonical consumer).
     *
     * The option is opt-in : commands that do not need it should call
     * {@see configureApiClientOptions()} only ; commands that do need it
     * should additionally call {@see configureTargetTokenOption()}.
     */
    public const string OPTION_TARGET_TOKEN = 'target-token' ;

    /**
     * Name of the `--token` option carrying the PKCE access token.
     */
    public const string OPTION_TOKEN = 'token' ;

    /**
     * Name of the `--url` option used to override the API base URL on the
     * fly (typically when running the test suite against a staging or CI
     * deployment instead of the configured local instance).
     */
    public const string OPTION_URL = 'url' ;

    /**
     * The special `.localhost` TLD suffix. Targets whose host ends with it
     * are reached through the pure-PHP {@see StreamHandler} instead of the
     * default cURL handler : libcurl hard-codes RFC 6761 and forces any
     * `*.localhost` name to the loopback address, bypassing DNS entirely —
     * which breaks in-container test runs where the canonical host must
     * resolve to the nginx service. See {@see resolveHandler()}.
     */
    private const string LOCALHOST_TLD = '.localhost' ;

    /**
     * The API base URL injected from the DI container at construction time
     * via {@see initializeApiClient()}. Stays `null` when no consumer wired
     * the {@see self::BASE_URL} init key — in that case the user MUST pass
     * `--url` on every invocation.
     */
    protected ?string $baseUrl = null ;

    /**
     * The API base URL effectively used by the most recent
     * {@see buildApiClient()} call. Set as a side-effect so consumers that
     * need to build a SECOND client (e.g. a target-token client or an
     * anonymous client) can reuse the exact same base URL without
     * re-resolving the `--url` / `BASE_URL` priority chain.
     *
     * Stays `null` until {@see buildApiClient()} runs successfully.
     */
    protected ?string $resolvedBaseUrl = null ;

    /**
     * The PKCE access token used by the most recent {@see buildApiClient()}
     * call. Set as a side-effect so consumers can reuse the token to build
     * a derived client (typically with a different timeout) without having
     * to re-read `--token` from `$input` or pull it out of the Guzzle
     * client config (which is deprecated in Guzzle 8.0).
     *
     * Stays `null` until {@see buildApiClient()} runs successfully.
     */
    protected ?string $resolvedToken = null ;

    /**
     * The PKCE access token used by the most recent
     * {@see buildTargetApiClient()} call. Same usage as
     * {@see self::$resolvedToken} but for the secondary identity exposed
     * via `--target-token`.
     *
     * Stays `null` until {@see buildTargetApiClient()} runs successfully
     * with a non-empty `--target-token` option.
     */
    protected ?string $resolvedTargetToken = null ;

    /**
     * Default Guzzle timeout in seconds applied by {@see buildBearerClient()}
     * and {@see buildAnonClient()} when no override is passed.
     *
     * Consumers that need a longer window (typically because the endpoint
     * triggers a slow side effect — e.g. POST /users sending a Zitadel
     * invitation email through a remote SMTP) can pass an explicit
     * `$timeout` argument.
     */
    public const int DEFAULT_TIMEOUT = 15 ;

    /**
     * Builds an anonymous Guzzle client (no `Authorization` header).
     *
     * Used by commands that exercise public endpoints alongside the
     * authenticated ones (typically `POST /password-reset` for the
     * « forgot my password » flow).
     *
     * The client carries the same JSON content-type / accept headers
     * and the same self-signed-certificate-friendly settings as
     * {@see buildBearerClient()}.
     *
     * @param string $baseUrl The API base URL (already trimmed). Pass the
     *                        value returned by {@see resolveBaseUrl()} to
     *                        keep both clients aligned.
     * @param int    $timeout Override for the Guzzle `timeout` option,
     *                        in seconds. Defaults to
     *                        {@see self::DEFAULT_TIMEOUT}.
     *
     * @return Client The anonymous Guzzle client.
     */
    public function buildAnonClient( string $baseUrl , int $timeout = self::DEFAULT_TIMEOUT ) :Client
    {
        return new Client
        ([
            GuzzleOption::BASE_URI    => rtrim( $baseUrl , '/' ) ,
            GuzzleOption::HANDLER     => $this->resolveHandler( $baseUrl ) ,
            GuzzleOption::TIMEOUT     => $timeout ,
            GuzzleOption::VERIFY      => false ,
            GuzzleOption::HTTP_ERRORS => false ,
            GuzzleOption::HEADERS     =>
            [
                HttpHeader::CONTENT_TYPE => FileMimeType::JSON ,
                HttpHeader::ACCEPT       => FileMimeType::JSON ,
            ]
        ]) ;
    }

    /**
     * Builds the Guzzle client used by every HTTP helper of this trait.
     *
     * A token that is not given is asked for, without showing it
     * ({@see askTokens()}) : `--token`, then `--target-token` on a command
     * that has it. The base URL is resolved and written first, so that the
     * question tells which server the token is for.
     *
     * Resolves the base URL with the following priority via
     * {@see resolveBaseUrl()} :
     *
     *   1. `--url` CLI option (override for staging / CI runs),
     *   2. `$this->baseUrl` injected from the DI container at construction,
     *   3. otherwise the consumer is told to pass `--url` and `null` is
     *      returned — no silent hardcoded fallback.
     *
     * Returns `null` when no token is given OR when no base URL could
     * be resolved. The caller checks the return value and exits cleanly
     * (the trait writes an explanatory error on `$io` in both cases).
     *
     * Side-effect : the resolved base URL is stored on
     * {@see self::$resolvedBaseUrl} so that subsequent calls to
     * {@see buildTargetApiClient()} / {@see buildAnonClient()} can reuse it
     * without re-resolving the priority chain.
     *
     * @param InputInterface $input The command input carrying `--token` / `--url`.
     * @param SymfonyStyle   $io    The IO style used to report missing inputs.
     *
     * @return Client|null The configured client, or `null` when the token or
     *                     the base URL cannot be resolved.
     */
    public function buildApiClient( InputInterface $input , SymfonyStyle $io ) :?Client
    {
        $baseUrl = $this->resolveBaseUrl( $input , $io ) ;

        if( $baseUrl === null )
        {
            return null ;
        }

        $io->writeln( "  API: <comment>$baseUrl</comment>" ) ;
        $io->writeln( '' ) ;

        $token = $this->askTokens( $input , $io ) ;

        if( $token === null )
        {
            return null ;
        }

        $this->resolvedToken = $token ;

        return $this->buildBearerClient( $baseUrl , $token ) ;
    }

    /**
     * Builds a Guzzle client carrying the given Bearer token.
     *
     * Pure primitive — does not touch `$input` / `$io` and performs no
     * resolution of any kind. Intended to be called either by
     * {@see buildApiClient()} after the priority chain has run, or
     * directly by consumers that need to issue calls under multiple
     * identities sharing the same base URL.
     *
     * The Guzzle client is configured with :
     *
     * - Bearer authorisation header carrying the token,
     * - JSON content type + accept,
     * - SSL verification disabled (the local mkcert / Valet certificate is self-signed),
     * - a stream-based transport for `.localhost` targets, the default cURL
     *   handler otherwise (see {@see resolveHandler()}),
     * - HTTP errors swallowed (`http_errors => false`) so the helpers can
     *   inspect non-2xx responses instead of catching exceptions everywhere,
     * - `$timeout` second timeout (default {@see self::DEFAULT_TIMEOUT}).
     *
     * @param string $baseUrl The API base URL (will be trimmed of any trailing slash).
     * @param string $token   The PKCE access token to carry as `Authorization: Bearer ...`.
     * @param int    $timeout Override for the Guzzle `timeout` option,
     *                        in seconds. Defaults to
     *                        {@see self::DEFAULT_TIMEOUT}.
     *
     * @return Client The configured Guzzle client.
     */
    public function buildBearerClient( string $baseUrl , #[SensitiveParameter] string $token , int $timeout = self::DEFAULT_TIMEOUT ) :Client
    {
        return new Client
        ([
            GuzzleOption::BASE_URI    => rtrim( $baseUrl , '/' ) ,
            GuzzleOption::HANDLER     => $this->resolveHandler( $baseUrl ) ,
            GuzzleOption::TIMEOUT     => $timeout ,
            GuzzleOption::VERIFY      => false ,
            GuzzleOption::HTTP_ERRORS => false ,
            GuzzleOption::HEADERS     =>
            [
                HttpHeader::AUTHORIZATION => AuthScheme::prefix( AuthScheme::BEARER ) . $token ,
                HttpHeader::CONTENT_TYPE  => FileMimeType::JSON ,
                HttpHeader::ACCEPT        => FileMimeType::JSON ,
            ]
        ]) ;
    }

    /**
     * Builds a secondary Guzzle client for the `--target-token` option, or
     * `null` when the option was not provided.
     *
     * Intended to be called AFTER {@see buildApiClient()} so that the
     * resolved base URL is already cached on {@see self::$resolvedBaseUrl}.
     * The target client reuses that base URL — both clients always hit the
     * same API, only the identity differs.
     *
     * Unlike {@see buildApiClient()}, the absence of `--target-token` is
     * NOT an error — it just means the consumer falls back on its
     * single-identity behaviour. Only the missing-base-URL case writes
     * an error on `$io` (which would only happen if the consumer forgot
     * to call {@see buildApiClient()} first).
     *
     * @param InputInterface $input The command input carrying `--target-token`.
     * @param SymfonyStyle   $io    The IO style used to report missing inputs.
     *
     * @return Client|null The target client, or `null` when `--target-token`
     *                     is absent / empty.
     */
    public function buildTargetApiClient( InputInterface $input , SymfonyStyle $io ) :?Client
    {
        $token = $input->getOption( self::OPTION_TARGET_TOKEN ) ;

        if( !is_string( $token ) || $token === '' )
        {
            return null ;
        }

        $baseUrl = $this->resolvedBaseUrl ?? $this->resolveBaseUrl( $input , $io ) ;

        if( $baseUrl === null )
        {
            return null ;
        }

        $this->resolvedTargetToken = $token ;

        return $this->buildBearerClient( $baseUrl , $token ) ;
    }

    /**
     * Registers the `--token` and `--url` options on the consumer command.
     *
     * Call this from the consumer's `configure()` method, before any
     * command-specific option declaration. The options are deliberately
     * standardised across every `auth:test:*` command so a CI runner can
     * call any of them with the same env-driven flags.
     *
     * Neither option carries a default value — the base URL falls back on
     * `$this->baseUrl` resolved at construction time (see
     * {@see initializeApiClient()}), and {@see buildApiClient()} asks for a
     * token that is not given.
     *
     * Consumers that also need a secondary identity should additionally
     * call {@see configureTargetTokenOption()}.
     *
     * @return void
     */
    public function configureApiClientOptions() :void
    {
        $this->addOption( self::OPTION_TOKEN , 't' , InputOption::VALUE_REQUIRED , 'PKCE access token for API authentication. Leave it out to be asked for it, without showing it.' ) ;
        $this->addOption( self::OPTION_URL   , 'u' , InputOption::VALUE_OPTIONAL , 'API base URL (overrides the configured baseUrl)' ) ;
    }

    /**
     * Registers the `--target-token` option on the consumer command.
     *
     * Call this in addition to {@see configureApiClientOptions()} from
     * commands that need a SECONDARY identity. The flag is opt-in so the
     * `--help` of mono-identity commands stays uncluttered.
     *
     * @return void
     */
    public function configureTargetTokenOption() :void
    {
        $this->addOption
        (
            self::OPTION_TARGET_TOKEN ,
            'g' ,
            InputOption::VALUE_OPTIONAL ,
            'Secondary PKCE access token used for negative-assertion HTTP calls. Leave it out to be asked for it, Enter to go without.'
        ) ;
    }

    // =========================================================================
    // Protected — HTTP helpers (DELETE / GET / PATCH / POST) + init
    // =========================================================================

    /**
     * Issues a `DELETE` request against `$path` and returns whether it succeeded.
     *
     * @param Client $client The Guzzle client built by {@see buildApiClient()}.
     * @param string $path   The request path (relative to the client's base URI).
     *
     * @return bool `true` if the response was 2xx, `false` otherwise (including
     *              network failures).
     */
    protected function apiDelete( Client $client , string $path ) :bool
    {
        $status = $this->apiDeleteStatus( $client , $path ) ;
        return $status >= 200 && $status < 300 ;
    }

    /**
     * Issues a `DELETE` request against `$path` and returns just the HTTP status code.
     *
     * @param Client $client The Guzzle client built by {@see buildApiClient()}.
     * @param string $path   The request path.
     *
     * @return int The HTTP status code, or `0` if the request failed at the
     *             network level.
     */
    protected function apiDeleteStatus( Client $client , string $path ) :int
    {
        return $this->executeSafeStatus( fn() => $client->delete( $path ) ) ;
    }

    /**
     * Issues a `DELETE` request against `$path` and returns the result tuple.
     *
     * @param Client $client The Guzzle client built by {@see buildApiClient()}.
     * @param string $path   The request path.
     *
     * @return array{0: mixed, 1: int, 2: string} A tuple `[ result, status, raw ]`
     *         where `result` is the unwrapped JSON `result` payload (or `null`
     *         on non-2xx), `status` is the HTTP code (or `0` on network error),
     *         and `raw` is the raw response body (or the exception message).
     */
    protected function apiDeleteVerbose( Client $client , string $path ) :array
    {
        return $this->executeSafeVerbose( fn() => $client->delete( $path ) ) ;
    }

    /**
     * Issues a `GET` request against `$path` and returns the unwrapped `result`
     * payload of the JSON envelope, or `null` on any non-2xx / failure.
     *
     * @param Client $client The Guzzle client built by {@see buildApiClient()}.
     * @param string $path   The request path.
     *
     * @return mixed The unwrapped `result` payload, or `null`.
     */
    protected function apiGet( Client $client , string $path ) :mixed
    {
        [ $result ] = $this->apiGetVerbose( $client , $path ) ;
        return $result ;
    }

    /**
     * Issues a `GET` request against `$path` and returns just the HTTP status code.
     *
     * Symmetric with {@see apiDeleteStatus()} / {@see apiPatchStatus()} /
     * {@see apiPostStatus()}. Used by smoke tests that only care about the
     * HTTP code (200 vs 401 / 403 / 404), typically when the body is empty
     * or irrelevant for the assertion.
     *
     * @param Client $client The Guzzle client built by {@see buildApiClient()}.
     * @param string $path   The request path.
     *
     * @return int The HTTP status code, or `0` if the request failed at the
     *             network level.
     */
    protected function apiGetStatus( Client $client , string $path ) :int
    {
        return $this->executeSafeStatus( fn() => $client->get( $path ) ) ;
    }

    /**
     * Issues a `GET` request against `$path` and returns the result tuple.
     *
     * @param Client $client The Guzzle client built by {@see buildApiClient()}.
     * @param string $path   The request path.
     *
     * @return array{0: mixed, 1: int, 2: string} A tuple `[ result, status, raw ]`.
     *         See {@see apiDeleteVerbose()} for the conventions.
     */
    protected function apiGetVerbose( Client $client , string $path ) :array
    {
        return $this->executeSafeVerbose( fn() => $client->get( $path ) ) ;
    }

    /**
     * Issues a `PATCH` request against `$path` and returns the unwrapped `result`
     * payload of the JSON envelope, or `null` on any non-2xx / failure.
     *
     * @param Client              $client The Guzzle client built by {@see buildApiClient()}.
     * @param string              $path   The request path.
     * @param array<string,mixed> $body   The JSON body of the PATCH request.
     *
     * @return array<array-key,mixed>|null The unwrapped `result` payload as an
     *                                     associative array, or `null` on
     *                                     non-2xx / network failure.
     */
    protected function apiPatch( Client $client , string $path , array $body ) :?array
    {
        [ $result ] = $this->apiPatchVerbose( $client , $path , $body ) ;

        return is_array( $result ) ? $result : null ;
    }

    /**
     * Issues a `PATCH` request against `$path` and returns just the HTTP status code.
     *
     * @param Client       $client The Guzzle client built by {@see buildApiClient()}.
     * @param string       $path   The request path.
     * @param array<mixed> $body   The JSON body of the PATCH request.
     *
     * @return int The HTTP status code, or `0` if the request failed at the
     *             network level.
     */
    protected function apiPatchStatus( Client $client , string $path , array $body ) :int
    {
        return $this->executeSafeStatus( fn() => $client->patch( $path , [ GuzzleOption::JSON => $body ] ) ) ;
    }

    /**
     * Issues a `PATCH` request against `$path` and returns the result tuple.
     *
     * @param Client       $client The Guzzle client built by {@see buildApiClient()}.
     * @param string       $path   The request path.
     * @param array<mixed> $body   The JSON body of the PATCH request.
     *
     * @return array{0: mixed, 1: int, 2: string} A tuple `[ result, status, raw ]`.
     *         See {@see apiDeleteVerbose()} for the conventions.
     */
    protected function apiPatchVerbose( Client $client , string $path , array $body ) :array
    {
        return $this->executeSafeVerbose( fn() => $client->patch( $path , [ GuzzleOption::JSON => $body ] ) ) ;
    }

    /**
     * Issues a `POST` request against `$path` and returns the unwrapped `result`
     * payload of the JSON envelope, or `null` on any non-2xx / failure.
     *
     * @param Client       $client The Guzzle client built by {@see buildApiClient()}.
     * @param string       $path   The request path.
     * @param array<mixed> $body   The JSON body of the POST request.
     *
     * @return mixed The unwrapped `result` payload, or `null` on non-2xx / network failure.
     */
    protected function apiPost( Client $client , string $path , array $body ) :mixed
    {
        [ $result ] = $this->apiPostVerbose( $client , $path , $body ) ;
        return $result ;
    }

    /**
     * Issues a `POST` request against `$path` and returns just the HTTP status code.
     *
     * @param Client       $client The Guzzle client built by {@see buildApiClient()}.
     * @param string       $path   The request path.
     * @param array<mixed> $body   The JSON body of the POST request.
     *
     * @return int The HTTP status code, or `0` if the request failed at the
     *             network level.
     */
    protected function apiPostStatus( Client $client , string $path , array $body ) :int
    {
        return $this->executeSafeStatus( fn() => $client->post( $path , [ GuzzleOption::JSON => $body ] ) ) ;
    }

    /**
     * Issues a `POST` request against `$path` and returns the result tuple.
     *
     * @param Client       $client The Guzzle client built by {@see buildApiClient()}.
     * @param string       $path   The request path.
     * @param array<mixed> $body   The JSON body of the POST request.
     *
     * @return array{0: mixed, 1: int, 2: string} A tuple `[ result, status, raw ]`.
     *         See {@see apiDeleteVerbose()} for the conventions.
     */
    protected function apiPostVerbose( Client $client , string $path , array $body ) :array
    {
        return $this->executeSafeVerbose( fn() => $client->post( $path , [ GuzzleOption::JSON => $body ] ) ) ;
    }

    /**
     * Issues a `PUT` request against `$path` and returns the unwrapped `result`
     * payload of the JSON envelope, or `null` on any non-2xx / failure.
     *
     * `PUT` and `PATCH` may share a path without sharing an intent — on an array
     * sub-resource, `PATCH` moves an element where `PUT` edits it, and on the
     * property path `PUT` replaces the whole order. The verb is the whole
     * difference, hence its own helper.
     *
     * @param Client $client The Guzzle client built by {@see buildApiClient()}.
     * @param string $path   The request path.
     * @param array<string,mixed> $body The JSON body of the PUT request.
     *
     * @return mixed The unwrapped `result` payload, or `null` on non-2xx / network failure.
     */
    protected function apiPut( Client $client , string $path , array $body ) :mixed
    {
        [ $result ] = $this->apiPutVerbose( $client , $path , $body ) ;
        return $result ;
    }

    /**
     * Issues a `PUT` request against `$path` and returns just the HTTP status code.
     *
     * @param Client $client The Guzzle client built by {@see buildApiClient()}.
     * @param string $path   The request path.
     * @param array<string,mixed> $body The JSON body of the PUT request.
     *
     * @return int The HTTP status code, or `0` if the request failed at the
     *             network level.
     */
    protected function apiPutStatus( Client $client , string $path , array $body ) :int
    {
        return $this->executeSafeStatus( fn() => $client->put( $path , [ GuzzleOption::JSON => $body ] ) ) ;
    }

    /**
     * Issues a `PUT` request against `$path` and returns the result tuple.
     *
     * @param Client $client The Guzzle client built by {@see buildApiClient()}.
     * @param string $path   The request path.
     * @param array<string,mixed> $body The JSON body of the PUT request.
     *
     * @return array{0: mixed, 1: int, 2: string} A tuple `[ result, status, raw ]`.
     *         See {@see apiDeleteVerbose()} for the conventions.
     */
    protected function apiPutVerbose( Client $client , string $path , array $body ) :array
    {
        return $this->executeSafeVerbose( fn() => $client->put( $path , [ GuzzleOption::JSON => $body ] ) ) ;
    }

    /**
     * Resolves the API base URL from the consumer's `$init` array.
     *
     * Call from the consumer constructor right after `parent::__construct`,
     * symmetric to {@see CasbinSyncTrait::initializeCasbinSync()}. The
     * resolved value is stored on `$this->baseUrl` and used as the
     * fallback when the user does not pass `--url`.
     *
     * @param array<mixed> $init The constructor init array. Reads {@see self::BASE_URL}.
     *
     * @return void
     */
    protected function initializeApiClient( array $init ) :void
    {
        $baseUrl = $init[ self::BASE_URL ] ?? null ;

        if( is_string( $baseUrl ) && $baseUrl !== '' )
        {
            $this->baseUrl = $baseUrl ;
        }
    }

    /**
     * Resolves the API base URL with the priority chain :
     *
     *   1. `--url` CLI option (override for staging / CI runs),
     *   2. `$this->baseUrl` injected from the DI container at construction,
     *   3. otherwise an error is written on `$io` and `null` is returned —
     *      no silent hardcoded fallback.
     *
     * The resolved value is stored on {@see self::$resolvedBaseUrl} so that
     * {@see buildTargetApiClient()} / {@see buildAnonClient()} can reuse
     * it without re-resolving the chain.
     *
     * @param InputInterface $input The command input carrying `--url`.
     * @param SymfonyStyle   $io    The IO style used to report missing inputs.
     *
     * @return string|null The trimmed base URL, or `null` when neither the
     *                     CLI option nor the DI value provided one.
     */
    protected function resolveBaseUrl( InputInterface $input , SymfonyStyle $io ) :?string
    {
        $url     = $input->getOption( self::OPTION_URL ) ;
        $baseUrl = is_string( $url ) && $url !== '' ? $url : $this->baseUrl ;

        if( !is_string( $baseUrl ) || $baseUrl === '' )
        {
            $io->error( 'No API base URL resolved — pass --url, or wire ApiClientTrait::BASE_URL via the DI container.' ) ;
            return null ;
        }

        $baseUrl = rtrim( $baseUrl , '/' ) ;

        $this->resolvedBaseUrl = $baseUrl ;

        return $baseUrl ;
    }

    // =========================================================================
    // Private — Internal engines
    // =========================================================================

    /**
     * Asks for the tokens that are not given, without showing them, and writes each one in its option : whoever
     * reads the option later finds it.
     *
     * The second token is asked for on a command that has `--target-token`, and may be left out. Without
     * interaction (`-n`), nothing is asked.
     *
     * A token given on the command line is used, with a reminder : the terminal has already shown it.
     *
     * @param InputInterface $input The command input carrying the tokens.
     * @param SymfonyStyle   $io    The IO style the questions are asked with.
     *
     * @return string|null The first token, or `null` when there is none — the error is then written on `$io`.
     */
    private function askTokens( InputInterface $input , SymfonyStyle $io ) :?string
    {
        $questions = [ self::OPTION_TOKEN => 'Access token (hidden) : ' ] ;

        if( $input->hasOption( self::OPTION_TARGET_TOKEN ) )
        {
            $questions[ self::OPTION_TARGET_TOKEN ] = 'Second token, --target-token (hidden, Enter to go without) : ' ;
        }

        $missing = array_filter( $questions , fn( string $option ) :bool => in_array( $input->getOption( $option ) , [ null , '' ] , true ) , ARRAY_FILTER_USE_KEY ) ;

        if( count( $missing ) < count( $questions ) )
        {
            $io->writeln( '  <comment>⚠ A token on the command line is shown by the terminal and kept in its history. Leave it out to be asked for it.</comment>' ) ;
        }

        foreach( $missing as $option => $question )
        {
            try
            {
                $token = askSecret( "  $question" , $input , $io->getErrorStyle() ) ;
            }
            catch( RuntimeException $e )
            {
                $io->error( $e->getMessage() ) ;

                return null ;
            }

            if( $token !== null )
            {
                $input->setOption( $option , $token ) ;

                $io->writeln( sprintf( '  <info>✓</info> token received (%d characters)' , strlen( $token ) ) ) ;
            }
            elseif( $option === self::OPTION_TOKEN )
            {
                $io->error( 'No access token given : answer the question, or pass --token.' ) ;

                return null ;
            }
            else
            {
                $io->writeln( '  <comment>·</comment> no second token' ) ;
            }
        }

        $io->writeln( '' ) ;

        return (string) $input->getOption( self::OPTION_TOKEN ) ;
    }

    /**
     * Executes an HTTP request and returns only its status code, swallowing
     * Guzzle exceptions.
     *
     * @param callable(): ResponseInterface $request A closure returning a {@see ResponseInterface}.
     *
     * @return int The status code, or `0` on network failure.
     */
    private function executeSafeStatus( callable $request ) :int
    {
        try
        {
            return $request()->getStatusCode() ;
        }
        catch( GuzzleException )
        {
            return 0 ;
        }
    }

    /**
     * Executes an HTTP request and returns the verbose tuple, swallowing
     * Guzzle exceptions.
     *
     * @param callable(): ResponseInterface $request A closure returning a {@see ResponseInterface}.
     *
     * @return array{0: mixed, 1: int, 2: string} The result tuple.
     */
    private function executeSafeVerbose( callable $request ) :array
    {
        try
        {
            return $this->unwrapResponse( $request() ) ;
        }
        catch( GuzzleException $e )
        {
            return [ null , 0 , $e->getMessage() ] ;
        }
    }

    /**
     * Selects the Guzzle handler for the given base URL.
     *
     * Targets whose host ends with {@see self::LOCALHOST_TLD} are reached
     * through the pure-PHP {@see StreamHandler}, which resolves host names
     * via the system resolver and therefore honours a Docker network alias.
     * Every other target keeps the default cURL handler by returning `null`
     * — Guzzle treats a `null` `handler` option as "unset" and builds its
     * standard stack.
     *
     * This works around libcurl hard-coding RFC 6761 : it forces any
     * `*.localhost` name to `127.0.0.1` / `::1`, bypassing DNS, `/etc/hosts`
     * and the alias. In-container test runs (`docker exec`) call the API on
     * its canonical `*.localhost` host, which must resolve to the nginx
     * service — impossible through cURL, transparent through streams.
     *
     * @param string $baseUrl The resolved API base URL.
     *
     * @return HandlerStack|null The stream-based handler stack for a
     *                           `.localhost` target, or `null` to keep the
     *                           default cURL handler.
     */
    private function resolveHandler( string $baseUrl ) :?HandlerStack
    {
        $host = parse_url( $baseUrl , PHP_URL_HOST ) ;

        if ( is_string( $host ) && str_ends_with( strtolower( $host ) , self::LOCALHOST_TLD ) )
        {
            return HandlerStack::create( new StreamHandler() ) ;
        }

        return null ;
    }

    /**
     * Unwraps a Guzzle response into the standard verbose tuple.
     *
     * The first element of the tuple follows the doctrine of the vendor
     * {@see \oihana\controllers\traits\StatusTrait} envelope:
     *
     * - On `2xx`, the `result` key of the success envelope is unwrapped
     *   (or the raw decoded body if the envelope is non-standard).
     * - On `4xx` / `5xx`, the full parsed error envelope is returned as-is
     *   so callers can inspect flat keys like `reason`, `errors`,
     *   `actor_level`, `target_level`, `details`, etc.
     * - If the body is not valid JSON, the first element is `null`.
     *
     * @param ResponseInterface $response The response to parse.
     *
     * @return array{0: mixed, 1: int, 2: string} A tuple `[ payload, status, raw ]`.
     */
    protected function unwrapResponse( ResponseInterface $response ) :array
    {
        $status = $response->getStatusCode() ;
        $raw    = $response->getBody()->getContents() ;
        $data   = json_decode( $raw , true ) ;

        if( $status >= 200 && $status < 300 )
        {
            $result = is_array( $data ) && array_key_exists( Output::RESULT , $data ) ? $data[ Output::RESULT ] : $data ;
            return [ $result , $status , $raw ] ;
        }

        return [ is_array( $data ) ? $data : null , $status , $raw ] ;
    }
}
