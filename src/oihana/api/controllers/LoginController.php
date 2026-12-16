<?php

namespace oihana\api\controllers;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use oihana\api\controllers\traits\RedirectPathTrait;
use oihana\api\enums\SessionKey;
use oihana\controllers\Controller;
use oihana\enums\HashAlgorithm;
use oihana\enums\oauth2\OAuth2CodeChallengeMethod;
use oihana\enums\oauth2\OAuth2Parameter;
use oihana\enums\oauth2\OAuth2ResponseType;
use oihana\zitadel\enums\ZitadelCookie;
use oihana\zitadel\enums\ZitadelEndpoint;
use oihana\zitadel\enums\ZitadelScope;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Random\RandomException;
use ReflectionException;

use function oihana\core\encoding\base64UrlEncode;
use function oihana\core\encoding\randomHex;

/**
 * Redirects the user to the Zitadel authorization endpoint for PKCE login.
 *
 * Generates a code_verifier/code_challenge pair, stores in session,
 * and redirects to Zitadel's authorize endpoint.
 *
 * All configuration is injected via the `$init` array:
 * - `issuer`: The Zitadel instance URL
 * - `clientId`: The OIDC application client ID
 * - `projectId`: The Zitadel project ID (for audience scope)
 * - `redirectUri`: The full callback URL (e.g. https://api.example.com/callback)
 *
 * @package oihana\zitadel\controllers
 * @author  Marc Alcaraz
 */
class LoginController extends Controller
{
    /**
     * Creates a new LoginController instance.
     *
     * @param Container $container
     * @param array     $init Supports: issuer, clientId, projectId, redirectUri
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

        $this->issuer      = $init[ self::ISSUER       ] ?? '' ;
        $this->clientId    = $init[ self::CLIENT_ID    ] ?? '' ;
        $this->projectId   = $init[ self::PROJECT_ID   ] ?? '' ;
        $this->redirectUri = $init[ self::REDIRECT_URI ] ?? ( $this->baseUrl . '/callback' ) ;
    }

    use RedirectPathTrait ;

    /**
     * Initialization key for the OIDC client ID.
     */
    public const string CLIENT_ID = 'clientId' ;

    /**
     * Initialization key for the Zitadel issuer URL.
     */
    public const string ISSUER = 'issuer' ;

    /**
     * Initialization key for the Zitadel project ID.
     */
    public const string PROJECT_ID = 'projectId' ;

    /**
     * Name of the optional query-string parameter carrying the path of this
     * API the user was trying to reach before being redirected to the
     * login flow. Anything else falls back to the root. Stored in
     * `$_SESSION[ SessionKey::POST_LOGIN_REDIRECT ]` for the callback step to honor.
     */
    public const string QUERY_REDIRECT = 'redirect' ;

    /**
     * Initialization key for the callback redirect URI.
     */
    public const string REDIRECT_URI = 'redirectUri' ;

    protected string $clientId    = '' ;
    protected string $issuer      = '' ;
    protected string $projectId   = '' ;
    protected string $redirectUri = '' ;

    /**
     * Redirects to Zitadel authorization endpoint with PKCE.
     *
     * @param Request|null $request
     * @param Response|null $response
     *
     * @return Response
     *
     * @throws RandomException
     */
    public function get( ?Request $request = null , ?Response $response = null ) :Response
    {
        $queryParams = $request?->getQueryParams() ?? [] ;
        $redirect    = $this->redirectPath( $queryParams[ self::QUERY_REDIRECT ] ?? null ) ;

        // Already logged in? Redirect to intended URL or home
        $cookies = $request?->getCookieParams() ?? [] ;

        if( !empty( $cookies[ ZitadelCookie::ACCESS_TOKEN ] ) )
        {
            return $this->redirectResponse( $response , $this->baseUrl . $redirect ) ;
        }

        // Written even when it is the root : the path of an abandoned login would otherwise stay
        // in the session and redirect a later login that asked for nothing.
        $_SESSION[ SessionKey::POST_LOGIN_REDIRECT ] = $redirect ;

        // Generate PKCE code_verifier (256 bits) and SHA-256-derived code_challenge.
        // randomHex() reads 32 bytes from random_bytes() (CSPRNG).
        // base64UrlEncode() emits the canonical URL-safe form without padding (RFC 4648 §5),
        // which is exactly the shape required for `code_challenge` in RFC 7636 §4.2.
        $codeVerifier  = randomHex( 32 ) ;
        $codeChallenge = base64UrlEncode( hash( HashAlgorithm::SHA256 , $codeVerifier , true ) ) ;

        // Store in session
        $_SESSION[ SessionKey::PKCE_CODE_VERIFIER ] = $codeVerifier ;
        $_SESSION[ SessionKey::PKCE_STATE         ] = randomHex( 16 ) ;

        // Build the OIDC PKCE authorization URL (RFC 6749 §4.1.1 + RFC 7636 §4.3).
        $params = http_build_query
        ([
            OAuth2Parameter::RESPONSE_TYPE => OAuth2ResponseType::CODE ,
            OAuth2Parameter::CLIENT_ID     => $this->clientId ,
            OAuth2Parameter::REDIRECT_URI  => $this->redirectUri ,
            OAuth2Parameter::SCOPE         => implode( ' ' ,
            [
                ZitadelScope::OPENID ,
                ZitadelScope::PROFILE ,
                ZitadelScope::EMAIL ,
                ZitadelScope::OFFLINE_ACCESS ,
                ZitadelScope::projectAudience( $this->projectId ) ,
                ZitadelScope::ZITADEL_MANAGEMENT ,
            ]) ,
            OAuth2Parameter::STATE                 => $_SESSION[ SessionKey::PKCE_STATE ] ,
            OAuth2Parameter::CODE_CHALLENGE        => $codeChallenge ,
            OAuth2Parameter::CODE_CHALLENGE_METHOD => OAuth2CodeChallengeMethod::S256 ,
        ]) ;

        $authorizeUrl = $this->issuer . ZitadelEndpoint::AUTHORIZE . '?' . $params ;

        return $this->redirectResponse( $response , $authorizeUrl ) ;
    }
}
