<?php

namespace oihana\api\middlewares;

use oihana\enums\Char;
use ReflectionException;
use Throwable;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

use Slim\Psr7\Response;

use Firebase\JWT\ExpiredException;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;

use oihana\auth\jwt\IdTokenValidator;
use oihana\auth\jwt\JwksKeyFetcher;
use oihana\arango\auth\traits\models\InvitationsModelTrait;
use oihana\arango\auth\traits\models\ServicesModelTrait;
use oihana\arango\auth\traits\models\SessionsModelTrait;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\api\auth\CurrentCaller;
use oihana\api\auth\m2m\ServiceCall;
use oihana\api\controllers\auth\traits\AccountPhotosTrait;
use oihana\api\controllers\auth\traits\DeviceMemoryTrait;
use oihana\api\enums\ApiHeader;
use oihana\api\enums\ApiReason;
use oihana\api\exceptions\AuthenticationUnavailableException;
use oihana\api\middlewares\traits\AuthPassthroughTrait;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Filter;
use oihana\auth\enums\CasbinSubject;
use oihana\auth\exceptions\IdTokenUnverifiableException;
use oihana\auth\exceptions\IdTokenValidationException;
use oihana\controllers\Controller;
use oihana\controllers\enums\Skin;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\GuzzleOption;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\RequestAttribute;
use oihana\enums\oauth2\OAuth2GrantType;
use oihana\enums\oauth2\OAuth2Parameter;
use oihana\enums\Output;
use oihana\zitadel\enums\ZitadelCookie;
use oihana\zitadel\enums\ZitadelEndpoint;
use oihana\zitadel\OAuthClientResolver;
use oihana\zitadel\traits\SessionCreatorTrait;

use xyz\oihana\schema\constants\auth\TokenResponseField;
use xyz\oihana\schema\constants\ServiceOwnerStatus;
use xyz\oihana\schema\constants\UserStatus;
use xyz\oihana\schema\auth\Service;
use xyz\oihana\schema\auth\Session;
use xyz\oihana\schema\auth\User;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use function oihana\api\helpers\auth\serviceOwnerStatus;
use function oihana\auth\jwt\helpers\extractSidFromClaims;
use function oihana\core\container\resolveDependency;
use function oihana\http\helpers\auth\getBearerToken;
use function oihana\http\helpers\cookies\buildSetCookieHeader;

/**
 * JWT Authentication Middleware.
 *
 * This middleware validates a Bearer JWT access token and injects authentication
 * data into the PSR-7 request attributes for downstream processing.
 *
 * It supports two token sources (in order of priority):
 * 1. Authorization header (`Bearer <token>`)
 * 2. Cookie (`access_token`)
 *
 * The token is validated using JSON Web Key Sets (JWKS) retrieved from the
 * configured identity provider (e.g. Zitadel). Signature verification includes
 * automatic retry on key rotation.
 *
 * When the access token is expired and a refresh token is available in cookies,
 * the middleware automatically refreshes the tokens via the Zitadel token endpoint
 * and injects the new cookies into the response.
 *
 * Additional validations performed:
 * - Token signature (via JWKS)
 * - Expiration (`exp` claim)
 * - Issuer (`iss` claim)
 * - Audience (`aud` claim, using Zitadel Project ID)
 *
 * On successful authentication, the middleware enriches the request with:
 * - `self::ATTR_JWT`              : Decoded JWT claims as an object
 * - `RequestAttribute::USER_ID`   : User identifier (`sub` claim)
 *
 * If authentication fails, a 401 Unauthorized response is returned.
 *
 * All configuration is injected via the `$init` array:
 * - `issuer`   : Expected JWT issuer (e.g. Zitadel instance URL)
 * - `audience` : Expected JWT audience (e.g. Zitadel project ID)
 * - `clientId` : OIDC client ID for token refresh
 * - `fetcher`  : JwksKeyFetcher service ID or instance
 * - `accountPhotos` : Optional photo of the accounts, read again when a session is created
 * - `currentCaller` : Optional record of who is connected ({@see CurrentCaller})
 * - `deviceMemory`  : Optional memory of the devices of the users, which tells `Session.newDevice`
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 *
 * @see https://datatracker.ietf.org/doc/html/rfc7519 JWT specification
 */
