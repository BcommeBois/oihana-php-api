<?php

namespace oihana\api\middlewares ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\controllers\Controller ;

use oihana\enums\HashAlgorithm ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Server\MiddlewareInterface ;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler ;

use ReflectionException ;

use Slim\Psr7\Response ;

use function oihana\middleware\helpers\cache\isNotModified ;
use function oihana\middleware\helpers\cache\respondNotModified ;

/**
 * Adds HTTP conditional-request support (ETag / `304 Not Modified`) to read
 * responses, so a client that already holds a fresh copy can skip
 * re-downloading the body.
 *
 * Strategy : the ETag is a strong validator computed as a hash of the
 * response body — correct by construction. Any change anywhere in the
 * payload (joined / edge data included, permission-filtered fields included)
 * changes the body, hence the hash, hence the ETag. No `modified` cascade or
 * composite timestamp to maintain.
 *
 * Behaviour, on a `GET` response with status `200` and a non-empty body :
 *
 * - Computes `ETag: "<hash>"` and stamps it on the response.
 * - Stamps `Cache-Control: private, no-cache` — the directive that lets the
 *   client store the copy AND revalidate before reuse (which is what makes
 *   the `304` possible). `private` keeps shared caches / CDNs from storing a
 *   per-user response.
 * - When the request carries a matching `If-None-Match`, short-circuits with
 *   a bodyless `304 Not Modified` (via {@see respondNotModified}).
 *
 * The middleware steps aside (returns the response untouched) when :
 *
 * - the kill switch {@see self::ENABLED} is `false` ;
 * - the method is not `GET` (writes, and `HEAD` which carries no body) ;
 * - the status is not `200` ;
 * - the response already carries a `Cache-Control` header — the controller
 *   made an explicit caching decision (e.g. `/logs` denies caching) and we
 *   respect it ;
 * - the body is empty (nothing to validate).
 *
 * ⚠️ **Ordering invariant** : wired INSIDE the Slim `Cache` middleware
 * (`slim/http-cache`, which stamps a default `no-store` policy). Running
 * first on the response path, this middleware sets `Cache-Control` on read
 * `200`s before `Cache` runs, so `Cache` (which only sets the header when
 * absent) leaves writes / errors on `no-store` and never overrides the read
 * policy here.
 *
 * Configuration is injected via `$init` (DI factory pattern, see
 * `definitions/@api/httpCache/middlewares.php`) — the middleware never reads
 * `$this->config[...]` directly.
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class ConditionalRequest extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new ConditionalRequest middleware instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::ENABLED}: bool
     *                             - {@see self::ALGO}: string (a `hash_algos()` name; falls back to {@see self::DEFAULT_ALGO})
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

        $enabled = $init[ self::ENABLED ] ?? true ;
        $algo    = $init[ self::ALGO    ] ?? self::DEFAULT_ALGO ;

        $this->enabled = is_bool( $enabled ) ? $enabled : true ;
        $this->algo    = is_string( $algo ) && in_array( $algo , hash_algos() , true ) ? $algo : self::DEFAULT_ALGO ;
    }

    /**
     * Initialization key for the hash algorithm.
     */
    public const string ALGO = 'algo' ;

    /**
     * `Cache-Control` value stamped on cacheable read responses. `no-cache`
     * means "store, but revalidate before reuse" — the pairing that enables
     * the `304`. `private` keeps shared caches from storing a per-user body.
     */
    public const string CACHE_CONTROL_READ = 'private, no-cache' ;

    /**
     * Default hash algorithm — fast, non-cryptographic (no security need for
     * a content fingerprint).
     */
    public const string DEFAULT_ALGO = HashAlgorithm::XXH128 ;

    /**
     * Initialization key for the enabled flag.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Hash algorithm used to compute the ETag from the body.
     */
    protected string $algo = self::DEFAULT_ALGO ;

    /**
     * Whether the middleware is active. When `false`, every response is
     * forwarded untouched. Break-glass switch.
     */
    protected bool $enabled = true ;

    /**
     * Stamps an ETag on read responses and short-circuits with `304` when the
     * client's copy is still fresh.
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

        if ( $request->getMethod() !== HttpMethod::GET )
        {
            return $response ;
        }

        if ( $response->getStatusCode() !== HttpStatusCode::OK )
        {
            return $response ;
        }

        // The controller already made an explicit caching decision (e.g. /logs
        // denies caching) — never override it.
        if ( $response->hasHeader( HttpHeader::CACHE_CONTROL ) )
        {
            return $response ;
        }

        $stream = $response->getBody() ;
        $body   = (string) $stream ;

        if ( $body === '' )
        {
            return $response ;
        }

        $stream->rewind() ; // restore the read pointer so the emitter can send the body

        $etag = '"' . hash( $this->algo , $body ) . '"' ;

        if ( isNotModified( $request , $etag ) )
        {
            return respondNotModified( new Response() , $etag )
                ->withHeader( HttpHeader::CACHE_CONTROL , self::CACHE_CONTROL_READ ) ;
        }

        return $response
            ->withHeader( HttpHeader::ETAG          , $etag )
            ->withHeader( HttpHeader::CACHE_CONTROL , self::CACHE_CONTROL_READ ) ;
    }
}
