<?php

namespace oihana\api\middlewares ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\controllers\Controller ;

use oihana\enums\http\HttpStatusCode ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Server\MiddlewareInterface ;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler ;

use ReflectionException ;

use Slim\Psr7\Response ;

use function oihana\api\helpers\http\maxBodyBytesFor ;
use function oihana\middleware\helpers\body\enforceMaxBodySize ;

/**
 * Rejects oversized request bodies before they are parsed.
 *
 * Delegates to {@see enforceMaxBodySize} (from `oihana/php-middleware`),
 * which inspects the `Content-Length` header only — no allocation, no
 * parsing, no streaming. A declared length above {@see self::MAX_BYTES},
 * or a malformed `Content-Length`, short-circuits the chain with a
 * `413 Payload Too Large`. A missing length (streaming / chunked) is let
 * through — that concern belongs to nginx (`client_max_body_size`) and
 * PHP (`post_max_size`), which this middleware complements rather than
 * replaces.
 *
 * One ceiling for every route, {@see self::MAX_BYTES}, kept low on purpose :
 * the routes that must receive larger bodies — the upload of a file — are
 * given their own ceiling in {@see self::ROUTES}, each covering a path and
 * every path under it, `:name` standing for one segment, the most precise one
 * winning (see {@see maxBodyBytesFor()}). A route badly written is ignored : its path
 * keeps the general ceiling, never a larger one.
 *
 * ```php
 * $init =
 * [
 *     MaxBodySize::MAX_BYTES => 2097152 ,
 *     MaxBodySize::ROUTES    =>
 *     [
 *         [ MaxBodySize::PATH => '/uploads' , MaxBodySize::MAX_BYTES => 20971520 ] ,
 *     ] ,
 * ] ;
 * ```
 *
 * Sits outside Slim's body parser — and outside `RateLimit`, which reads
 * the raw body of the public auth routes — so the rejection happens before
 * anything materialises the payload in memory. The order is declared by
 * {@see \oihana\api\init\applicationMiddlewares()}.
 *
 * Configuration is injected via `$init` (DI factory pattern, see
 * `definitions/@api/security/middlewares.php`) — the middleware never
 * reads `$this->config[...]` directly.
 *
 * Kill switch : set {@see self::ENABLED} to `false` to bypass the
 * middleware entirely (every request passes straight to the handler).
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class MaxBodySize extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new MaxBodySize middleware instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::ENABLED}: bool
     *                             - {@see self::MAX_BYTES}: int (positive)
     *                             - {@see self::ROUTES}: list of arrays with {@see self::PATH} and {@see self::MAX_BYTES}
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

        $enabled  = $init[ self::ENABLED   ] ?? true ;
        $maxBytes = $init[ self::MAX_BYTES ] ?? self::DEFAULT_MAX_BYTES ;
        $routes   = $init[ self::ROUTES    ] ?? [] ;

        $this->enabled  = is_bool( $enabled ) ? $enabled : true ;
        $this->maxBytes = is_int( $maxBytes ) && $maxBytes > 0 ? $maxBytes : self::DEFAULT_MAX_BYTES ;
        $this->routes   = is_array( $routes ) ? $routes : [] ;
    }

    /**
     * Default maximum body size in bytes (2 MiB). The API serves JSON
     * payloads, which stay well below this ceiling.
     */
    public const int DEFAULT_MAX_BYTES = 2097152 ;

    /**
     * Initialization key for the enabled flag.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Initialization key for the maximum body size (bytes).
     */
    public const string MAX_BYTES = 'maxBytes' ;

    /**
     * Key of the path of a route, in {@see self::ROUTES}.
     */
    public const string PATH = 'path' ;

    /**
     * Initialization key for the routes given their own ceiling.
     */
    public const string ROUTES = 'routes' ;

    /**
     * Whether the middleware is active. When `false`, every request is
     * forwarded to the handler untouched. Break-glass switch.
     */
    protected bool $enabled = true ;

    /**
     * Maximum allowed `Content-Length` in bytes.
     */
    protected int $maxBytes = self::DEFAULT_MAX_BYTES ;

    /**
     * The routes given their own ceiling, each an array with {@see self::PATH}
     * and {@see self::MAX_BYTES}.
     *
     * @var array<mixed>
     */
    protected array $routes = [] ;

    /**
     * Rejects the request with `413 Payload Too Large` when its declared
     * body size exceeds the ceiling of its path.
     *
     * @param Request        $request
     * @param RequestHandler $handler
     *
     * @return ResponseInterface
     */
    public function process( Request $request , RequestHandler $handler ) : ResponseInterface
    {
        if( !$this->enabled )
        {
            return $handler->handle( $request ) ;
        }

        $maxBytes = maxBodyBytesFor( $request->getUri()->getPath() , $this->routes , $this->maxBytes ) ;

        if( !enforceMaxBodySize( $request , $maxBytes ) )
        {
            return new Response( HttpStatusCode::PAYLOAD_TOO_LARGE ) ;
        }

        return $handler->handle( $request ) ;
    }
}
