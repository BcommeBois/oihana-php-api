<?php

namespace oihana\api\middlewares ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\controllers\Controller ;

use oihana\enums\Char ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;

use oihana\middleware\enums\CorsOption ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Server\MiddlewareInterface ;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler ;

use ReflectionException ;

use Slim\Psr7\Response ;

use function oihana\middleware\helpers\cors\applyCorsHeaders ;

/**
 * Cross-Origin Resource Sharing (CORS) middleware.
 *
 * Decides whether and how a cross-origin browser request is allowed to
 * read the API response. Delegates the actual header composition to the
 * vendor helper {@see applyCorsHeaders}
 * (from `oihana/php-middleware` v0.1.0+), which handles :
 *
 * - **Origin allowlist** : the request `Origin` is compared against
 *   {@see self::ALLOWED_ORIGINS}. Only a matching origin is echoed in
 *   `Access-Control-Allow-Origin` — never a wildcard fallback.
 * - **`Vary: Origin`** : added to every response when origins are listed,
 *   so that a browser or a shared cache never gives the response made for
 *   one origin to another.
 * - **Preflight handling** : `OPTIONS` is short-circuited to a `204 No
 *   Content` carrying `Access-Control-Allow-Methods`,
 *   `Access-Control-Allow-Headers` and `Access-Control-Max-Age`.
 * - **`*` + credentials guard** : the helper throws
 *   `InvalidArgumentException` at the first request if
 *   {@see self::ALLOWED_ORIGINS} is `'*'` while
 *   {@see self::ALLOW_CREDENTIALS} is `true` — a combination browsers
 *   silently reject. Mis-configuration is surfaced immediately rather
 *   than producing a quiet broken state.
 *
 * **Public paths** : {@see self::PUBLIC_PATHS} lists the beginnings of the
 * paths any site may read. Such a response always carries
 * `Access-Control-Allow-Origin: *`, without credentials, whatever
 * {@see self::ALLOWED_ORIGINS} holds ; every other path keeps the
 * allowlist. It is meant for what is already read without a token, like the
 * published files of the media library : a browser asks for this permission
 * to show the subtitles of a video from another site, or to read a file in
 * a script.
 *
 * ```php
 * Cors::ALLOWED_ORIGINS => [ 'https://app.example.com' ] ,
 * Cors::PUBLIC_PATHS    => [ '/files/' ] ,
 * ```
 *
 * Configuration is injected via `$init` (DI factory pattern, see
 * `definitions/@api/security/middlewares.php`) — the middleware never
 * reads `$this->config[...]` directly.
 *
 * Kill switch : set {@see self::ENABLED} to `false` to bypass the
 * middleware entirely (request passes straight to the handler, no
 * CORS header set, no `OPTIONS` short-circuit). Effective break-glass
 * when a CORS misconfiguration prevents access — note that NextJS or
 * any cross-origin client will then be blocked by the browser.
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz (ekameleon)
 * @since   1.0.0
 */
