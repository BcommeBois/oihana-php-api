<?php

namespace oihana\api\controllers;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use GuzzleHttp\Client;

use oihana\controllers\Controller;

use oihana\api\controllers\auth\traits\AccountPhotosTrait;
use oihana\api\controllers\auth\traits\DeviceMemoryTrait;
use oihana\api\controllers\traits\RedirectPathTrait;
use oihana\arango\auth\traits\models\InvitationsModelTrait;
use oihana\arango\auth\traits\models\SessionsModelTrait;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\api\enums\SessionKey;
use oihana\api\middlewares\ClientIp;

use oihana\enums\http\GuzzleOption;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\oauth2\OAuth2GrantType;
use oihana\enums\oauth2\OAuth2Parameter;
use oihana\enums\oauth2\OAuth2TokenField;

use oihana\zitadel\enums\ZitadelCookie;
use oihana\zitadel\enums\ZitadelEndpoint;
use oihana\zitadel\OAuthClientResolver;
use oihana\zitadel\traits\SessionCreatorTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;
use Throwable;

use function oihana\core\container\resolveDependency;
use function oihana\http\helpers\cookies\buildSetCookieHeader;

/**
 * Handles the OAuth2 PKCE callback from Zitadel.
 *
 * Receives the authorization `code` returned by Zitadel after a
 * successful login, exchanges it for tokens at the Zitadel token
 * endpoint, persists the resulting session to ArangoDB (with sid
 * capture so the row is anchored to its Zitadel counterpart),
 * stores the access and refresh tokens as httpOnly cookies, and
 * redirects the browser to the path of this API captured in
 * `$_SESSION[ SessionKey::POST_LOGIN_REDIRECT ]` before the login
 * was initiated — the root when the stored value is not such a path.
 *
 * This controller serves the direct OIDC login flow that the API
 * exposes itself (`/login` -> Zitadel -> `/callback`). External
 * PKCE clients that perform the flow on their own side (e.g. the
 * NextJS-server wrapper) never hit this endpoint -- they reach
 * the API directly with a Bearer token, which
 * `CheckJwtAuthentication` bootstraps lazily.
 *
 * All configuration is injected via the `$init` array:
 *
 * - `self::ISSUER`                The Zitadel instance URL.
 * - `self::CLIENT_ID`             The OIDC application client ID.
 * - `self::REDIRECT_URI`          The full callback URL (defaults to
 *                                 `$this->baseUrl . self::CALLBACK_PATH`).
 * - `self::SESSION_DURATION`      Cookie lifetime for the refresh
 *                                 token, in seconds (default 30 days).
 * - `self::OAUTH_CLIENT_RESOLVER` Optional resolver used to enrich
 *                                 `Session.name` with the human-
 *                                 readable Zitadel application label.
 * - `self::ACCOUNT_PHOTOS`        Optional photo of the accounts, read
 *                                 again at each login.
 * - `self::DEVICE_MEMORY`         Optional memory of the devices of the
 *                                 users, which tells `Session.newDevice`.
 *
 * Dependencies on the sessions / users / invitations Arango models
 * are wired through `SessionsModelTrait`, `UsersModelTrait` and
 * `InvitationsModelTrait`. Session creation logic lives in
 * `SessionCreatorTrait` and is shared with the lazy-bootstrap path
 * used by `CheckJwtAuthentication`.
 *
 * @package oihana\api\controllers
 * @author  Marc Alcaraz
 */
class CallbackController extends Controller
{
    /**
     * Creates a new CallbackController instance.
     *
     * @param Container $container
     * @param array     $init Supports: issuer, clientId, redirectUri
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

        $this->issuer              = $init[ self::ISSUER           ] ?? '' ;
        $this->clientId            = $init[ self::CLIENT_ID        ] ?? '' ;

        /** @var array{domain?: string, secure?: bool, path?: string, sameSite?: string, priority?: string, partitioned?: bool} $cookieOptions */
        $cookieOptions             = $init[ self::COOKIE_OPTIONS   ] ?? [] ;
        $this->cookieOptions       = $cookieOptions ;

        $this->redirectUri         = $init[ self::REDIRECT_URI     ] ?? ( $this->baseUrl . self::CALLBACK_PATH ) ;
        $this->sessionDuration     = (int) ( $init[ self::SESSION_DURATION ] ?? 2592000 ) ;
        $this->oauthClientResolver = resolveDependency( $init[ self::OAUTH_CLIENT_RESOLVER ] ?? null , $container ) ;

