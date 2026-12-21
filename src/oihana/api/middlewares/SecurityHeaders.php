<?php

namespace oihana\api\middlewares ;

use ReflectionException;

use DI\Container ;

use DI\DependencyException;
use DI\NotFoundException;
use oihana\controllers\Controller ;

use oihana\enums\Char ;
use oihana\enums\http\HttpHeader;
use oihana\files\enums\FileMimeType;
use oihana\middleware\enums\CrossOriginOpenerPolicy ;
use oihana\middleware\enums\CrossOriginResourcePolicy ;
use oihana\middleware\enums\FrameOptions ;
use oihana\middleware\enums\ReferrerPolicy ;
use oihana\middleware\enums\SecurityHeadersOption ;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Server\MiddlewareInterface ;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler ;

use function oihana\middleware\helpers\security\withDefaultSecurityBaseline ;

/**
 * HTTP security response headers middleware.
 *
 * Posts a set of security response headers on every outgoing response,
 * including error responses (4xx, 5xx), maintenance responses (503) and
 * retired responses (410). It is therefore the outermost layer of the
 * chain — above Slim's error middleware, so the 404, 405 and 500 it
 * produces carry the headers too. The order is declared by
 * {@see \oihana\api\init\applicationMiddlewares()}.
 *
 * `Strict-Transport-Security` (HSTS) is **not** emitted by this
 * middleware — it is set by the nginx layer (or the upstream reverse
 * proxy when the VM sits behind one). Single source of truth.
 *
 * Headers emitted by default :
 * - `X-Frame-Options: DENY`
 * - `X-Content-Type-Options: nosniff`
 * - `Referrer-Policy: strict-origin-when-cross-origin`, unless the response already holds one
 * - `Cross-Origin-Opener-Policy: same-origin`
 * - `Cross-Origin-Resource-Policy: same-site`
 * - `Content-Security-Policy` (composed from {@see self::CSP_DIRECTIVES})
 * - `Permissions-Policy` (composed from {@see self::PERMISSIONS_POLICY_DENIED})
 *
 * The `Cross-Origin-Resource-Policy` may differ by path : {@see self::CORP_PATHS} maps the beginning of a path to its
 * own value, the longest beginning that matches wins, and every other path keeps {@see self::CORP_POLICY}. A route that
 * serves public files — read without a token, to be shown on any site — takes `cross-origin` there, while the rest of
 * the API keeps `same-site` :
 *
 * ```php
 * SecurityHeaders::CORP_POLICY => CrossOriginResourcePolicy::SAME_SITE ,
 * SecurityHeaders::CORP_PATHS  => [ '/files/' => CrossOriginResourcePolicy::CROSS_ORIGIN ] ,
 * ```
 *
 * `Cross-Origin-Embedder-Policy` (COEP) is deliberately NOT emitted —
 * `require-corp` would break legitimate cross-origin subresources that
 * do not ship their own CORP header. Activate explicitly per route if
 * the cross-origin isolation triad is required.
 *
 * Configuration is injected via `$init` (DI factory pattern, see
 * `definitions/@api/security/middlewares.php`) — the middleware never
 * reads `$this->config[...]` directly.
 *
 * Kill switch : set {@see self::ENABLED} to `false` to short-circuit
 * the middleware entirely (no header set, response passes through
 * unchanged). Break-glass for production incidents.
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class SecurityHeaders extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new SecurityHeaders middleware instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::ENABLED}: bool
     *                             - {@see self::COOP_POLICY}: string ({@see CrossOriginOpenerPolicy})
     *                             - {@see self::CORP_PATHS}: array<string, string> (beginning of a path => {@see CrossOriginResourcePolicy})
     *                             - {@see self::CORP_POLICY}: string ({@see CrossOriginResourcePolicy})
     *                             - {@see self::CSP_DIRECTIVES}: array<string, string|array<int, string>|true>
     *                             - {@see self::CSP_DIRECTIVES_HTML}: array<string, string|array<int, string>|true> (applied to `text/html` responses only)
     *                             - {@see self::CSP_MODE}: string (`enforced` or `report-only`)
     *                             - {@see self::FRAME_OPTIONS_POLICY}: string ({@see FrameOptions})
     *                             - {@see self::PERMISSIONS_POLICY_DENIED}: list<string>
     *                             - {@see self::REFERRER_POLICY_VALUE}: string ({@see ReferrerPolicy})
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $enabled                 = $init[ self::ENABLED                   ] ?? true ;
        $coopPolicy              = $init[ self::COOP_POLICY               ] ?? CrossOriginOpenerPolicy::SAME_ORIGIN ;
        $corpPaths               = $init[ self::CORP_PATHS                ] ?? [] ;
        $corpPolicy              = $init[ self::CORP_POLICY               ] ?? CrossOriginResourcePolicy::SAME_SITE ;
        $cspDirectives           = $init[ self::CSP_DIRECTIVES            ] ?? [] ;
        $cspDirectivesHtml       = $init[ self::CSP_DIRECTIVES_HTML       ] ?? [] ;
        $cspMode                 = $init[ self::CSP_MODE                  ] ?? self::CSP_MODE_ENFORCED ;
        $frameOptionsPolicy      = $init[ self::FRAME_OPTIONS_POLICY      ] ?? FrameOptions::DENY ;
        $permissionsPolicyDenied = $init[ self::PERMISSIONS_POLICY_DENIED ] ?? [] ;
        $referrerPolicyValue     = $init[ self::REFERRER_POLICY_VALUE     ] ?? ReferrerPolicy::STRICT_ORIGIN_WHEN_CROSS_ORIGIN ;

        $this->enabled                 = is_bool  ( $enabled                 ) ? $enabled                 : true ;
        $this->coopPolicy              = is_string( $coopPolicy              ) ? $coopPolicy              : CrossOriginOpenerPolicy::SAME_ORIGIN ;
        $this->corpPaths               = self::paths( $corpPaths ) ;
        $this->corpPolicy              = is_string( $corpPolicy              ) ? $corpPolicy              : CrossOriginResourcePolicy::SAME_SITE ;
        $this->cspDirectives           = is_array ( $cspDirectives           ) ? $cspDirectives           : [] ;
        $this->cspDirectivesHtml       = is_array ( $cspDirectivesHtml       ) ? $cspDirectivesHtml       : [] ;
        $this->cspMode                 = is_string( $cspMode                 ) ? $cspMode                 : self::CSP_MODE_ENFORCED ;
        $this->frameOptionsPolicy      = is_string( $frameOptionsPolicy      ) ? $frameOptionsPolicy      : FrameOptions::DENY ;
        $this->permissionsPolicyDenied = is_array ( $permissionsPolicyDenied ) ? array_values( array_filter( $permissionsPolicyDenied , 'is_string' ) ) : [] ;
        $this->referrerPolicyValue     = is_string( $referrerPolicyValue     ) ? $referrerPolicyValue     : ReferrerPolicy::STRICT_ORIGIN_WHEN_CROSS_ORIGIN ;
    }

    /**
     * Initialization key for the Cross-Origin-Opener-Policy value.
     */
    public const string COOP_POLICY = 'coopPolicy' ;

    /**
     * Initialization key for the Cross-Origin-Resource-Policy values by path : the beginning of a path (`/files/`) and
     * its value. A path matches when it starts with that beginning ; the longest one wins.
     */
    public const string CORP_PATHS = 'corpPaths' ;

    /**
     * Initialization key for the Cross-Origin-Resource-Policy value.
     */
    public const string CORP_POLICY = 'corpPolicy' ;

    /**
     * Initialization key for the CSP directives array.
     */
    public const string CSP_DIRECTIVES = 'cspDirectives' ;

    /**
     * Initialization key for the HTML-specific CSP directives array.
     *
     * When this map is non-empty it overrides {@see self::CSP_DIRECTIVES}
     * for responses whose `Content-Type` is `text/html` (the Twig pages),
     * leaving the strict default policy in place for JSON and every other
     * response. Empty ⇒ a single CSP applies to all responses (legacy
     * behaviour).
     */
    public const string CSP_DIRECTIVES_HTML = 'cspDirectivesHtml' ;

    /**
     * Initialization key for the CSP mode (`enforced` or `report-only`).
     */
    public const string CSP_MODE = 'cspMode' ;

    /**
     * CSP mode value : enforce the policy (browser blocks violations).
     */
    public const string CSP_MODE_ENFORCED = 'enforced' ;

    /**
     * CSP mode value : observe only (browser reports violations but does
     * not block). Useful for tuning a policy in production before
     * switching to enforced.
     */
    public const string CSP_MODE_REPORT_ONLY = 'report-only' ;

    /**
     * Initialization key for the enabled flag.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Initialization key for the X-Frame-Options value.
     */
    public const string FRAME_OPTIONS_POLICY = 'frameOptionsPolicy' ;

    /**
     * Initialization key for the list of denied Permissions-Policy
     * features.
     */
    public const string PERMISSIONS_POLICY_DENIED = 'permissionsPolicyDenied' ;

    /**
     * Initialization key for the Referrer-Policy value.
     */
    public const string REFERRER_POLICY_VALUE = 'referrerPolicyValue' ;

    /**
     * Cross-Origin-Opener-Policy value applied to outgoing responses.
     */
    protected string $coopPolicy = CrossOriginOpenerPolicy::SAME_ORIGIN ;

    /**
     * Cross-Origin-Resource-Policy values by the beginning of a path, the longest beginning first. A response to a
     * path that starts with none of them takes {@see self::$corpPolicy}.
     *
     * @var array<string, string>
     */
    protected array $corpPaths = [] ;

    /**
     * Cross-Origin-Resource-Policy value applied to outgoing responses.
     */
    protected string $corpPolicy = CrossOriginResourcePolicy::SAME_SITE ;

    /**
     * Content-Security-Policy directives map forwarded to
     * `buildCspHeader()` to compose the header value. The vendor helper
     * validates each entry shape (key as directive name, value as
     * `string`, `array<int, string>`, or `true` for bare-flag
     * directives) at composition time and throws
     * `InvalidArgumentException` on unsupported shapes.
     *
     * @var array<array-key, mixed>
     */
    protected array $cspDirectives = [] ;

    /**
     * HTML-specific Content-Security-Policy directives map. When non-empty
     * it replaces {@see self::$cspDirectives} for `text/html` responses
     * only — the Twig pages need a looser policy (self styles/scripts,
     * inline-free) than the strict `default-src 'none'` applied to JSON.
     *
     * @var array<array-key, mixed>
     */
    protected array $cspDirectivesHtml = [] ;

    /**
     * CSP mode — `enforced` (default) or `report-only`. Controls which
     * header name carries the CSP value.
     */
    protected string $cspMode = self::CSP_MODE_ENFORCED ;

    /**
     * Whether the middleware is active. When `false`, `process()`
     * short-circuits and returns the response untouched (kill switch).
     */
    protected bool $enabled = true ;

    /**
     * X-Frame-Options value applied to outgoing responses.
     */
    protected string $frameOptionsPolicy = FrameOptions::DENY ;

    /**
     * List of Permissions-Policy feature names denied (`feature=()`) on
     * outgoing responses. Empty list ⇒ no `Permissions-Policy` header.
     *
     * @var list<string>
     */
    protected array $permissionsPolicyDenied = [] ;

    /**
     * Referrer-Policy value applied to outgoing responses.
     */
    protected string $referrerPolicyValue = ReferrerPolicy::STRICT_ORIGIN_WHEN_CROSS_ORIGIN ;

    /**
     * Processes the request and stamps the security headers on the
     * outgoing response.
     *
     * @param Request        $request
     * @param RequestHandler $handler
     *
     * @return ResponseInterface
     */
    public function process( Request $request , RequestHandler $handler ) : ResponseInterface
    {
        $response = $handler->handle( $request ) ;

        if ( !$this->enabled )
        {
            return $response ;
        }

        return withDefaultSecurityBaseline( $response , $this->buildOverrides( $response , $request ) ) ;
    }

    /**
     * Builds the overrides array forwarded to
     * `withDefaultSecurityBaseline()`. HSTS is forced to `null` so the
     * nginx layer remains the single source of truth for that header.
     *
     * The Content-Security-Policy is resolved from the response — HTML
     * responses receive {@see self::$cspDirectivesHtml} when configured,
     * every other response keeps the strict {@see self::$cspDirectives}. The Cross-Origin-Resource-Policy is resolved
     * from the path of the request ({@see self::resolveCorpPolicy()}). The Referrer-Policy a controller has set on the
     * response is kept.
     *
     * @param ResponseInterface $response The outgoing response.
     * @param Request|null      $request  The request it answers ; null keeps {@see self::$corpPolicy}.
     *
     * @return array<string, mixed>
     */
    protected function buildOverrides( ResponseInterface $response , ?Request $request = null ) : array
    {
        $referrerPolicy = $response->getHeaderLine( HttpHeader::REFERRER_POLICY ) ;

        $overrides =
        [
            SecurityHeadersOption::HSTS            => null ,
            SecurityHeadersOption::FRAME_OPTIONS   => $this->frameOptionsPolicy ,
            SecurityHeadersOption::REFERRER_POLICY => $referrerPolicy !== Char::EMPTY ? $referrerPolicy : $this->referrerPolicyValue ,
            SecurityHeadersOption::COOP            => $this->coopPolicy ,
            SecurityHeadersOption::CORP            => $this->resolveCorpPolicy( $request ) ,
        ] ;

        $cspDirectives = $this->resolveCspDirectives( $response ) ;

        if ( $cspDirectives !== [] )
        {
            $overrides[ SecurityHeadersOption::CSP ]             = $cspDirectives ;
            $overrides[ SecurityHeadersOption::CSP_REPORT_ONLY ] = $this->cspMode === self::CSP_MODE_REPORT_ONLY ;
        }

        if ( $this->permissionsPolicyDenied !== [] )
        {
            $overrides[ SecurityHeadersOption::PERMISSIONS_POLICY ] = $this->buildPermissionsPolicyMap() ;
        }

        return $overrides ;
    }

    /**
     * Composes the Permissions-Policy directives map from the configured
     * denied feature list. Each entry maps `feature => false` which the
     * `buildPermissionsPolicyHeader()` helper emits as `feature=()` —
     * the canonical deny form.
     *
     * @return array<string, false>
     */
    protected function buildPermissionsPolicyMap() : array
    {
        $map = [] ;

        foreach ( $this->permissionsPolicyDenied as $feature )
        {
            $map[ $feature ] = false ;
        }

        return $map ;
    }

    /**
     * Tells whether the response carries an HTML `Content-Type`.
     *
     * Matches `text/html` regardless of the charset suffix (e.g.
     * `text/html; charset=utf-8`) and is case-insensitive.
     *
     * @param ResponseInterface $response The outgoing response.
     *
     * @return bool True when the response is an HTML document.
     */
    protected function isHtmlResponse( ResponseInterface $response ) : bool
    {
        $contentType = $response->getHeaderLine( HttpHeader::CONTENT_TYPE ) ;
        return $contentType !== '' && str_starts_with( strtolower( $contentType ) , FileMimeType::HTML ) ;
    }

    /**
     * Resolves the Cross-Origin-Resource-Policy of a request : the value of the longest beginning of
     * {@see self::$corpPaths} its path starts with, else {@see self::$corpPolicy}.
     *
     * @param Request|null $request The request ; null keeps {@see self::$corpPolicy}.
     *
     * @return string The value of the header.
     */
    protected function resolveCorpPolicy( ?Request $request ) : string
    {
        if ( $request === null || $this->corpPaths === [] )
        {
            return $this->corpPolicy ;
        }

        $path = $request->getUri()->getPath() ;

        foreach ( $this->corpPaths as $beginning => $policy )
        {
            if ( str_starts_with( $path , $beginning ) )
            {
                return $policy ;
            }
        }

        return $this->corpPolicy ;
    }

    /**
     * Resolves the CSP directives map to apply to the given response.
     *
     * HTML responses receive the HTML-specific map when it is configured;
     * every other response (JSON, plain text, binary…) keeps the strict
     * default map. Falls back to the default map when no HTML map is set.
     *
     * @param ResponseInterface $response The outgoing response.
     *
     * @return array<array-key, mixed>
     */
    protected function resolveCspDirectives( ResponseInterface $response ) : array
    {
        if ( $this->cspDirectivesHtml !== [] && $this->isHtmlResponse( $response ) )
        {
            return $this->cspDirectivesHtml ;
        }

        return $this->cspDirectives ;
    }

    /**
     * Keeps the Cross-Origin-Resource-Policy values by path that can be read : a beginning that is a path (`/…`), and a
     * value of {@see CrossOriginResourcePolicy}. The others are left out. The longest beginning comes first.
     *
     * @param mixed $paths The setting, as given.
     *
     * @return array<string, string>
     */
    private static function paths( mixed $paths ) : array
    {
        if ( !is_array( $paths ) )
        {
            return [] ;
        }

        $kept = [] ;

        foreach ( $paths as $beginning => $policy )
        {
            if ( is_string( $beginning ) && str_starts_with( $beginning , Char::SLASH ) && is_string( $policy ) && CrossOriginResourcePolicy::includes( $policy , true ) )
            {
                $kept[ $beginning ] = $policy ;
            }
        }

        uksort( $kept , fn( string $a , string $b ) :int => strlen( $b ) <=> strlen( $a ) ?: strcmp( $a , $b ) ) ;

        return $kept ;
    }
}
