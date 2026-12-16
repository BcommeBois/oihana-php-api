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

        $this->enabled  = is_bool( $enabled ) ? $enabled : true ;
        $this->maxBytes = is_int( $maxBytes ) && $maxBytes > 0 ? $maxBytes : self::DEFAULT_MAX_BYTES ;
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
     * Whether the middleware is active. When `false`, every request is
     * forwarded to the handler untouched. Break-glass switch.
     */
    protected bool $enabled = true ;

    /**
     * Maximum allowed `Content-Length` in bytes.
     */
    protected int $maxBytes = self::DEFAULT_MAX_BYTES ;

    /**
     * Rejects the request with `413 Payload Too Large` when its declared
     * body size exceeds {@see self::MAX_BYTES}.
     *
     * @param Request        $request
     * @param RequestHandler $handler
     *
     * @return ResponseInterface
     */
    public function process( Request $request , RequestHandler $handler ) : ResponseInterface
    {
        if( $this->enabled && !enforceMaxBodySize( $request , $this->maxBytes ) )
        {
            return new Response( HttpStatusCode::PAYLOAD_TOO_LARGE ) ;
        }

        return $handler->handle( $request ) ;
    }
}