class CheckJwtAuthentication extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new CheckJwtAuthentication instance.
     *
     * @param Container $container The DI container reference.
     * @param array     $init      Supports: issuer, audience, clientId, fetcher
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

        $this->initializeAuthPassthrough( $init ) ;

        $this->expectedIssuer   = $init[ self::ISSUER    ] ?? Char::EMPTY ;
        $this->expectedAudience = $init[ self::AUDIENCE  ] ?? Char::EMPTY ;
        $this->clientId         = $init[ self::CLIENT_ID ] ?? Char::EMPTY ;

        /** @var array{domain?: string, secure?: bool, path?: string, sameSite?: string, priority?: string, partitioned?: bool} $cookieOptions */
        $cookieOptions          = $init[ self::COOKIE_OPTIONS  ] ?? [] ;
        $this->cookieOptions    = $cookieOptions ;

        $this->sessionDuration  = (int) ( $init[ self::SESSION_DURATION ] ?? 2592000 ) ;

        $this->fetcher             = resolveDependency( $init[ self::FETCHER               ] ?? null , $container ) ;
        $this->idTokenValidator    = resolveDependency( $init[ self::ID_TOKEN_VALIDATOR    ] ?? null , $container ) ;
        $this->oauthClientResolver = resolveDependency( $init[ self::OAUTH_CLIENT_RESOLVER ] ?? null , $container ) ;

        $serviceCallKey    = $init[ self::SERVICE_CALL ] ?? null ;
        $serviceCall       = resolveDependency( is_string( $serviceCallKey ) ? $serviceCallKey : null , $container ) ;
        $this->serviceCall = $serviceCall instanceof ServiceCall ? $serviceCall : null ;

        $callerKey    = $init[ self::CURRENT_CALLER ] ?? null ;
        $caller       = resolveDependency( is_string( $callerKey ) ? $callerKey : null , $container ) ;
        $this->caller = $caller instanceof CurrentCaller ? $caller : null ;

        $this->initializeAccountPhotos    ( $init , $container )
             ->initializeDeviceMemory     ( $init , $container )
             ->initializeInvitationsModel ( $init , $container )
             ->initializeSessionsModel    ( $init , $container )
             ->initializeServicesModel    ( $init , $container )
             ->initializeUsersModel       ( $init , $container )
             ->initializeUnavailableRetryAfter( $init ) ;

    }

    use AccountPhotosTrait     ,
        AuthPassthroughTrait   ,
        DeviceMemoryTrait      ,
        InvitationsModelTrait  ,
        ServicesModelTrait     ,
        SessionCreatorTrait    ,
        SessionsModelTrait     ,
        UsersModelTrait        ;

    /**
     * Request attribute key for the decoded id_token claims (object
     * form) when the optional `X-Id-Token` header was validated
     * successfully. Null when the header was absent or skipped.
     *
     * Downstream consumers (e.g. `SessionCreatorTrait::createSession`
     * and `lazyCreateSession`) read this attribute to capture the
     * Zitadel `sid` claim — persisted on the session row at bootstrap,
     * and matched against revoked rows by `isSidRevoked` to refuse
     * silent-refresh attempts chained to a terminated Zitadel session.
     */
    public const string ATTR_ID_TOKEN_CLAIMS = 'idTokenClaims' ;

    /**
     * Request attribute key for the ArangoDB `_key` of the session row that
     * authorized the request. Only set for PKCE requests with a successful
     * session validation; null for M2M or when the session model is absent.
     *
     * Downstream controllers can read this attribute to identify the current
     * session — e.g. to exclude it from a session-revocation flow.
     */
    public const string ATTR_SESSION_KEY = 'sessionKey' ;

    /**
     * Request attribute key for the decoded JWT claims.
     */
    public const string ATTR_JWT = 'jwt' ;

    /**
     * Request attribute key for the authentication type ('pkce' or 'm2m').
     */
    public const string ATTR_AUTH_TYPE = 'authType' ;

    /**
     * Initialization key for the expected JWT audience.
     */
    public const string AUDIENCE = 'audience' ;

    /**
     * Authentication type: PKCE (human user via browser).
     */
    public const string AUTH_TYPE_PKCE = 'pkce' ;

    /**
     * Authentication type: M2M (machine-to-machine via client credentials).
     */
    public const string AUTH_TYPE_M2M = 'm2m' ;

    /**
     * Initialization key for the OIDC client ID (used for token refresh).
     */
    public const string CLIENT_ID = 'clientId' ;

    /**
     * Initialization key for the pre-computed cookie attributes
     * passed to {@see buildSetCookieHeader}
     * when the silent-refresh path emits new access / refresh tokens.
     * Produced by the DI factory via
     * {@see \oihana\api\helpers\cookies\buildAuthCookieOptions()}.
     */
    public const string COOKIE_OPTIONS = 'cookieOptions' ;

    /**
     * Initialization key for the {@see CurrentCaller} of the request, which tells
     * who is connected to a code that does not receive the request.
     */
    public const string CURRENT_CALLER = 'currentCaller' ;

    /**
     * How many seconds a client is told to wait when the definition says nothing.
     */
    public const int DEFAULT_UNAVAILABLE_RETRY_AFTER = 5 ;

    /**
     * Initialization key for the JWKS key fetcher dependency.
     */
    public const string FETCHER = 'fetcher' ;

    /**
     * Initialization key for the IdTokenValidator dependency used to
     * verify the optional `X-Id-Token` header forwarded by the
     * NextJS-server wrapper.
     */
    public const string ID_TOKEN_VALIDATOR = 'idTokenValidator' ;

    /**
     * Initialization key for the expected JWT issuer.
     */
    public const string ISSUER = 'issuer' ;

    /**
     * Initialization key for the OAuth client resolver used to enrich Session.name.
     */
    public const string OAUTH_CLIENT_RESOLVER = 'oauthClientResolver' ;

    /**
     * Result key for the {@see validateSession()} return array — the
     * typed `ApiReason` failure code (null on success). Aliased to
     * {@see Output::REASON} so the same string is used
     * internally to read the validation result and externally to
     * write the body envelope of error responses.
     */
    public const string REASON = Output::REASON ;

    /**
     * Initialization key for the {@see ServiceCall} of the request, which tells
     * the log of the service accounts which service called.
     */
    public const string SERVICE_CALL = 'serviceCall' ;

    /**
     * Initialization key for the session duration in seconds.
     */
    public const string SESSION_DURATION = 'sessionDuration' ;

    /**
     * Result key for the {@see validateSession()} return array —
     * boolean indicator that a row matching the access token's hash
     * was found in the sessions collection (regardless of its
     * `active` flag).
     */
    public const string SESSION_FOUND = 'sessionFound' ;

    /**
     * Result key for the {@see validateSession()} return array — the
     * current `session.id` value (Schema.org `@id`, mirror of the
     * Zitadel `sid` claim) on the matched row, or null when the row
     * is absent or does not carry it yet.
     */
    public const string SESSION_ID = 'sessionId' ;

    /**
     * Result key for the {@see validateSession()} return array — the
     * Arango `_key` of the matched session row, or null when no row
     * was found.
     */
    public const string SESSION_KEY = 'sessionKey' ;

    /**
     * Initialization key for the number of seconds a client is told to wait
     * when its token could not be verified ({@see self::unavailable()}).
     */
    public const string UNAVAILABLE_RETRY_AFTER = 'unavailableRetryAfter' ;

    /**
     * Result key for the {@see validateSession()} return array —
     * boolean status (true when the session is valid and the request
     * can proceed downstream).
     */
    public const string VALID = 'valid' ;

    /**
     * What is read of an account to tell whether it is disabled : without fields to
     * read, the users model answers the whole account, its roles, permissions and
     * identities included.
     *
     * @var array<string, string|null>
     */
    private const array ACCOUNT_STATUS_FIELDS =
    [
        Schema::_KEY => Filter::DEFAULT ,
        User::STATUS => Filter::DEFAULT ,
    ] ;

    /**
     * The record of who is connected, for a code that does not receive the request.
     */
    protected ?CurrentCaller $caller = null ;

    /**
     * The expected JWT issuer URL.
     */
    protected string $expectedIssuer = '' ;

    /**
     * The expected JWT audience (project ID).
     */
    protected string $expectedAudience = '' ;

    /**
     * Pre-computed cookie attributes shared by the access-token and
     * refresh-token Set-Cookie headers emitted by the silent-refresh
     * path. Mirrors the options used by `CallbackController` so the
     * browser overwrites the live cookies cleanly.
     *
     * @var array{domain?: string, secure?: bool, path?: string, sameSite?: string, priority?: string, partitioned?: bool}
     */
    protected array $cookieOptions = [] ;

    /**
     * The OIDC client ID for token refresh.
     */
    protected string $clientId = '' ;

    /**
     * The JWKS key fetcher for JWT signature verification.
     */
    protected ?JwksKeyFetcher $fetcher = null ;

    /**
     * The HTTP client the token endpoint is called with on a renewal, or null to
     * build the default one. Settable so the renewal can be exercised without a
     * network.
     */
    protected ?Client $tokenClient = null ;

    /**
     * How many seconds a client is told to wait (`Retry-After`) when its token
     * could not be verified because the identity provider did not answer.
     */
    protected int $unavailableRetryAfter = self::DEFAULT_UNAVAILABLE_RETRY_AFTER ;

    /**
     * Validates the optional `X-Id-Token` header (signature + issuer +
     * sub match against the access token). Null when the dependency
     * is not configured — the middleware then falls back to the
     * legacy access-token-only flow regardless of the header.
     */
    protected ?IdTokenValidator $idTokenValidator = null ;

    /**
     * The session duration in seconds (for extending on refresh).
     */
    protected int $sessionDuration = 2592000 ;

    /**
     * The OAuth client resolver used to populate Session.name with the human-readable
     * Zitadel application label (optional — falls back to null name when missing).
     */
    protected ?OAuthClientResolver $oauthClientResolver = null ;

    /**
     * The record of the service that calls, read by the log of the service
     * accounts ({@see \oihana\api\middlewares\ServiceAccessLog}).
     */
    protected ?ServiceCall $serviceCall = null ;

    /**
     * Holds new cookies to inject into the response after a token refresh.
     *
     * @var string[]
     */
    private array $refreshedCookies = [] ;

    /**
     * Stores the old access token for session update on refresh.
     */
    private ?string $oldAccessToken = null ;

    /**
     * Process an incoming server request and perform JWT authentication.
     *
     * @param Request        $request Incoming PSR-7 request
     * @param RequestHandler $handler Next request handler
     *
     * @return ResponseInterface The resulting response
     */
    public function process( Request $request , RequestHandler $handler ) :ResponseInterface
    {
        // Skip if auth is disabled or route is in passthrough list
        if( !$this->isAuthEnabled() || $this->isPassthrough( $request ) )
        {
            return $handler->handle( $request ) ;
        }

        // Extract Bearer token from: 1) Authorization header, 2) Cookie. PHP's native
        // session is not a source : it only opens on the browser routes, and no
        // route ever wrote a token into it.
        // The Authorization scheme is matched case-insensitively per RFC 6750 §2.1
        // via oihana\http\helpers\auth\getBearerToken().
        $cookies    = $request->getCookieParams() ;
        $token      = getBearerToken( $request ) ;
        $fromCookie = false ;

        if( $token === null && !empty( $cookies[ ZitadelCookie::ACCESS_TOKEN ] ) )
        {
            $token      = $cookies[ ZitadelCookie::ACCESS_TOKEN ] ;
            $fromCookie = true ;
        }

        if( !$token )
        {
            return $this->fail
            (
                $request ,
                new Response() ,
                401 ,
                'Missing or invalid authorization header' ,
                [ Output::REASON => ApiReason::SESSION_EXPIRED ]
            ) ;
        }

        // Decode JWT
        if( !$this->fetcher )
        {
            return $this->fail( $request , new Response() , HttpStatusCode::INTERNAL_SERVER_ERROR , 'JWKS key fetcher not available' ) ;
        }

        // 🚨 A token that could not be checked is not a token that was turned down :
        // the identity provider not answering says nothing of the session, and a
        // `401` here would sign every account out of an outage their tokens survive.
        try
        {
            $decoded = $this->decodeToken( $token ) ;

            // If token expired and came from cookie, attempt refresh
            if( $decoded === null && $fromCookie )
            {
                $refreshToken = $cookies[ ZitadelCookie::REFRESH_TOKEN ] ?? null ;

                if( $refreshToken )
                {
                    $this->oldAccessToken = $token ;
                    $decoded = $this->refreshAndDecode( $refreshToken ) ;
                }
            }
        }
        catch( AuthenticationUnavailableException $unavailable )
        {
            return $this->unavailable( $request , $unavailable ) ;
        }

        if( $decoded === null )
        {
            return $this->fail
            (
                $request ,
                new Response() ,
                401 ,
                'Invalid or expired token' ,
                [ Output::REASON => ApiReason::SESSION_EXPIRED ]
            ) ;
        }

        // Verify issuer
        $tokenIssuer = $decoded->iss ?? '' ;

        if( $tokenIssuer !== $this->expectedIssuer )
        {
            $this->logger?->warning( "JWT issuer mismatch: expected $this->expectedIssuer, got $tokenIssuer" ) ;
            return $this->fail
            (
                $request ,
                new Response() ,
                401 ,
                'Invalid token issuer' ,
                [ Output::REASON => ApiReason::SESSION_EXPIRED ]
            ) ;
        }

        // Verify audience (Zitadel uses the Project ID as audience)
        $tokenAud = $decoded->aud ?? [] ;

        if( !empty( $this->expectedAudience ) )
        {
            $audiences = is_array( $tokenAud ) ? $tokenAud : [ $tokenAud ] ;

            if( !in_array( $this->expectedAudience , $audiences , true ) )
            {
                $this->logger?->warning( "JWT audience mismatch: expected $this->expectedAudience" ) ;
                return $this->fail
                (
                    $request ,
                    new Response() ,
                    401 ,
                    'Invalid token audience' ,
                    [ Output::REASON => ApiReason::SESSION_EXPIRED ]
                ) ;
            }
        }

        // Validate optional X-Id-Token header (NextJS-server wrapper
        // forwards the Zitadel id_token to enable sid capture and the
        // sid-match discriminator inside `lazyCreateSession`). Fail-open :
        // when the header is absent or the validator is not configured,
        // the middleware continues with the legacy access-token-only
        // flow. When the header is present but invalid, the request is
        // short-circuited with 401 `id_token_invalid` as an
        // anti-tampering guard.
        //
        // 🚨 An id_token that could not be checked — the signing keys out of
        // reach — is not an invalid one : it is answered as the access token
        // is, `503 authentication_unavailable`. The exception that says so
        // extends the other, hence caught first.
        if( $this->idTokenValidator !== null )
        {
            $idTokenHeader = $request->getHeaderLine( ApiHeader::X_ID_TOKEN ) ;

            if( $idTokenHeader !== '' )
            {
                $idTokenSub = is_string( $decoded->sub ?? null ) ? $decoded->sub : '' ;

                try
                {
                    $idTokenClaims = $this->idTokenValidator->validate( $idTokenHeader , $idTokenSub ) ;
                    $request = $request->withAttribute( self::ATTR_ID_TOKEN_CLAIMS , $idTokenClaims ) ;
                }
                catch( IdTokenUnverifiableException $e )
                {
                    $this->logger?->error( "X-Id-Token could not be verified: {$e->getMessage()}" ) ;

                    return $this->unavailable( $request , new AuthenticationUnavailableException( $e ) ) ;
                }
                catch( IdTokenValidationException $e )
                {
                    $this->logger?->warning( "X-Id-Token rejected: {$e->getMessage()}" ) ;
                    return $this->fail
                    (
                        $request ,
                        new Response() ,
                        401 ,
                        'Invalid id_token' ,
                        [ Output::REASON => ApiReason::ID_TOKEN_INVALID ]
                    ) ;
                }
            }
        }

        // Resolve authentication type: PKCE (user) or M2M (Service Account)
        $sub      = is_string( $decoded->sub ?? null ) ? $decoded->sub : null ;
        $authType = null ;

        // Service Account M2M authentication (Zitadel Machine User
        // pattern). Subject namespacing : when a service is matched,
        // the `$sub` is rewritten as `service:{_key}` so downstream
        // Casbin tuples are partitioned from raw user identifiers — a
        // security load-bearing invariant since a leaked human token
        // must never match a Service Account's RBAC bundle and
        // vice-versa.
        if( $sub && $this->servicesModel )
        {
            $service = $this->resolveService( $sub ) ;

            if( $service )
            {
                $authType = self::AUTH_TYPE_M2M ;

                $this->recordServiceCall( $service ) ;

                // 🚨 Every check of a service refuses what it cannot verify : an
                // unknown client address, an unreadable expiration date, an owner
                // account that cannot be read. The status comes with the refusal,
                // never guessed from its message.
                $refusal = $this->validateM2MService( $service , $request ) ;

                if( $refusal !== null )
                {
                    [ $code , $reason , $message ] = $refusal ;
                    $this->logM2MRefusal( $service , $reason , $request ) ;
                    return $this->fail( $request , new Response() , $code , $message , [ Output::REASON => $reason ] ) ;
                }

                $ownerKey = $service->owner ?? null ;

                if( is_string( $ownerKey ) && $ownerKey !== '' )
                {
                    try
                    {
                        $ownerDisabled = $this->isOwnerAccountDisabled( $ownerKey ) ;
                    }
                    catch( AuthenticationUnavailableException $unavailable )
                    {
                        $this->logM2MRefusal( $service , ApiReason::AUTHENTICATION_UNAVAILABLE , $request ) ;
                        return $this->unavailable( $request , $unavailable ) ;
                    }

                    if( $ownerDisabled )
                    {
                        $this->logM2MRefusal( $service , ApiReason::ACCOUNT_DISABLED , $request ) ;
                        return $this->fail
                        (
                            $request ,
                            new Response() ,
                            HttpStatusCode::UNAUTHORIZED ,
                            sprintf( 'Service "%s" owner account is no longer active' , $service->name ?? $ownerKey ) ,
                            [ Output::REASON => ApiReason::ACCOUNT_DISABLED ]
                        ) ;
                    }
                }

                $this->updateLastUsedAtService( $service , $request ) ;

                // Namespace the Casbin subject so Service Account tuples
                // never collide with raw user identifiers.
                $serviceKey = $service->_key ?? null ;

                if( is_string( $serviceKey ) && $serviceKey !== '' )
                {
                    $sub = CasbinSubject::SERVICE_PREFIX . $serviceKey ;
                }
            }
        }

        if( $authType === null )
        {
            $authType = self::AUTH_TYPE_PKCE ;
        }

        // Validate session in ArangoDB (PKCE only — M2M has no sessions)
        $sessionKey = null ;

        if( $authType === self::AUTH_TYPE_PKCE && $this->sessionsModel )
        {
            // Bulk-revocation cutoff : any access token issued before
            // the user's `tokensInvalidBefore` is rejected, even when
            // the local session row is still `active=true` (Option B
            // self-service trade-off — the originating session is
            // excluded from the Arango soft-delete but blocked here).
            $iatClaim = $decoded->iat ?? null ;

            if( $this->isTokenInvalidatedByCutoff( is_int( $iatClaim ) ? $iatClaim : null , $sub ) )
            {
                return $this->fail
                (
                    $request ,
                    new Response() ,
                    401 ,
                    'Token invalidated by bulk revocation cutoff' ,
                    [ Output::REASON => ApiReason::TOKENS_REVOKED ]
                ) ;
            }

            $tokenHash  = hash( HashAlgorithm::SHA256 , $token ) ;
            $validation = $this->validateSession( $tokenHash , $sub ) ;

            if( !$validation[ self::VALID ] )
            {
                // Lazy session creation: external clients (e.g. NextJS) that
                // perform PKCE directly against Zitadel never hit the PHP
                // /callback, so the session is created on their first Bearer
                // call. The JWT has already been validated upstream
                // (signature + iss + aud + exp), so accepting this token as
                // a session bootstrap is safe.
                //
                // Guardrail: only bootstrap when the session row does NOT
                // exist. A row in active=false is an explicit revocation
                // signal (admin or self DELETE /sessions/{id}) and must
                // stick — otherwise createSession would insert a fresh
                // active row for the same device tuple and silently
                // resurrect the killed session.
                if( $validation[ self::SESSION_FOUND ] )
                {
                    return $this->fail
                    (
                        $request ,
                        new Response() ,
                        401 ,
                        'Session not found or revoked' ,
                        [ Output::REASON => $validation[ self::REASON ] ?? ApiReason::SESSION_EXPIRED ]
                    ) ;
                }

                if( !$this->lazyCreateSession( $tokenHash , $token , $decoded , $request ) )
                {
                    return $this->fail
                    (
                        $request ,
                        new Response() ,
                        401 ,
                        'Session not found or revoked' ,
                        [ Output::REASON => $validation[ self::REASON ] ?? ApiReason::SESSION_EXPIRED ]
                    ) ;
                }

                // Re-read the session row freshly inserted by lazyCreateSession
                // so the downstream attribute carries its `_key`.
                $validation = $this->validateSession( $tokenHash , $sub ) ;
            }

            $sessionKey = $validation[ self::SESSION_KEY ] ?? null ;

            // Auto-repair: if the validated row is missing its Schema.org
            // `id` (legacy row created before the sid-capture wiring
            // shipped), backfill the Zitadel `sid` from the id_token
            // claims attached to the request. Fire-and-forget : storage
            // errors are logged but never block the request.
            $this->backfillSessionIdFromIdToken( $sessionKey , $validation , $request ) ;
        }

        $this->caller?->identify( is_string( $sub ) ? $sub : null ) ;

        // Store claims in request attributes
        $request = $request
            ->withAttribute( self::ATTR_JWT         , $decoded )
            ->withAttribute( RequestAttribute::USER_ID , $sub )
            ->withAttribute( self::ATTR_AUTH_TYPE   , $authType )
            ->withAttribute( self::ATTR_SESSION_KEY , $sessionKey ) ;

        // Delegate to the next handler
        $response = $handler->handle( $request ) ;

        // Inject refreshed cookies into the response
        foreach( $this->refreshedCookies as $cookie )
        {
            $response = $response->withAddedHeader( HttpHeader::SET_COOKIE , $cookie ) ;
        }

        return $response ;
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Auto-repair helper : when a validated session row is missing
     * its Schema.org `id` (the Zitadel `sid` mirror), backfill the
     * value from the id_token claims attached to the request.
     *
     * Transparent migration for rows created before the sid-capture
     * wiring shipped, no manual script needed. Fire-and-forget :
     * storage errors are logged but never block the request.
     *
     * No-op when any of these is true :
     * - the session has no Arango `_key` (defensive guard) ;
     * - `validation[ self::SESSION_ID ]` already carries a non-empty
     *   string (row up to date) ;
     * - the request has no `ATTR_ID_TOKEN_CLAIMS` attribute (M2M,
     *   legacy callers) ;
     * - the id_token does not carry a `sid` claim.
     *
     * Lives in the middleware (rather than in the
     * {@see SessionCreatorTrait}) because it operates on rows that
     * `validateSession()` has just observed, whereas the trait owns
     * the lazy bootstrap insert path which already captures the sid
     * at INSERT time.
     *
     * @param string|null $sessionKey The Arango `_key` of the validated
     *                                session row.
     * @param array       $validation The {@see validateSession()} result
     *                                array, whose {@see self::SESSION_ID}
     *                                key reports the current `session.id`
     *                                value.
     * @param Request     $request    The incoming request, source of the
     *                                {@see self::ATTR_ID_TOKEN_CLAIMS}
     *                                attribute.
     *
     * @return void
     */
    private function backfillSessionIdFromIdToken
    (
        ?string $sessionKey ,
        array   $validation ,
        Request $request
    )
    :void
    {
        if( $sessionKey === null || $sessionKey === '' || !$this->sessionsModel )
        {
            return ;
        }

        $currentId = $validation[ self::SESSION_ID ] ?? null ;

        if( is_string( $currentId ) && $currentId !== '' )
        {
            return ;
        }

        $claims = $request->getAttribute( self::ATTR_ID_TOKEN_CLAIMS ) ;
        $sid    = extractSidFromClaims( $claims ) ;

        if( $sid === null )
        {
            return ;
        }

        try
        {
            $this->sessionsModel->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $sessionKey ,
                Arango::DOC   => [ Schema::ID => $sid ] ,
            ]) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Failed to backfill session.id for sessionKey=$sessionKey: {$e->getMessage()}" ) ;
        }
    }

    /**
     * Decode and validate a JWT token using JWKS keys.
     *
     * This method attempts to decode the token using cached JWKS keys. If the
     * signature validation fails (e.g. due to key rotation), it retries once
     * with freshly fetched keys.
     *
     * 🚨 **Two answers, and they are not the same.** `null` says the token was
     * checked and turned down — expired, malformed, signed by nobody we know.
     * The exception says it could not be checked at all, the keys being out of
     * reach : nothing is known of it, and the caller must not treat it as refused.
     *
     * 🔑 The keys are read **outside** the `try` that decodes, and the keys of a
     * rotation inside a `catch` : what {@see self::signingKeys()} raises is never
     * caught by the clauses that turn a bad token into `null`.
     *
     * @param string $token The JWT token to decode
     *
     * @return object|null The decoded JWT claims as an object, or null when the token is turned down
     *
     * @throws AuthenticationUnavailableException When the signing keys cannot be read.
     */
    private function decodeToken( string $token ) :?object
    {
        $keys = $this->signingKeys() ;

        try
        {
            return JWT::decode( $token , $keys ) ;
        }
        catch( SignatureInvalidException )
        {
            // Key rotation: retry with refreshed keys
            $keys = $this->signingKeys( refreshed : true ) ;

            try
            {
                return JWT::decode( $token , $keys ) ;
            }
            catch( Throwable $e )
            {
                $this->logger?->warning( "JWT decode failed after key refresh: " . $e->getMessage() ) ;
                return null ;
            }
        }
        catch( ExpiredException )
        {
            // Token expired — caller may attempt refresh
            return null ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "JWT decode failed: " . $e->getMessage() ) ;
            return null ;
        }
    }

    /**
     * Creates a session on the fly for a valid JWT whose tokenHash is unknown.
     *
     * External clients (e.g. a NextJS app) that run the PKCE flow directly
     * against Zitadel never hit the PHP /callback and so never populate the
     * ArangoDB sessions collection. On their first authenticated Bearer call,
     * the `validateSession()` lookup misses and this helper bootstraps the
     * session using the already-validated JWT claims.
     *
     * Success is confirmed by re-running `validateSession()` after the insert:
     * if the session doc is not readable back, the request is refused.
     *
     * @param string  $tokenHash SHA-256 hash of the access token (Arango key).
     * @param string  $token     The raw JWT access token.
     * @param object  $decoded   Decoded JWT claims (must contain `sub`).
     * @param Request $request   Incoming request (for client IP + User-Agent).
     *
     * @return bool True when a valid session now exists for this tokenHash.
     */
    private function lazyCreateSession( string $tokenHash , string $token , object $decoded , Request $request ) :bool
    {
        if( !$this->sessionsModel )
        {
            return false ;
        }

        $sub      = is_string( $decoded->sub       ?? null ) ? $decoded->sub       : null ;
        $clientId = is_string( $decoded->client_id ?? null ) ? $decoded->client_id : null ;

        if( !$clientId )
        {
            $clientId = is_string( $decoded->azp ?? null ) ? $decoded->azp : null ;
        }

        if( !$sub )
        {
            return false ;
        }

        // Discriminate "human worth provisioning lazily" from "stale Service Account whose Arango row has been deleted".
        //
        // An OIDC application (login PHP, NextJS direct, mobile, partner) is known to OAuthClientResolver via
        // the auto-seeded `oauth_clients` collection.
        //
        // A Service Account M2M token, by contrast, carries the User Key id (not an OIDC app id)
        // in `client_id` ; the Zitadel Management API's findApplicationByClientId never matches it,
        // so resolve() returns null.
        //
        // Without this gate, a token whose service row has just been deleted would be lazy-provisioned a PKCE session
        // and continue to authenticate, only to be denied at the Authorized middleware
        // (yielding a misleading 403 instead of a clean 401).
        //
        // The gate is no-op when the resolver is not wired (legacy deployments) so existing flows stay unchanged.
        // When it IS wired, an unresolved client_id is refused with a logged warning ;
        // the middleware then falls through to the standard 401 SESSION_EXPIRED branch.
        if( $this->oauthClientResolver !== null )
        {
            if( $clientId === null || $this->oauthClientResolver->resolve( $clientId ) === null )
            {
                $this->logger?->warning
                (
                    'lazyCreateSession refused: client_id '
                    . ( $clientId ?? 'null' )
                    . ' is not a known OIDC application '
                    . '(possibly a stale Service Account M2M token whose Arango row was deleted).'
                ) ;
                return false ;
            }
        }

        // Silent refresh post-revoke guard. When the request carries
        // a validated id_token, look up the `sid` claim in the
        // sessions collection. If a row matches and is revoked
        // (`active = false`), the incoming access token is a silent
        // refresh continuation of an already-killed session and we
        // refuse to bootstrap a fresh row behind the revocation's
        // back. The `sid` is sticky across Zitadel silent refreshes,
        // so this is the deterministic discriminator.
        //
        // Defense-in-depth net: the Zitadel revoke propagation
        // (`DELETE /v2/sessions/{sid}`) cuts the refresh chain at
        // the source, but this guard catches the residual case
        // where the propagation timed out, errored, or Zitadel kept
        // the refresh token usable past the session termination.
        //
        // Fail-open when no id_token is attached (M2M, legacy
        // callers) or when the `sid` is unknown to the API (fresh
        // PKCE re-login, the user has authenticated anew so the new
        // session is legitimate). Other complementary mechanisms
        // continue to apply (`tokensInvalidBefore` cutoff,
        // `sessionFound` revocation check, `user.status` gate inside
        // SessionCreatorTrait).
        $idTokenClaims = $request->getAttribute( self::ATTR_ID_TOKEN_CLAIMS ) ;

        if( $this->isSidRevoked( $idTokenClaims ) )
        {
            $this->logger?->warning
            (
                "lazyCreateSession refused: id_token sid=" . ( extractSidFromClaims( $idTokenClaims ) ?? 'null' )
                . " matches a revoked session row "
                . "(sub=$sub, clientId=" . ( $clientId ?? 'null' )
                . ") — silent refresh post-revoke."
            ) ;
            return false ;
        }

        $userKey = $this->createSession( $request , $token , $sub , $clientId , $idTokenClaims , ClientIp::from( $request ) ) ;

        if( $userKey !== null )
        {
            $this->recordSuccessfulLogin( $userKey ) ;
            $this->accountPhotos?->refresh( $userKey ) ;
        }

        return $this->validateSession( $tokenHash , $sub )[ self::VALID ] ;
    }

    /**
     * Attempt to refresh the access token using a refresh token.
     *
     * Calls the Zitadel token endpoint with `grant_type=refresh_token`,
     * decodes the new access token, and stores the new cookies for injection
     * into the response.
     *
     * 🚨 **A provider that does not answer is not a renewal it refused.** A `4xx`
     * is its answer — the refresh token is revoked, expired, unknown — and the
     * session is over : `null`. No connection, a timeout or a `5xx` say nothing
     * of the refresh token : the exception is raised, and the caller keeps the
     * session.
     *
     * @param string  $refreshToken The refresh token from the cookie
     *
     * @return object|null The decoded JWT claims from the new access token, or null when the renewal is turned down
     *
     * @throws AuthenticationUnavailableException When the token endpoint cannot be reached, or the new token cannot be checked.
     */
    private function refreshAndDecode( string $refreshToken ) :?object
    {
        if( empty( $this->clientId ) || empty( $this->expectedIssuer ) )
        {
            return null ;
        }

        try
        {
            $client   = $this->tokenClient ?? new Client([ GuzzleOption::TIMEOUT => 10 ]) ;
            $response = $client->post( $this->expectedIssuer . ZitadelEndpoint::TOKEN ,
            [
                GuzzleOption::FORM_PARAMS =>
                [
                    OAuth2Parameter::GRANT_TYPE    => OAuth2GrantType::REFRESH_TOKEN ,
                    OAuth2Parameter::CLIENT_ID     => $this->clientId ,
                    OAuth2Parameter::REFRESH_TOKEN => $refreshToken ,
                ]
            ]) ;

            $data = json_decode( $response->getBody()->getContents() , true ) ;

            $newAccessToken  = $data[ TokenResponseField::ACCESS_TOKEN  ] ?? null ;
            $newRefreshToken = $data[ TokenResponseField::REFRESH_TOKEN ] ?? null ;
            $expiresIn       = $data[ TokenResponseField::EXPIRES_IN    ] ?? 43200 ;

            if( !$newAccessToken )
            {
                return null ;
            }

            // Decode the new access token
            $decoded = $this->decodeToken( $newAccessToken ) ;

            if( $decoded === null )
            {
                return null ;
            }

            // Same decoupling as in CallbackController : the refresh-token cookie
            // lifetime is aligned with `[sessions].duration` (30 days by default)
            // rather than derived from the access-token lifetime. See the comment
            // in CallbackController for the full rationale around Phase 2.8 of
            // the admin force-logout chantier (AT lifetime drop to 15 min).
            //
            // The cookie attributes (Domain, Secure, SameSite, Priority, Partitioned, ...)
            // are pre-computed at boot by the DI factory through
            // `oihana\api\helpers\cookies\buildAuthCookieOptions()`. Same baseline as
            // CallbackController so the live cookies are overwritten cleanly.
            $this->refreshedCookies[] = buildSetCookieHeader( ZitadelCookie::ACCESS_TOKEN  , $newAccessToken  , $expiresIn             , $this->cookieOptions ) ;
            $this->refreshedCookies[] = buildSetCookieHeader( ZitadelCookie::REFRESH_TOKEN , $newRefreshToken , $this->sessionDuration , $this->cookieOptions ) ;

            // Update session: new tokenHash + extend expiresAt
            $this->updateSessionOnRefresh( $this->oldAccessToken , $newAccessToken ) ;

            $this->logger?->info( "JWT access token refreshed for sub: " . ( $decoded->sub ?? 'unknown' ) ) ;

            return $decoded ;
        }
        catch( AuthenticationUnavailableException $unavailable )
        {
            // The new token could not be checked : not a refusal either.
            throw $unavailable ;
        }
        catch( ConnectException | ServerException $e )
        {
            $this->logger?->error( "Token refresh could not reach the identity provider: " . $e->getMessage() ) ;

            throw new AuthenticationUnavailableException( $e ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Token refresh failed: " . $e->getMessage() ) ;
            return null ;
        }
    }

    /**
     * Initializes how many seconds a client is told to wait when its token could
     * not be verified, from the `$init` array.
     *
     * A value that is not a positive integer leaves the built-in default : a delay
     * of zero would have a client hammer an identity provider that is down.
     *
     * @param array<array-key,mixed> $init The initialization array.
     *
     * @return static
     */
    protected function initializeUnavailableRetryAfter( array $init ) :static
    {
        $delay = $init[ self::UNAVAILABLE_RETRY_AFTER ] ?? null ;

        $this->unavailableRetryAfter = is_int( $delay ) && $delay > 0 ? $delay : self::DEFAULT_UNAVAILABLE_RETRY_AFTER ;

        return $this ;
    }

    /**
     * The public keys a token is verified with, or the reason nothing can be verified.
     *
     * 🚨 **An empty key set is not a key set.** The fetcher answers `[]` when the
     * keys are neither cached nor reachable, and decoding against it raises an
     * error the token has nothing to do with — which used to be read as a token
     * turned down. No key, or a key set that cannot be read, is said here for
     * what it is.
     *
     * @param bool $refreshed Whether the cached keys are dropped and fetched again — the retry of a key rotation.
     *
     * @return array<string,Key> The parsed key set, by key id — never empty.
     *
     * @throws AuthenticationUnavailableException When the keys cannot be read.
     */
    private function signingKeys( bool $refreshed = false ) :array
    {
        try
        {
            $keys = $refreshed ? $this->fetcher?->refreshKeys() : $this->fetcher?->getKeys() ;
        }
        catch( Throwable $e )
        {
            $this->logger?->error( "The signing keys could not be read: " . $e->getMessage() ) ;

            throw new AuthenticationUnavailableException( $e ) ;
        }

        $signing = [] ;

        foreach( is_array( $keys ) ? $keys : [] as $id => $key )
        {
            if( $key instanceof Key )
            {
                $signing[ (string) $id ] = $key ;
            }
        }

        if( $signing === [] )
        {
            throw new AuthenticationUnavailableException() ;
        }

        return $signing ;
    }

    /**
     * Answers a request whose token could not be verified : `503`, the reason
     * {@see ApiReason::AUTHENTICATION_UNAVAILABLE}, and a `Retry-After`.
     *
     * 🔑 The sentence is the fixed one of the exception : what stopped the check
     * is in the logs, never in the answer.
     *
     * @param Request                            $request     The incoming request.
     * @param AuthenticationUnavailableException $unavailable What was raised.
     *
     * @return ResponseInterface
     */
    private function unavailable( Request $request , AuthenticationUnavailableException $unavailable ) :ResponseInterface
    {
        $failed = $this->fail
        (
            $request ,
            new Response() ,
            HttpStatusCode::SERVICE_UNAVAILABLE ,
            $unavailable->getMessage() ,
            [ Output::REASON => ApiReason::AUTHENTICATION_UNAVAILABLE ]
        ) ;

        return ( $failed ?? new Response( HttpStatusCode::SERVICE_UNAVAILABLE ) )
            ->withHeader( HttpHeader::RETRY_AFTER , (string) $this->unavailableRetryAfter ) ;
    }

    /**
     * Validates that an active session exists for the given token hash.
     *
     * Returns a tuple `[valid, reason]` so the caller can build a
     * discriminating 401 body when the session is missing or revoked.
     * The `reason` is one of {@see ApiReason::SESSION_EXPIRED} or
     * {@see ApiReason::ACCOUNT_DISABLED}.
     *
     * What tells them apart is the account as it is now, read through the
     * `sub` claim ({@see self::isAccountDisabled()}) : a status other than
     * active, or an account that is gone, answers `account_disabled`,
     * whether the session was found or not. The reason written on the
     * session when it was revoked does not count : it tells the past, and
     * an account disabled then activated again would still be told that it
     * is disabled.
     *
     * @param string      $tokenHash The SHA-256 hash of the access token.
     * @param string|null $sub       The JWT `sub` claim (Zitadel user identifier).
     *                               Used to look up `user.status` as a fallback
     *                               discriminator when the session row alone is
     *                               inconclusive.
     *
     * @return array{
     *     valid: bool ,
     *     reason: ?string ,
     *     sessionKey: ?string ,
     *     sessionId: ?string ,
     *     sessionFound: bool
     * } The keys are exposed as class constants (self::VALID, self::REASON,
     *   self::SESSION_KEY, self::SESSION_ID, self::SESSION_FOUND) so callers
     *   can read the result without magic strings.
     */
    private function validateSession( string $tokenHash , ?string $sub = null ) :array
    {
        try
        {
            $session = $this->sessionsModel->get
            ([
                Arango::KEY   => Session::TOKEN_HASH ,
                Arango::VALUE => $tokenHash
            ]) ;

            if( !$session )
            {
                $reason = $this->isAccountDisabled( $sub ) ? ApiReason::ACCOUNT_DISABLED : ApiReason::SESSION_EXPIRED ;

                return
                [
                    self::VALID         => false ,
                    self::REASON        => $reason ,
                    self::SESSION_KEY   => null ,
                    self::SESSION_ID    => null ,
                    self::SESSION_FOUND => false ,
                ] ;
            }

            if( $session->active ?? false )
            {
                return
                [
                    self::VALID         => true ,
                    self::REASON        => null ,
                    self::SESSION_KEY   => $session->_key ?? null ,
                    self::SESSION_ID    => is_string( $session->id ?? null ) ? $session->id : null ,
                    self::SESSION_FOUND => true ,
                ] ;
            }

            // Session revoked.
            return
            [
                self::VALID         => false ,
                self::REASON        => $this->isAccountDisabled( $sub ) ? ApiReason::ACCOUNT_DISABLED : ApiReason::SESSION_EXPIRED ,
                self::SESSION_KEY   => null ,
                self::SESSION_ID    => null ,
                self::SESSION_FOUND => true ,
            ] ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Session validation failed: " . $e->getMessage() ) ;

            // Fail open: if ArangoDB is down, don't block all requests.
            return
            [
                self::VALID         => true ,
                self::REASON        => null ,
                self::SESSION_KEY   => null ,
                self::SESSION_ID    => null ,
                self::SESSION_FOUND => false ,
            ] ;
        }
    }

    /**
     * Reports whether the access token must be rejected because its
     * `iat` claim falls before the user's `tokensInvalidBefore`
     * cutoff (Phase 2.4b bulk revocation stamping flow).
     *
     * Loads the user pointed by the JWT `sub` claim through the
     * `usersModel`, reads `tokensInvalidBefore`, compares the JWT
     * `iat` against it. Returns `false` whenever a comparison cannot
     * be made cleanly (missing claim, missing user model, missing
     * row, cutoff unset, lookup throws) so the middleware never
     * over-blocks on a storage hiccup — the principle of least
     * disruption, same fail-open spirit as {@see validateSession()}.
     *
     * The vendor declares `tokensInvalidBefore` as `int|null|string`
     * to allow a future migration to ISO 8601. Today the cutoff is
     * stamped as epoch seconds (Phase 2.3 `revokeAllUserTokens`),
     * and the comparison is a direct integer compare. Cast via
     * `(int)` so integer-shaped strings also coerce correctly ; an
     * ISO 8601 cutoff would silently degrade (every `(int)"2026..."`
     * yields `2026`, which would mostly hit the `iat < cutoff`
     * branch and over-block traffic). A future ISO support will
     * branch on `is_int($cutoff) ? $cutoff : strtotime($cutoff)`.
     *
     * @param int|null    $iat The JWT `iat` claim (epoch seconds).
     * @param string|null $sub The JWT `sub` claim (Zitadel user identifier).
     *
     * @return bool True when the token was issued before the cutoff of its user.
     */
    private function isTokenInvalidatedByCutoff( ?int $iat , ?string $sub ) :bool
    {
        if( $iat === null || $sub === null || $sub === '' || !$this->usersModel )
        {
            return false ;
        }

        try
        {
            // tokensInvalidBefore lives behind Skin::INTERNAL on the users
            // model so it never leaks into UI responses ; the middleware is
            // the only legitimate reader, hence the explicit skin override.
            $user = $this->usersModel->get
            ([
                Arango::KEY   => Schema::IDENTIFIER ,
                Arango::VALUE => $sub ,
                Arango::SKIN  => Skin::INTERNAL ,
            ]) ;

            if( !$user )
            {
                return false ;
            }

            $cutoff = $user->tokensInvalidBefore ?? null ;

            if( is_int( $cutoff ) )
            {
                return $iat < $cutoff ;
            }

            // Vendor type allows `string` for a future ISO 8601 migration ;
            // until then the trait stamps an int, but Arango hydration can
            // surface integer-shaped strings ("1000") on some paths.
            // Anything else (null, non-numeric, false-positives) falls
            // through to fail-open — better than over-blocking on a
            // coercion ambiguity.
            if( is_string( $cutoff ) && ctype_digit( $cutoff ) )
            {
                return $iat < (int) $cutoff ;
            }

            return false ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "tokensInvalidBefore lookup failed for sub $sub: " . $e->getMessage() ) ;
            return false ;
        }
    }

    /**
     * Looks up the user pointed by the JWT `sub` claim and reports
     * whether the account is currently in a non-active state.
     *
     * Treats the following as "disabled" for the purpose of the 401
     * `account_disabled` discriminator:
     * - `user.status` differs from {@see UserStatus::ACTIVE}
     *   (`disabled`, `suspended`, `archived`, …),
     * - the user row has been deleted (cascade after admin DELETE).
     *
     * Returns `false` when the lookup is unavailable or fails so the
     * caller naturally degrades to `session_expired` rather than
     * over-reporting `account_disabled`.
     *
     * @param string|null $sub The JWT `sub` claim.
     *
     * @return bool True when the account is no longer active, or is gone.
     */
    private function isAccountDisabled( ?string $sub ) :bool
    {
        if( $sub === null || !$this->usersModel )
        {
            return false ;
        }

        try
        {
            $user = $this->usersModel->get
            ([
                Arango::KEY          => Schema::IDENTIFIER ,
                Arango::QUERY_FIELDS => self::ACCOUNT_STATUS_FIELDS ,
                Arango::VALUE        => $sub ,
            ]) ;

            if( !$user )
            {
                return true ;
            }

            return ( $user->status ?? null ) !== UserStatus::ACTIVE ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Account-status fallback lookup failed for sub $sub: " . $e->getMessage() ) ;
            return false ;
        }
    }

    /**
     * Checks whether the user identified by `_key` is currently in a
     * non-active state.
     *
     * Mirror of {@see isAccountDisabled} for the M2M flow : a service
     * carries its owner as a string `_key`, not the Zitadel `sub`, so the
     * lookup is keyed differently. Treats the same states as disabled
     * (status !== `active` or vertex missing), by the rule the lists of
     * services tell : {@see serviceOwnerStatus()}.
     *
     * 🚨 Fails closed : an owner that cannot be read — the users model
     * missing, or its lookup throwing — raises
     * {@see AuthenticationUnavailableException}, answered `503`, instead
     * of being taken for an active account.
     *
     * @param string $ownerKey The owner's Arango `_key`.
     *
     * @return bool `true` when the owner account is disabled or missing.
     *
     * @throws AuthenticationUnavailableException When the owner account cannot be read.
     */
    private function isOwnerAccountDisabled( string $ownerKey ) :bool
    {
        if( !$this->usersModel )
        {
            $this->logger?->error( "Owner status of $ownerKey cannot be read : no users model" ) ;
            throw new AuthenticationUnavailableException() ;
        }

        try
        {
            $user = $this->usersModel->get
            ([
                Arango::KEY          => Schema::_KEY ,
                Arango::QUERY_FIELDS => self::ACCOUNT_STATUS_FIELDS ,
                Arango::VALUE        => $ownerKey ,
            ]) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->error( "Owner status lookup failed for owner $ownerKey: " . $e->getMessage() ) ;
            throw new AuthenticationUnavailableException( $e ) ;
        }

        return serviceOwnerStatus( is_object( $user ) ? $user : null ) !== ServiceOwnerStatus::ACTIVE ;
    }

    /**
     * Updates the session after a token refresh: new tokenHash + extended expiresAt.
     *
     * @param string|null $oldAccessToken The old (expired) access token.
     * @param string|null $newAccessToken The new access token.
     *
     * @return void
     */
    private function updateSessionOnRefresh( ?string $oldAccessToken , ?string $newAccessToken ) :void
    {
        if( !$this->sessionsModel || !$oldAccessToken || !$newAccessToken )
        {
            return ;
        }

        try
        {
            $oldHash = hash( HashAlgorithm::SHA256 , $oldAccessToken ) ;
            $session = $this->sessionsModel->get([ Arango::KEY => Session::TOKEN_HASH , Arango::VALUE => $oldHash ]) ;

            if( !$session || !( $session->active ?? false ) )
            {
                return ;
            }

            $newHash   = hash( HashAlgorithm::SHA256 , $newAccessToken ) ;
            $now       = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
            $expiresAt = gmdate( Iso8601Format::DATE_TIME_ZULU , time() + $this->sessionDuration ) ;

            $this->sessionsModel->update
            ([
                Arango::KEY   => Schema::_KEY ,
                Arango::VALUE => $session->_key ,
                Arango::DOC   =>
                [
                    Session::TOKEN_HASH => $newHash ,
                    Session::EXPIRES_AT => $expiresAt ,
                    Schema::MODIFIED    => $now ,
                ] ,
            ]) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->warning( "Session refresh update failed: " . $e->getMessage() ) ;
        }
    }

    /**
     * Tells the log of the service accounts which service calls : the token is
     * verified, and its service found — whether it is then accepted or refused.
     *
     * @param object $service The service document.
     *
     * @return void
     */
    private function recordServiceCall( object $service ) :void
    {
        $key  = $service->_key ?? null ;
        $name = $service->name ?? null ;

        if( is_string( $key ) && $key !== Char::EMPTY )
        {
            $this->serviceCall?->identify( $key , is_string( $name ) ? $name : null ) ;
        }
    }

    /**
     * Resolves a service (Zitadel Machine User) by its identifier
     * (= the Machine User's `userId`, which is the `sub` claim of
     * the JWT it issues).
     *
     * Returns null when the JWT does not match any service — the
     * caller falls back to PKCE in that case.
     *
     * @param string $identifier The JWT sub claim to look up.
     *
     * @return object|null The service document or null if not found.
     */
    private function resolveService( string $identifier ) :?object
    {
        try
        {
            return $this->servicesModel?->get
            ([
                Arango::KEY   => Schema::IDENTIFIER ,
                Arango::VALUE => $identifier
            ]) ;
        }
        catch( Throwable )
        {
            return null ;
        }
    }

    /**
     * Indicates whether a client address matches the `allowedIPs` of a service.
     *
     * 🚨 Fails closed : an unknown client address, or `allowedIPs` that is not a
     * list, matches nothing. An entry that is not a string is skipped : it
     * allows nothing. The entries are `fnmatch()` patterns (`192.0.2.*`).
     *
     * @param mixed       $allowedIPs The non-empty `allowedIPs` field of the service.
     * @param string|null $clientIp   The resolved client address, `null` when unknown.
     *
     * @return bool `true` when the address matches one of the patterns.
     */
    private function isClientIpAllowed( mixed $allowedIPs , ?string $clientIp ) :bool
    {
        if( $clientIp === null || !is_array( $allowedIPs ) )
        {
            return false ;
        }

        return array_any
        (
            $allowedIPs ,
            fn( mixed $pattern ) :bool => is_string( $pattern ) && $pattern !== '' && fnmatch( $pattern , $clientIp )
        ) ;
    }

    /**
     * Writes one warning line for a refused M2M call : the reason, the
     * service and the client address.
     *
     * @param object  $service The service document.
     * @param string  $reason  The {@see ApiReason} code of the refusal.
     * @param Request $request The current request (for the client address).
     *
     * @return void
     */
    private function logM2MRefusal( object $service , string $reason , Request $request ) :void
    {
        $name = $service->name ?? null ;
        $key  = $service->_key ?? null ;

        $this->logger?->warning
        (
            sprintf
            (
                'M2M refused : %s for service "%s" (%s) from %s' ,
                $reason ,
                is_string( $name ) ? $name : '' ,
                is_string( $key  ) ? $key  : '' ,
                ClientIp::from( $request ) ?? 'an unknown address'
            )
        ) ;
    }

    /**
     * Validates an M2M service : active, expiresAt, allowedIPs.
     *
     * 🚨 Fails closed : an expiration date that cannot be read is expired, and
     * `allowedIPs` that cannot be checked — an unknown client address, a field
     * that is not a list — refuses the call.
     *
     * @param object  $service The service document.
     * @param Request $request The current request (for IP extraction).
     *
     * @return array{0: int, 1: string, 2: string}|null The refusal — status, {@see ApiReason} code, message — or `null` when the service is valid.
     */
    private function validateM2MService( object $service , Request $request ) :?array
    {
        $name = is_string( $service->name ?? null ) ? $service->name : '' ;

        if( !( $service->active ?? false ) )
        {
            return [ HttpStatusCode::UNAUTHORIZED , ApiReason::SERVICE_INACTIVE , "Service \"$name\" is inactive" ] ;
        }

        $expiresAt = $service->expiresAt ?? null ;

        if( !empty( $expiresAt ) )
        {
            $expiry = is_string( $expiresAt ) ? strtotime( $expiresAt ) : false ;

            if( $expiry === false )
            {
                return [ HttpStatusCode::UNAUTHORIZED , ApiReason::SERVICE_EXPIRED , "Service \"$name\" has an unreadable expiration date" ] ;
            }

            if( $expiry < time() )
            {
                return [ HttpStatusCode::UNAUTHORIZED , ApiReason::SERVICE_EXPIRED , "Service \"$name\" has expired" ] ;
            }
        }

        $allowedIPs = $service->allowedIPs ?? null ;

        if( !empty( $allowedIPs ) )
        {
            $clientIp = ClientIp::from( $request ) ;

            if( !$this->isClientIpAllowed( $allowedIPs , $clientIp ) )
            {
                return
                [
                    HttpStatusCode::FORBIDDEN ,
                    ApiReason::SERVICE_IP_NOT_ALLOWED ,
                    $clientIp === null
                        ? 'The client address could not be resolved : it cannot be checked against the allowed addresses of this service'
                        : "IP address $clientIp is not allowed for this service"
                ] ;
            }
        }

        return null ;
    }

    /**
     * Updates the lastUsedAt + lastSeenIP fields on an M2M service
     * (best-effort).
     *
     * Both fields land in the same write so the operator dashboards
     * stay in sync : `lastUsedAt` = the wall-clock of the most recent
     * M2M call, `lastSeenIP` = the source IP of that call. Useful for
     * chasing misbehaving clients (e.g. a leaked keyfile being
     * replayed from a foreign network) without enabling per-request
     * audit logs.
     *
     * The IP is read with the same helper used by the allowedIPs gate
     * so the two are consistent. When the request is missing or the
     * IP cannot be resolved, only `lastUsedAt` is written.
     *
     * @param object  $service The service document.
     * @param Request $request The current request (for client IP extraction).
     *
     * @return void
     */
    private function updateLastUsedAtService( object $service , Request $request ) :void
    {
        try
        {
            $key = $service->_key ?? null ;

            if( $key && $this->servicesModel )
            {
                $doc =
                [
                    Service::LAST_USED_AT => gmdate( Iso8601Format::DATE_TIME_ZULU ) ,
                ] ;

                $clientIp = ClientIp::from( $request ) ;

                if( is_string( $clientIp ) && $clientIp !== '' )
                {
                    $doc[ Service::LAST_SEEN_IP ] = $clientIp ;
                }

                $this->servicesModel->update
                ([
                    Arango::KEY   => Schema::_KEY ,
                    Arango::VALUE => $key ,
                    Arango::DOC   => $doc ,
                ]) ;
            }
        }
        catch( Throwable )
        {
            // Best-effort — don't block the request
        }
    }

}
