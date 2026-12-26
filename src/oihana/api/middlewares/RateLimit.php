<?php

namespace oihana\api\middlewares;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use ReflectionException;
use Throwable;

use oihana\api\auth\m2m\ServiceCall;
use oihana\api\middlewares\traits\RateLimitResponseTrait;
use oihana\arango\auth\traits\models\ServicesModelTrait;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpMethod;
use oihana\enums\jwt\JwtClaim;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

use function oihana\api\helpers\routing\matchRequestPattern;
use function oihana\core\container\resolveDependency;
use function oihana\auth\jwt\helpers\decodeJwtClaims;
use function oihana\http\helpers\auth\getBearerToken;

/**
 * Rate limiting middleware using Memcached for request counting.
 *
 * Limits the number of requests per client (identified by IP address)
 * within a configurable time window. Supports different limits for
 * different route types (auth, write, read, publicAuth).
 *
 * Configuration is injected via the `$init` array:
 * - `enabled`          : Whether rate limiting is active
 * - `rules`            : Associative array of rule type => rule definition
 * - `authPaths`        : Paths that use the 'auth' rule (login, callback, etc.)
 * - `publicAuthPaths`  : Paths that use the 'publicAuth' rule (per-IP + per-email)
 *
 * Both path lists are matched with {@see matchRequestPattern()}, like the auth passthrough list :
 * an entry is exact unless it carries `:name`, `*` or `**`. 🚨 Never by prefix — the passthrough
 * list declares the public root `/`, which a prefix match turns into every path of the API.
 *
 * Rule shape:
 * - Standard rules (`auth`, `write`, `read`, `default`) use
 *   `{ limit: int, window: int }`.
 * - The `publicAuth` rule uses a nested shape with one always-on counter
 *   plus opt-in per-target counters:
 *   `{ ip: { limit, window }, email?: { limit, window }, userId?: { limit, window } }`.
 *   The IP counter is keyed on the client address; the email counter is
 *   keyed on the SHA-256 hash of the lowercased `email` field; the userId
 *   counter is keyed on the SHA-256 hash of the `userId` field parsed from
 *   the request JSON body. Per-target counters activate only when their
 *   matching field is present in the body — a single route can therefore
 *   pick the relevant target by what it accepts in input
 *   (`/password-reset` reads `email`, `/invitations/accept-password` reads
 *   `userId`). Any counter overflowing yields a 429.
 *
 * Response headers on every request:
 * - `X-RateLimit-Limit`     : Maximum requests allowed in the window
 * - `X-RateLimit-Remaining` : Requests remaining in the current window
 * - `X-RateLimit-Reset`     : Unix timestamp when the current window resets
 *
 * Response on 429:
 * - `Retry-After` : Seconds until the window resets
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class RateLimit extends Controller implements MiddlewareInterface
{
    use RateLimitResponseTrait ,
        ServicesModelTrait     ;

    /**
     * Creates a new RateLimit instance.
     *
     * @param Container $container The DI container reference.
     * @param array     $init      Supports:
     *                             - {@see self::ENABLED}: bool
     *                             - {@see self::RULES}: array of rule definitions
     *                             - {@see self::AUTH_PATHS}: array of auth paths
     *                             - {@see self::PUBLIC_AUTH_PATHS}: array of publicAuth paths
     *                             - {@see self::MEMCACHED}: Memcached instance or DI key
     *                             - {@see self::SERVICES_MODEL}: services Documents model
     *                               (optional — when present, enables M2M detection
     *                               and the dedicated `m2m` rule)
     *                             - {@see self::SERVICE_CALL}: the {@see ServiceCall} of the request
     *                               (optional — tells the log of the service accounts which service called)
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $this->initializeMemcached    ( $init , $container ) ;
        $this->initializeServicesModel( $init , $container ) ;

        $this->authPaths        = $init[ self::AUTH_PATHS        ] ?? [] ;
        $this->enabled          = (bool) ( $init[ self::ENABLED  ] ?? false ) ;
        $this->publicAuthPaths  = $init[ self::PUBLIC_AUTH_PATHS ] ?? [] ;
        $this->rateLimitRules   = $init[ self::RULES             ] ?? [] ;

        $serviceCallKey    = $init[ self::SERVICE_CALL ] ?? null ;
        $serviceCall       = resolveDependency( is_string( $serviceCallKey ) ? $serviceCallKey : null , $container ) ;
        $this->serviceCall = $serviceCall instanceof ServiceCall ? $serviceCall : null ;
    }

    /**
     * Initialization key for the enabled flag.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Initialization key for the rate limit rules.
     */
    public const string RULES = 'rules' ;

    /**
     * Initialization key for the auth paths (login, callback, etc.).
     */
    public const string AUTH_PATHS = 'authPaths' ;

    /**
     * Initialization key for the public-auth paths (public password-reset, etc.).
     */
    public const string PUBLIC_AUTH_PATHS = 'publicAuthPaths' ;

    /**
     * Initialization key for the {@see ServiceCall} of the request, which tells
     * the log of the service accounts which service called — read here from a
     * token NOT verified yet.
     */
    public const string SERVICE_CALL = 'serviceCall' ;

    /**
     * Rule type for authentication routes.
     */
    public const string RULE_AUTH = 'auth' ;

    /**
     * Rule type for public authentication routes (public password reset, etc.).
     * Uses a dual IP + email counter shape.
     */
    public const string RULE_PUBLIC_AUTH = 'publicAuth' ;

    /**
     * Rule type for Service Account (M2M) traffic. Activated when the
     * incoming Bearer token resolves to a `services` document. Here, before
     * the token is verified, the counter is keyed on the client IP ; the
     * quota of the service itself is counted by {@see ServiceRateLimit}.
     */
    public const string RULE_M2M = 'm2m' ;

    /**
     * Rule type for write operations (POST, PATCH, PUT, DELETE).
     */
    public const string RULE_WRITE = 'write' ;

    /**
     * Rule type for read operations (GET).
     */
    public const string RULE_READ = 'read' ;

    /**
     * Default rule type (fallback).
     */
    public const string RULE_DEFAULT = 'default' ;

    /**
     * Config key for the limit value within a rule.
     */
    public const string LIMIT = 'limit' ;

    /**
     * Config key for the window value (seconds) within a rule.
     */
    public const string WINDOW = 'window' ;

    /**
     * Nested key: IP-based sub-rule within a `publicAuth` rule.
     */
    public const string IP = 'ip' ;

    /**
     * Nested key: email-based sub-rule within a `publicAuth` rule.
     */
    public const string EMAIL = 'email' ;

    /**
     * Nested key: userId-based sub-rule within a `publicAuth` rule.
     */
    public const string USER_ID = 'userId' ;

    /**
     * Memcached key prefix for rate limit counters.
     */
    public const string KEY_PREFIX = 'ratelimit' ;

    /**
     * Sentinel value cached under the M2M resolution key when the JWT `sub`
     * does NOT match any service. Avoids re-querying Arango on every PKCE
     * request — see `lookupServiceKeyFromSub` for the trade-off (a brand-new
     * Service may take up to {@see self::M2M_RESOLVE_TTL} seconds to escape
     * a previously-cached negative answer).
     */
    private const string M2M_NEGATIVE_SENTINEL = '__NOT_M2M__' ;

    /**
     * TTL (seconds) for the M2M sub → service `_key` resolution cache, used
     * for both positive matches and negative results.
     */
    private const int M2M_RESOLVE_TTL = 60 ;

    /**
     * Whether rate limiting is enabled.
     */
    protected bool $enabled = false ;

    /**
     * Rate limit rules indexed by type (auth, write, read, default, publicAuth).
     */
    protected array $rateLimitRules = [] ;

    /**
     * Paths that match the 'auth' rate limit rule.
     */
    protected array $authPaths = [] ;

    /**
     * Paths that match the 'publicAuth' rate limit rule (per-IP + per-email).
     */
    protected array $publicAuthPaths = [] ;

    /**
     * The record of the service that calls, read by the log of the service
     * accounts ({@see ServiceAccessLog}).
     */
    protected ?ServiceCall $serviceCall = null ;

    /**
     * Process an incoming request with rate limiting.
     *
     * @param Request $request Incoming PSR-7 request
     * @param RequestHandler $handler Next request handler
     *
     * @return ResponseInterface The resulting response, with rate limit headers.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function process( Request $request , RequestHandler $handler ) :ResponseInterface
    {
        if( !$this->enabled || !$this->memcached )
        {
            return $handler->handle( $request ) ;
        }

        $clientIp = ClientIp::from( $request ) ?? '' ;
        $method   = $request->getMethod() ;
        $path     = $request->getUri()->getPath() ;
        $ruleType = $this->resolveRuleType( $method , $path ) ;

        if( $ruleType === self::RULE_PUBLIC_AUTH )
        {
            return $this->processPublicAuth( $request , $handler , $clientIp ) ;
        }

        // A token that names a service account (M2M) gets the `m2m` rule, still
        // keyed on the client address : the token is not verified yet. We skip `auth` paths
        // (login / callback don't carry a Bearer in practice) and the
        // `publicAuth` branch already returned above.
        if( $ruleType !== self::RULE_AUTH )
        {
            $serviceKey = $this->resolveM2MServiceKey( $request ) ;

            if( $serviceKey !== null )
            {
                $this->serviceCall?->suspect( $serviceKey ) ;

                return $this->processM2M( $request , $handler , $clientIp ) ;
            }
        }

        return $this->processSingleCounter( $request , $handler , $clientIp , $ruleType ) ;
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Standard single-counter flow used for `auth`, `write`, `read`, `default`.
     *
     * @param Request $request
     * @param RequestHandler $handler
     * @param string $clientIp
     * @param string $ruleType
     *
     * @return ResponseInterface
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function processSingleCounter
    (
        Request        $request  ,
        RequestHandler $handler  ,
        string         $clientIp ,
        string         $ruleType
    )
    :ResponseInterface
    {
        $rule = $this->getRule( $ruleType ) ;

        $limit  = (int) ( $rule[ self::LIMIT  ] ?? 100 ) ;
        $window = (int) ( $rule[ self::WINDOW ] ?? 60  ) ;

        $windowStart = (int) floor( time() / $window ) * $window ;
        $windowReset = $windowStart + $window ;

        $key   = self::KEY_PREFIX . ":$clientIp:$ruleType:$windowStart" ;
        $count = $this->incrementCounter( $key , $window ) ;

        $remaining = max( 0 , $limit - $count ) ;

        if( $count > $limit )
        {
            return $this->tooManyRequests( $limit , $windowReset ) ;
        }

        return $this->withRateLimitHeaders( $handler->handle( $request ) , $limit , $remaining , $windowReset ) ;
    }

    /**
     * Counter flow for a call whose token names a service account (M2M), before
     * that token is verified.
     *
     * 🚨 Keyed on the client address, never on the service : the signature of the
     * token is not checked yet, and anyone who knows the `sub` of a service can
     * forge a token that names it (ANOMALIES A-053). Counted on the service, those
     * forged calls would use up the quota of the true service ; counted on the
     * address, they only use up the quota of the address that sends them. The
     * quota of the service itself is counted by {@see ServiceRateLimit}, under
     * {@see CheckJwtAuthentication}, once the token is verified and the service
     * admitted.
     *
     * The key shape is `ratelimit:m2m:ip:{ip}:{windowStart}`, apart from the
     * keys of the other rules and from the key of a service.
     *
     * The `X-RateLimit-*` headers of {@see ServiceRateLimit} win : a service
     * admitted sees its own quota, a refused token sees the quota of its address.
     *
     * @param Request $request The incoming request.
     * @param RequestHandler $handler The next handler.
     * @param string $clientIp The client address.
     *
     * @return ResponseInterface The `429`, or the response of the handler with the rate limit headers.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function processM2M
    (
        Request        $request  ,
        RequestHandler $handler  ,
        string         $clientIp
    )
    :ResponseInterface
    {
        $rule = $this->getRule( self::RULE_M2M ) ;

        $limit  = (int) ( $rule[ self::LIMIT  ] ?? 5000 ) ;
        $window = (int) ( $rule[ self::WINDOW ] ?? 60   ) ;

        $windowStart = (int) floor( time() / $window ) * $window ;
        $windowReset = $windowStart + $window ;

        $key   = self::KEY_PREFIX . ':' . self::RULE_M2M . ':' . self::IP . ":$clientIp:$windowStart" ;
        $count = $this->incrementCounter( $key , $window ) ;

        if( $count > $limit )
        {
            return $this->tooManyRequests( $limit , $windowReset ) ;
        }

        $response = $handler->handle( $request ) ;

        if( $response->hasHeader( HttpHeader::X_RATELIMIT_LIMIT ) )
        {
            return $response ;
        }

        return $this->withRateLimitHeaders( $response , $limit , max( 0 , $limit - $count ) , $windowReset ) ;
    }

    /**
     * Multi-counter flow for the `publicAuth` rule.
     *
     * Enforces an always-on per-IP quota plus opt-in per-target quotas
     * (one per body field declared in the rule definition):
     *
     * - **IP counter**     : keyed on the client address. Always applied.
     * - **email counter**  : keyed on the SHA-256 hash of the lowercased
     *                        `email` body field. Activates when the rule
     *                        declares an `email` block AND the request
     *                        body carries an `email` field.
     * - **userId counter** : keyed on the SHA-256 hash of the `userId` body
     *                        field. Activates when the rule declares a
     *                        `userId` block AND the request body carries a
     *                        `userId` field.
     *
     * Any counter overflowing yields a 429. When the body carries none of
     * the recognised target fields, only the IP quota applies — routes
     * using this rule type should themselves treat the missing field as a
     * normal "always 204" case.
     *
     * @param Request $request
     * @param RequestHandler $handler
     * @param string $clientIp
     *
     * @return ResponseInterface
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function processPublicAuth
    (
        Request        $request  ,
        RequestHandler $handler  ,
        string         $clientIp
    )
    :ResponseInterface
    {
        $rule   = $this->getRule( self::RULE_PUBLIC_AUTH ) ;
        $ipRule = is_array( $rule[ self::IP ] ?? null ) ? $rule[ self::IP ] : [] ;

        $ipLimit  = (int) ( $ipRule[ self::LIMIT  ] ?? 3  ) ;
        $ipWindow = (int) ( $ipRule[ self::WINDOW ] ?? 60 ) ;

        $ipWindowStart = (int) floor( time() / $ipWindow ) * $ipWindow ;
        $ipWindowReset = $ipWindowStart + $ipWindow ;

        // IP counter (always applied).
        $ipKey   = self::KEY_PREFIX . ":$clientIp:" . self::RULE_PUBLIC_AUTH . ":" . self::IP . ":$ipWindowStart" ;
        $ipCount = $this->incrementCounter( $ipKey , $ipWindow ) ;

        if( $ipCount > $ipLimit )
        {
            return $this->tooManyRequests( $ipLimit , $ipWindowReset ) ;
        }

        // Per-target counters. Only activate when the rule declares the
        // matching block AND the body carries the matching field. The
        // email and userId fields are mutually exclusive in practice
        // (each public route reads one or the other), but the loop tolerates
        // both so we don't have to special-case it here.
        foreach( [ self::EMAIL , self::USER_ID ] as $field )
        {
            $blocked = $this->applyTargetCounter( $request , $rule , $field ) ;

            if( $blocked !== null )
            {
                return $blocked ;
            }
        }

        // Expose the IP quota on success — stable indicator for clients,
        // per-target counters stay opaque to avoid leaking state.
        $remaining = max( 0 , $ipLimit - $ipCount ) ;
        $response  = $handler->handle( $request ) ;

        return $this->withRateLimitHeaders( $response , $ipLimit , $remaining , $ipWindowReset ) ;
    }

    /**
     * Applies one per-target counter (email, userId, …) within the
     * `publicAuth` rule. Returns a 429 response if the quota is exceeded,
     * `null` if the counter does not trigger or stays under its limit.
     *
     * The counter only activates when both:
     * - the rule declares a matching `<field>` sub-block (with `limit` /
     *   `window`);
     * - the request body carries a non-empty `<field>` value.
     *
     * The email field is normalised to lowercase before hashing because
     * email addresses are case-insensitive on the local part of most
     * providers — userId and any future field are hashed verbatim.
     *
     * @param Request $request
     * @param array $rule
     * @param string $field
     *
     * @return ResponseInterface|null
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function applyTargetCounter
    (
        Request $request ,
        array   $rule ,
        string  $field
    )
    :?ResponseInterface
    {
        $subRule = is_array( $rule[ $field ] ?? null ) ? $rule[ $field ] : null ;

        if( $subRule === null )
        {
            return null ;
        }

        $hash = $this->extractBodyFieldHash( $request , $field , $field === self::EMAIL ) ;

        if( $hash === null )
        {
            return null ;
        }

        $limit       = (int) ( $subRule[ self::LIMIT  ] ?? 1   ) ;
        $window      = (int) ( $subRule[ self::WINDOW ] ?? 300 ) ;
        $windowStart = (int) floor( time() / $window ) * $window ;
        $windowReset = $windowStart + $window ;

        $key   = self::KEY_PREFIX . ":" . self::RULE_PUBLIC_AUTH . ":$field:$hash:$windowStart" ;
        $count = $this->incrementCounter( $key , $window ) ;

        if( $count > $limit )
        {
            return $this->tooManyRequests( $limit , $windowReset ) ;
        }

        return null ;
    }

    /**
     * Extracts the Service Account `_key` from the incoming Bearer token
     * when the JWT `sub` resolves to a service document.
     *
     * The token is decoded WITHOUT signature verification — full crypto
     * validation happens later in `CheckJwtAuthentication`. The key it gives
     * picks the rule only, never the counter : a forged token falls into the
     * more generous `m2m` rule, but on the counter of its own address (see
     * {@see self::processM2M()}), so it can never use up the quota of the
     * service it names. The Casbin subject namespacing (`service:{_key}`)
     * keeps the authorisation surface separate even when the rule differs.
     *
     * Returns `null` when:
     * - the {@see ServicesModelTrait} model is not configured (M2M
     *   detection disabled — middleware is autonomous);
     * - no Bearer header is present;
     * - the token is malformed (wrong segment count, bad base64, non-JSON);
     * - the `sub` claim is missing or does not resolve to a service.
     */
    private function resolveM2MServiceKey( Request $request ) :?string
    {
        if( $this->servicesModel === null )
        {
            return null ;
        }

        // RFC 6750 §2.1 — Authorization scheme matched case-insensitively
        // via oihana\http\helpers\auth\getBearerToken().
        $token = getBearerToken( $request ) ;

        if( $token === null )
        {
            return null ;
        }

        $claims = decodeJwtClaims( $token ) ;

        if( $claims === null )
        {
            return null ;
        }

        $sub = $claims[ JwtClaim::SUB ] ?? null ;

        if( !is_string( $sub ) || $sub === '' )
        {
            return null ;
        }

        return $this->lookupServiceKeyFromSub( $sub ) ;
    }

    /**
     * Resolves a JWT `sub` claim to a service `_key` with a positive /
     * negative Memcached cache (TTL {@see self::M2M_RESOLVE_TTL}s).
     *
     * - **Positive cache** : the service `_key` is stored verbatim under
     *   `ratelimit:m2m:resolve:{sha256(sub)}` — subsequent M2M requests
     *   from the same Service skip the Arango lookup entirely.
     * - **Negative cache** : when the `sub` does NOT match a service
     *   (i.e. it's a PKCE user), the sentinel
     *   {@see self::M2M_NEGATIVE_SENTINEL} is cached under the same key
     *   so a chatty PKCE caller does not pay one Arango query per request.
     *
     * Trade-off : a newly-created Service whose `sub` was negatively
     * cached during the past minute will keep matching the legacy
     * `read` / `write` bucket until the TTL elapses (≤ 60 s by default).
     * Acceptable because brand-new services are in a test phase and a
     * `bun flush` clears the cache instantly when needed.
     *
     * The `sub` is hashed (SHA-256) before being baked into the cache
     * key to keep Memcached keys uniform in length and free of separator
     * characters (Zitadel subs can be long URN-style strings).
     */
    private function lookupServiceKeyFromSub( string $sub ) :?string
    {
        $cacheKey = self::KEY_PREFIX . ':' . self::RULE_M2M . ':resolve:' . hash( HashAlgorithm::SHA256 , $sub ) ;
        $cached   = $this->memcached->get( $cacheKey ) ;

        if( is_string( $cached ) && $cached !== '' )
        {
            return $cached === self::M2M_NEGATIVE_SENTINEL ? null : $cached ;
        }

        $serviceKey = null ;

        try
        {
            $service = $this->servicesModel?->get
            ([
                Arango::KEY   => Schema::IDENTIFIER ,
                Arango::VALUE => $sub
            ]) ;

            if( is_object( $service ) )
            {
                $candidate = $service->_key ?? null ;

                if( is_string( $candidate ) && $candidate !== '' )
                {
                    $serviceKey = $candidate ;
                }
            }
        }
        catch( Throwable )
        {
            $serviceKey = null ;
        }

        $this->memcached->set
        (
            $cacheKey ,
            $serviceKey ?? self::M2M_NEGATIVE_SENTINEL ,
            self::M2M_RESOLVE_TTL
        ) ;

        return $serviceKey ;
    }

    /**
     * Attempts to extract a single string field from the request JSON body
     * and returns its SHA-256 hash.
     *
     * RateLimit runs BEFORE Slim's BodyParsingMiddleware, so
     * {@see Request::getParsedBody()} is not yet populated. We read the
     * raw JSON stream directly, then rewind it so downstream middlewares
     * can still parse the body.
     *
     * @param Request $request   The PSR-7 request.
     * @param string  $field     Name of the body field to extract.
     * @param bool    $lowercase When true, the value is lowercased before
     *                           hashing (used for emails — case-insensitive
     *                           on the local part of most providers).
     *
     * @return string|null The SHA-256 hash of the (optionally lowercased)
     *                     value when present and syntactically valid;
     *                     null otherwise.
     */
    private function extractBodyFieldHash( Request $request , string $field , bool $lowercase = false ) :?string
    {
        $body = $request->getBody() ;

        if( !$body->isReadable() )
        {
            return null ;
        }

        $raw = (string) $body ;

        if( $body->isSeekable() )
        {
            $body->rewind() ;
        }

        if( $raw === '' )
        {
            return null ;
        }

        $parsed = json_decode( $raw , true ) ;

        if( !is_array( $parsed ) )
        {
            return null ;
        }

        $value = $parsed[ $field ] ?? null ;

        if( !is_string( $value ) || $value === '' )
        {
            return null ;
        }

        return hash( HashAlgorithm::SHA256 , $lowercase ? strtolower( $value ) : $value ) ;
    }

    /**
     * Get the rate limit rule for a given type with fallback to default.
     *
     * @param string $type The rule type.
     *
     * @return array The rule array (shape varies by type — see class PHPDoc).
     */
    private function getRule( string $type ) :array
    {
        return $this->rateLimitRules[ $type ]
            ?? $this->rateLimitRules[ self::RULE_DEFAULT ]
            ?? [ self::LIMIT => 100 , self::WINDOW => 60 ] ;
    }

    /**
     * Determine which rate limit rule applies to the current request.
     *
     * Priority order:
     * 1. `publicAuth` paths (strictest, dual per-IP + per-email);
     * 2. `auth` paths (login / callback / passthrough family);
     * 3. HTTP method based — `write` for POST/PATCH/PUT/DELETE, `read` otherwise.
     *
     * Paths are matched with {@see matchRequestPattern()}, never by prefix.
     *
     * @param string $method The HTTP method.
     * @param string $path   The request URI path.
     *
     * @return string The resolved rule type.
     */
    private function resolveRuleType( string $method , string $path ) :string
    {
        if ( array_any( $this->publicAuthPaths , fn( mixed $p ) => is_string( $p ) && matchRequestPattern( $p , $method , $path ) ) )
        {
            return self::RULE_PUBLIC_AUTH ;
        }

        if ( array_any( $this->authPaths , fn( mixed $authPath ) => is_string( $authPath ) && matchRequestPattern( $authPath , $method , $path ) ) )
        {
            return self::RULE_AUTH ;
        }

        return match( $method )
        {
            HttpMethod::POST ,
            HttpMethod::PATCH ,
            HttpMethod::PUT ,
            HttpMethod::DELETE => self::RULE_WRITE ,
            default            => self::RULE_READ ,
        } ;
    }
}