        $this->initializeAccountPhotos    ( $init , $container )
             ->initializeDeviceMemory     ( $init , $container )
             ->initializeInvitationsModel ( $init , $container )
             ->initializeSessionsModel    ( $init , $container )
             ->initializeUsersModel       ( $init , $container ) ;
    }

    use AccountPhotosTrait    ,
        DeviceMemoryTrait     ,
        InvitationsModelTrait ,
        RedirectPathTrait     ,
        SessionCreatorTrait   ,
        SessionsModelTrait    ,
        UsersModelTrait       ;

    /**
     * The default /callback path value.
     */
    public const string CALLBACK_PATH = '/callback' ;

    /**
     * Initialization key for the OIDC client ID.
     */
    public const string CLIENT_ID = 'clientId' ;

    /**
     * Initialization key for the pre-computed cookie attributes
     * passed to {@see buildSetCookieHeader}
     * when the access / refresh tokens are emitted. Produced by the
     * DI factory via {@see \oihana\api\helpers\cookies\buildAuthCookieOptions()}.
     */
    public const string COOKIE_OPTIONS = 'cookieOptions' ;

    /**
     * Initialization key for the Zitadel issuer URL.
     */
    public const string ISSUER = 'issuer' ;

    /**
     * Initialization key for the OAuth client resolver used to enrich Session.name.
     */
    public const string OAUTH_CLIENT_RESOLVER = 'oauthClientResolver' ;

    /**
     * Initialization key for the callback redirect URI.
     */
    public const string REDIRECT_URI = 'redirectUri' ;

    /**
     * Initialization key for session duration in seconds.
     */
    public const string SESSION_DURATION = 'sessionDuration' ;

    protected string $clientId = '' ;

    /**
     * Pre-computed cookie attributes shared by the access-token and
     * refresh-token Set-Cookie headers. Resolved at boot by the DI
     * factory via {@see \oihana\api\helpers\cookies\buildAuthCookieOptions()}.
     *
     * @var array{domain?: string, secure?: bool, path?: string, sameSite?: string, priority?: string, partitioned?: bool}
     */
    protected array $cookieOptions = [] ;

    protected string $issuer = '' ;

    /**
     * The OAuth client resolver used to populate Session.name with the human-readable
     * Zitadel application label (optional — falls back to null name when missing).
     */
    protected ?OAuthClientResolver $oauthClientResolver = null ;

    protected string $redirectUri = '' ;

    /**
     * The session duration in seconds (for extending on refresh).
     */
    protected int $sessionDuration = 2592000 ;

    /**
     * The HTTP client the token endpoint is called with on the exchange of the code, or
     * null to build the default one. Settable so the exchange can be exercised without a
     * network.
     */
    protected ?Client $tokenClient = null ;

    /**
     * Exchanges the authorization code for OIDC tokens, persists
     * the session, and redirects the browser to the post-login URL.
     *
     * Anti-CSRF: the `state` query parameter is checked against
     * the value stored in
     * `$_SESSION[ SessionKey::PKCE_STATE ]` before any token
     * exchange is attempted.
     *
     * Anti-replay: the PKCE `code_verifier` stored in
     * `$_SESSION[ SessionKey::PKCE_CODE_VERIFIER ]` is sent
     * alongside the authorization code so Zitadel can validate
     * the proof.
     *
     * The session-keyed values (state, code verifier, post-login
     * redirect) are unset right after they are consumed.
     *
     * @param Request|null  $request  Incoming PSR-7 request carrying
     *                                the `code` and `state` query
     *                                parameters returned by Zitadel.
     * @param Response|null $response Outgoing PSR-7 response.
     *
     * @return mixed A 302 redirect on success, a 4xx/5xx failure
     *               response on parameter validation or token-
     *               exchange errors.
     */
    public function get( ?Request $request = null , ?Response $response = null ) :mixed
    {
        $params = $request?->getQueryParams() ?? [] ;

        $code  = $params[ OAuth2Parameter::CODE  ] ?? null ;
        $state = $params[ OAuth2Parameter::STATE ] ?? null ;

        // Verify state
        if( !$code || !$state || $state !== ( $_SESSION[ SessionKey::PKCE_STATE ] ?? '' ) )
        {
            return $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Invalid callback parameters' ) ;
        }

        $codeVerifier = $_SESSION[ SessionKey::PKCE_CODE_VERIFIER ] ?? '' ;

        // Exchange code for tokens
        try
        {
            $client        = $this->tokenClient ?? new Client([ GuzzleOption::TIMEOUT => 10 ]) ;
            $tokenResponse = $client->post( $this->issuer . ZitadelEndpoint::TOKEN ,
            [
                GuzzleOption::FORM_PARAMS =>
                [
                    OAuth2Parameter::GRANT_TYPE    => OAuth2GrantType::AUTHORIZATION_CODE ,
                    OAuth2Parameter::CLIENT_ID     => $this->clientId ,
                    OAuth2Parameter::CODE          => $code ,
                    OAuth2Parameter::REDIRECT_URI  => $this->redirectUri ,
                    OAuth2Parameter::CODE_VERIFIER => $codeVerifier ,
                ]
            ]) ;

            $data = json_decode( $tokenResponse->getBody()->getContents() , true ) ;

            $accessToken  = $data[ OAuth2TokenField::ACCESS_TOKEN  ] ?? null ;
            $refreshToken = $data[ OAuth2TokenField::REFRESH_TOKEN ] ?? null ;
            $idToken      = $data[ OAuth2TokenField::ID_TOKEN      ] ?? null ;
            $expiresIn    = $data[ OAuth2TokenField::EXPIRES_IN    ] ?? 43200 ;

            // Store id_token in session for logout
            $_SESSION[ SessionKey::ID_TOKEN ] = $idToken ;

            // Read and clean up session data
            $postLoginRedirect = $_SESSION[ SessionKey::POST_LOGIN_REDIRECT ] ?? null ;

            unset
            (
                $_SESSION[ SessionKey::PKCE_CODE_VERIFIER  ] ,
                $_SESSION[ SessionKey::PKCE_STATE          ] ,
                $_SESSION[ SessionKey::POST_LOGIN_REDIRECT ]
            ) ;

            // Create session in ArangoDB. Decode the id_token to capture
            // its `sid` claim and pass it along so the new Arango row
            // gets anchored to the exact Zitadel session it mirrors --
            // prerequisite for the revoke propagation and for the
            // `isSidRevoked` guardrail.
            $idTokenClaims = $idToken !== null ? $this->extractClaimsFromAccessToken( $idToken ) : null ;
            $userKey       = $this->createSession( $request , $accessToken , null , null , $idTokenClaims , ClientIp::from( $request ) ) ;

            // Bump lastLogin + loginsCount, and on first login flip activated +
            // firstLoginAt + invitationStatus=accepted + mark pending invitation
            if( $userKey !== null )
            {
                $this->recordSuccessfulLogin( $userKey ) ;
                $this->accountPhotos?->refresh( $userKey ) ;
            }

            // The cookie attributes (Domain, Secure, SameSite, Priority, Partitioned, ...)
            // are pre-computed at boot by the DI factory through
            // `oihana\api\helpers\cookies\buildAuthCookieOptions()`, which reads
            // `[security.cookies]` from `config.toml` and derives `Domain` + `Secure`
            // from `[app].baseUrl`. Both cookies share the same baseline so a
            // matching `expireSetCookieHeader` call in `LogoutController` lines up
            // and effectively clears them on logout.
            $redirectUrl = $this->baseUrl . $this->redirectPath( $postLoginRedirect ) ;

            // The refresh-token cookie outlives the access-token by design : its
            // lifetime is aligned with `[sessions].duration` (30 days by default,
            // matching the Zitadel refresh-token idle expiration) rather than
            // derived from the access-token lifetime. A previous `$expiresIn * 2`
            // heuristic was bound to the access-token TTL and would silently
            // break the silent-refresh flow whenever the access-token lifetime
            // got shortened on the Zitadel side : the cookie would expire long
            // before the user came back to trigger a refresh, even though the
            // refresh token itself stays valid 30 days on the Zitadel side.
            // Decoupling the cookie lifetime from the access-token TTL keeps
            // the silent-refresh flow robust against any future change to the
            // access-token configuration.
            return $this->redirectResponse
            (
                $response
                    ->withHeader      ( HttpHeader::SET_COOKIE , buildSetCookieHeader( ZitadelCookie::ACCESS_TOKEN  , $accessToken  , $expiresIn             , $this->cookieOptions ) )
                    ->withAddedHeader ( HttpHeader::SET_COOKIE , buildSetCookieHeader( ZitadelCookie::REFRESH_TOKEN , $refreshToken , $this->sessionDuration , $this->cookieOptions ) ) ,
                $redirectUrl
            ) ;
        }
        catch( Throwable $e )
        {
            $this->logger?->error( "Callback failed: " . $e->getMessage() ) ;
            // The message stays in the log above : this route is reached before the visitor is signed in.
            return $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Token exchange failed' ) ;
        }
    }

}
