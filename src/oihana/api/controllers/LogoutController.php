<?php

namespace oihana\api\controllers;

use ReflectionException;
use Throwable;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\api\controllers\auth\traits\SessionsRevokerTrait;
use oihana\api\enums\SessionKey;
use oihana\arango\enums\Arango;
use oihana\controllers\Controller;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\HttpHeader;
use oihana\enums\oauth2\OAuth2Parameter;
use oihana\zitadel\enums\ZitadelCookie;
use oihana\zitadel\enums\ZitadelEndpoint;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use xyz\oihana\schema\auth\Session;
use xyz\oihana\schema\constants\SessionRevocationReason;

use function oihana\http\helpers\auth\getBearerToken;
use function oihana\http\helpers\cookies\expireSetCookieHeader;

/**
 * Logs out the user by clearing cookies and session,
 * then redirects to Zitadel end_session endpoint.
 *
 * All configuration is injected via the `$init` array:
 * - `issuer`: The Zitadel instance URL
 *
 * @package oihana\zitadel\controllers
 * @author  Marc Alcaraz
 */
class LogoutController extends Controller
{
    /**
     * Creates a new LogoutController instance.
     *
     * @param Container $container
     * @param array     $init Supports: issuer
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

        /** @var array{domain?: string, secure?: bool, path?: string, sameSite?: string, priority?: string, partitioned?: bool} $cookieOptions */
        $cookieOptions       = $init[ self::COOKIE_OPTIONS ] ?? [] ;
        $this->cookieOptions = $cookieOptions ;

        $this->issuer        = $init[ self::ISSUER         ] ?? '' ;
        $this->initializeSessionsModel( $init , $container )
             ->initializeZitadelClient( $init , $container ) ;
    }

    use SessionsRevokerTrait ;

    /**
     * Initialization key for the pre-computed cookie attributes
     * passed to {@see expireSetCookieHeader}
     * when the auth cookies are cleared on logout. Must match the
     * options used when the cookies were originally posed by
     * `CallbackController` (same `Domain`, `Path`, `SameSite`) or
     * the browser will keep the live cookies around. Produced by the
     * DI factory via {@see \oihana\api\helpers\cookies\buildAuthCookieOptions()}.
     */
    public const string COOKIE_OPTIONS = 'cookieOptions' ;

    /**
     * Initialization key for the Zitadel issuer URL.
     */
    public const string ISSUER = 'issuer' ;

    /**
     * Pre-computed cookie attributes shared by the access-token and
     * refresh-token expiry headers. Mirrors the options used by
     * `CallbackController` so the browser correctly matches the
     * delete instruction against the live cookies.
     *
     * @var array{domain?: string, secure?: bool, path?: string, sameSite?: string, priority?: string, partitioned?: bool}
     */
    protected array $cookieOptions = [] ;

    /**
     * @var string|mixed
     */
    protected string $issuer = '' ;

    /**
     * Clears cookies and session, then redirects to Zitadel end_session.
     *
     * @param Request|null $request
     * @param Response|null $response
     *
     * @return mixed
     */
    public function get( ?Request $request = null , ?Response $response = null ) :mixed
    {
        // Revoke session in ArangoDB before clearing cookies
        $this->revokeCurrentSession( $request ) ;

        $idToken = $_SESSION[ SessionKey::ID_TOKEN ] ?? null ;

        // Clear session
        $_SESSION = [] ;

        if( session_id() )
        {
            session_destroy() ;
        }

        // Clear auth cookies. The attributes (Domain, Path, SameSite, ...) must
        // match those used when the cookies were posed in CallbackController so
        // the browser correctly identifies and removes the live cookies. Both
        // call sites share the same pre-computed `$cookieOptions` array via the
        // DI factory (`oihana\api\helpers\cookies\buildAuthCookieOptions()`).
        $response = $response
                  ->withHeader      ( HttpHeader::SET_COOKIE , expireSetCookieHeader( ZitadelCookie::ACCESS_TOKEN  , $this->cookieOptions ) )
                  ->withAddedHeader ( HttpHeader::SET_COOKIE , expireSetCookieHeader( ZitadelCookie::REFRESH_TOKEN , $this->cookieOptions ) ) ;

        // Redirect to Zitadel end_session (or home if no id_token).
        // OIDC RP-Initiated Logout 1.0 §3 — `id_token_hint` binds the
        // logout to the session it identifies, `post_logout_redirect_uri`
        // declares where to land afterwards (must match one of the URIs
        // registered on the Zitadel application).
        if( $idToken )
        {
            $params = http_build_query
            ([
                OAuth2Parameter::ID_TOKEN_HINT            => $idToken ,
                OAuth2Parameter::POST_LOGOUT_REDIRECT_URI => $this->baseUrl . '/' ,
            ]) ;

            $endSessionUrl = $this->issuer . ZitadelEndpoint::END_SESSION . '?' . $params ;
        }
        else
        {
            $endSessionUrl = $this->baseUrl . '/' ;
        }

        return $this->redirectResponse( $response , $endSessionUrl ) ;
    }

    // =========================================================================
    // Private
    // =========================================================================

    /**
     * Revokes the current session in ArangoDB by finding it via token hash,
     * and on Zitadel too when the session carries its `sid` — best-effort,
     * bounded by the propagation timeout of {@see SessionsRevokerTrait} :
     * a Zitadel failure never blocks the logout.
     *
     * @param Request|null $request The incoming request.
     *
     * @return void
     */
    private function revokeCurrentSession( ?Request $request ) :void
    {
        if( !$this->sessionsModel || !$request )
        {
            return ;
        }

        try
        {
            // Extract access token from cookie or header.
            // The Authorization scheme is matched case-insensitively per RFC 6750 §2.1
            // via oihana\http\helpers\auth\getBearerToken().
            $token = $request->getCookieParams()[ ZitadelCookie::ACCESS_TOKEN ] ?? null ;

            if( !$token )
            {
                $token = getBearerToken( $request ) ;
            }

            if( !$token )
            {
                return ;
            }

            $tokenHash = hash( HashAlgorithm::SHA256 , $token ) ;

            $session = $this->sessionsModel->get([ Arango::KEY => Session::TOKEN_HASH , Arango::VALUE => $tokenHash ]) ;

            if( $session && ( $session->active ?? false ) && !empty( $session->_key ) )
            {
                $zitadelSessionId = isset( $session->id ) ? (string) $session->id : null ;

                $this->revokeOneSession
                (
                    (string) $session->_key ,
                    reason           : SessionRevocationReason::LOGOUT ,
                    zitadelSessionId : $zitadelSessionId ,
                ) ;

                $this->logger?->info( "Session revoked on logout: $session->_key" ) ;
            }
        }
        catch( Throwable $e )
        {
            // Never let session revocation break the logout flow
            $this->logger?->warning( "Failed to revoke session on logout: " . $e->getMessage() ) ;
        }
    }

}