class Cors extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new Cors middleware instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::ENABLED}: bool
     *                             - {@see self::ALLOWED_ORIGINS}: list<string>|string|null (`"*"` allowed)
     *                             - {@see self::ALLOWED_METHODS}: list<string>
     *                             - {@see self::ALLOWED_HEADERS}: list<string>
     *                             - {@see self::EXPOSED_HEADERS}: list<string>
     *                             - {@see self::ALLOW_CREDENTIALS}: bool
     *                             - {@see self::MAX_AGE}: int
     *                             - {@see self::PUBLIC_PATHS}: list<string> (beginnings of paths, each starting with `/`)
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

        $allowCredentials = $init[ self::ALLOW_CREDENTIALS ] ?? false ;
        $allowedHeaders   = $init[ self::ALLOWED_HEADERS   ] ?? [] ;
        $allowedMethods   = $init[ self::ALLOWED_METHODS   ] ?? [] ;
        $allowedOrigins   = $init[ self::ALLOWED_ORIGINS   ] ?? null ;
        $enabled          = $init[ self::ENABLED           ] ?? true ;
        $exposedHeaders   = $init[ self::EXPOSED_HEADERS   ] ?? [] ;
        $maxAge           = $init[ self::MAX_AGE           ] ?? 0 ;
        $publicPaths      = $init[ self::PUBLIC_PATHS      ] ?? [] ;

        $this->allowCredentials = is_bool ( $allowCredentials ) ? $allowCredentials : false ;
        $this->allowedHeaders   = is_array( $allowedHeaders   ) ? array_values( array_filter( $allowedHeaders , 'is_string' ) ) : [] ;
        $this->allowedMethods   = is_array( $allowedMethods   ) ? array_values( array_filter( $allowedMethods , 'is_string' ) ) : [] ;
        $this->allowedOrigins   = $this->normalizeAllowedOrigins( $allowedOrigins ) ;
        $this->enabled          = is_bool ( $enabled          ) ? $enabled          : true ;
        $this->exposedHeaders   = is_array( $exposedHeaders   ) ? array_values( array_filter( $exposedHeaders , 'is_string' ) ) : [] ;
        $this->maxAge           = is_int  ( $maxAge           ) ? $maxAge           : 0 ;
        $this->publicPaths      = is_array( $publicPaths      ) ? array_values( array_filter( $publicPaths , self::isPublicPath( ... ) ) ) : [] ;
    }

    /**
     * Initialization key for the `Access-Control-Allow-Credentials` flag.
     */
    public const string ALLOW_CREDENTIALS = 'allowCredentials' ;

    /**
     * Initialization key for the list of headers allowed on the request.
     */
    public const string ALLOWED_HEADERS = 'allowedHeaders' ;

    /**
     * Initialization key for the list of HTTP methods allowed on the
     * request.
     */
    public const string ALLOWED_METHODS = 'allowedMethods' ;

    /**
     * Initialization key for the list of allowed origins (or `"*"`).
     */
    public const string ALLOWED_ORIGINS = 'allowedOrigins' ;

    /**
     * Initialization key for the enabled flag.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Initialization key for the list of headers exposed to the client JS.
     */
    public const string EXPOSED_HEADERS = 'exposedHeaders' ;

    /**
     * Initialization key for the preflight cache TTL (seconds).
     */
    public const string MAX_AGE = 'maxAge' ;

    /**
     * Initialization key for the beginnings of the paths any site may read.
     */
    public const string PUBLIC_PATHS = 'publicPaths' ;

    /**
     * Whether `Access-Control-Allow-Credentials: true` should be emitted.
     */
    protected bool $allowCredentials = false ;

    /**
     * List of headers allowed on the request (preflight
     * `Access-Control-Allow-Headers`).
     *
     * @var list<string>
     */
    protected array $allowedHeaders = [] ;

    /**
     * List of HTTP methods allowed on the request (preflight
     * `Access-Control-Allow-Methods`).
     *
     * @var list<string>
     */
    protected array $allowedMethods = [] ;

    /**
     * Allowed origins. Three shapes accepted by the vendor helper :
     * a list of origins (preferred, enables `Vary: Origin`), the string
     * `"*"` (wildcard, mutually exclusive with `allowCredentials = true`),
     * or `null` (CORS handling disabled — every cross-origin request
     * passes through without `Access-Control-Allow-Origin`).
     *
     * @var list<string>|string|null
     */
    protected array|string|null $allowedOrigins = null ;

    /**
     * Whether the middleware is active. When `false`, the request is
     * forwarded to the handler untouched (no CORS header set, no
     * `OPTIONS` short-circuit). Break-glass switch.
     */
    protected bool $enabled = true ;

    /**
     * List of response headers exposed to the client JS
     * (`Access-Control-Expose-Headers`).
     *
     * @var list<string>
     */
    protected array $exposedHeaders = [] ;

    /**
     * Preflight cache TTL in seconds (`Access-Control-Max-Age`). `0`
     * suppresses the header.
     */
    protected int $maxAge = 0 ;

    /**
     * Beginnings of the paths any site may read, without credentials.
     *
     * @var list<string>
     */
    protected array $publicPaths = [] ;

    /**
     * Processes the request and applies CORS headers on the outgoing
     * response.
     *
     * @param Request        $request
     * @param RequestHandler $handler
     *
     * @return ResponseInterface
     */
    public function process( Request $request , RequestHandler $handler ) : ResponseInterface
    {
        if ( !$this->enabled )
        {
            return $handler->handle( $request ) ;
        }

        if ( $request->getMethod() === HttpMethod::OPTIONS )
        {
            $response = new Response( HttpStatusCode::NO_CONTENT ) ;
        }
        else
        {
            $response = $handler->handle( $request ) ;
        }

        $public = $this->isPublic( $request ) ;

        return applyCorsHeaders( $request , $response ,
        [
            CorsOption::ALLOWED_ORIGINS   => $public ? Char::ASTERISK : $this->allowedOrigins ,
            CorsOption::ALLOWED_METHODS   => $this->allowedMethods ,
            CorsOption::ALLOWED_HEADERS   => $this->allowedHeaders ,
            CorsOption::EXPOSED_HEADERS   => $this->exposedHeaders ,
            CorsOption::ALLOW_CREDENTIALS => !$public && $this->allowCredentials ,
            CorsOption::MAX_AGE           => $this->maxAge ,
        ]) ;
    }

    /**
     * Tells whether any site may read the path of a request.
     *
     * @param Request $request The request.
     *
     * @return bool `true` when the path starts with one of {@see self::$publicPaths}.
     */
    protected function isPublic( Request $request ) : bool
    {
        $path = $request->getUri()->getPath() ;

        return array_any( $this->publicPaths , static fn( string $beginning ) :bool => str_starts_with( $path , $beginning ) ) ;
    }

    /**
     * Tells whether an entry of {@see self::PUBLIC_PATHS} can be kept : the beginning of a path (`/…`). `/` alone would
     * open the whole API : it is left out, {@see self::ALLOWED_ORIGINS} says it with `"*"`.
     *
     * @param mixed $value The entry, as given.
     *
     * @return bool
     *
     * @phpstan-assert-if-true string $value
     */
    private static function isPublicPath( mixed $value ) : bool
    {
        return is_string( $value ) && str_starts_with( $value , Char::SLASH ) && trim( $value , Char::SLASH ) !== Char::EMPTY ;
    }

    /**
     * Normalizes the `allowedOrigins` init value into the three shapes
     * accepted by the vendor helper (`list<string>`, `"*"` string, or
     * `null`). Filters out non-string entries from list inputs. Empty
     * string becomes `null`.
     *
     * @return list<string>|string|null
     */
    private function normalizeAllowedOrigins( mixed $value ) : array|string|null
    {
        if ( $value === null )
        {
            return null ;
        }

        if ( is_string( $value ) )
        {
            return $value === '' ? null : $value ;
        }

        if ( is_array( $value ) )
        {
            return array_values( array_filter( $value , 'is_string' ) ) ;
        }

        return null ;
    }
}
