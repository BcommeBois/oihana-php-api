<?php

namespace oihana\api\middlewares ;

use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\middlewares\traits\RateLimitResponseTrait ;
use oihana\enums\Char ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\ContainerInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Server\MiddlewareInterface ;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler ;

use function oihana\core\container\resolveDependency ;

/**
 * Counts the calls of a service account (M2M) against its quota, once its
 * token is verified.
 *
 * 🚨 The quota of a service is counted here, never before the token is
 * verified : {@see RateLimit}, above {@see CheckJwtAuthentication}, only reads
 * the `sub` of a token whose signature is not checked yet. Counted there on
 * the service, a forged token naming a service would use up the quota of the
 * true service (ANOMALIES A-053) ; {@see RateLimit} counts it on the client
 * address instead.
 *
 * A call is counted when both say it comes from an admitted service :
 * - the {@see CheckJwtAuthentication::ATTR_AUTH_TYPE} attribute is
 *   {@see CheckJwtAuthentication::AUTH_TYPE_M2M} — the token was verified, and
 *   the service passed its checks (expiration, allowed addresses, owner) ;
 * - the {@see ServiceCall} of the request is verified and names the service.
 *
 * The counter is keyed on the `_key` of the service, whatever address it calls
 * from : `ratelimit:m2m:{service_key}:{windowStart}`. Over its quota, the call
 * is answered `429` with the body and the headers of {@see RateLimit}. Every
 * other call — a user session, an anonymous request — passes through, uncounted.
 *
 * Runs inside {@see CheckJwtAuthentication}, which verifies the token, and
 * above {@see ServicePagination}. The order is declared by
 * {@see \oihana\api\init\applicationMiddlewares()}. Configuration is injected
 * via `$init` (DI factory pattern, see `definitions/@api/auth/middlewares.php`).
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class ServiceRateLimit implements MiddlewareInterface
{
    /**
     * Creates a new ServiceRateLimit middleware instance.
     *
     * @param ContainerInterface   $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::ENABLED}: bool — `false` counts nothing
     *                             - {@see self::MEMCACHED}: the Memcached instance, or its container key
     *                             - {@see self::RULE}: the quota, `{ limit: int, window: int }` — a missing or invalid value keeps its default
     *                             - {@see self::SERVICE_CALL}: the {@see ServiceCall} of the request — an instance, or its container key
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ContainerInterface $container , array $init = [] )
    {
        $this->initializeMemcached( $init , $container ) ;

        $rule        = is_array( $init[ self::RULE ] ?? null ) ? $init[ self::RULE ] : [] ;
        $limit       = $rule[ RateLimit::LIMIT  ] ?? null ;
        $window      = $rule[ RateLimit::WINDOW ] ?? null ;
        $serviceCall = $init[ self::SERVICE_CALL ] ?? null ;
        $serviceCall = is_string( $serviceCall ) ? resolveDependency( $serviceCall , $container ) : $serviceCall ;

        $this->enabled     = ( $init[ self::ENABLED ] ?? false ) === true ;
        $this->limit       = is_int( $limit  ) && $limit  > 0 ? $limit  : self::DEFAULT_LIMIT  ;
        $this->window      = is_int( $window ) && $window > 0 ? $window : self::DEFAULT_WINDOW ;
        $this->serviceCall = $serviceCall instanceof ServiceCall ? $serviceCall : null ;
    }

    use RateLimitResponseTrait ;

    /**
     * The default quota of a service : calls per window.
     */
    public const int DEFAULT_LIMIT = 5000 ;

    /**
     * The default length of the window, in seconds.
     */
    public const int DEFAULT_WINDOW = 60 ;

    /**
     * Initialization key for the enabled flag.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Initialization key for the quota of a service, `{ limit , window }`.
     */
    public const string RULE = 'rule' ;

    /**
     * Initialization key for the {@see ServiceCall} of the request.
     */
    public const string SERVICE_CALL = 'serviceCall' ;

    /**
     * Whether the quota of the services is counted.
     */
    protected bool $enabled = false ;

    /**
     * The quota of a service : calls per window.
     */
    protected int $limit = self::DEFAULT_LIMIT ;

    /**
     * The record of the service that calls, filled by {@see CheckJwtAuthentication}.
     */
    protected ?ServiceCall $serviceCall = null ;

    /**
     * The length of the window, in seconds.
     */
    protected int $window = self::DEFAULT_WINDOW ;

    /**
     * Counts the call of an admitted service, refuses it with a `429` over its
     * quota, and lets every other request through.
     *
     * @param Request $request The incoming request.
     * @param RequestHandler $handler The next handler.
     *
     * @return ResponseInterface The `429`, or the response of the handler with the rate limit headers of the service.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function process( Request $request , RequestHandler $handler ) :ResponseInterface
    {
        $serviceKey = $this->admittedServiceKey( $request ) ;

        if( !$this->enabled || $this->memcached === null || $serviceKey === null )
        {
            return $handler->handle( $request ) ;
        }

        $windowStart = intdiv( time() , $this->window ) * $this->window ;
        $windowReset = $windowStart + $this->window ;

        $key   = RateLimit::KEY_PREFIX . ':' . RateLimit::RULE_M2M . ":$serviceKey:$windowStart" ;
        $count = $this->incrementCounter( $key , $this->window ) ;

        if( $count > $this->limit )
        {
            return $this->tooManyRequests( $this->limit , $windowReset ) ;
        }

        return $this->withRateLimitHeaders( $handler->handle( $request ) , $this->limit , max( 0 , $this->limit - $count ) , $windowReset ) ;
    }

    /**
     * Gives the `_key` of the service the request comes from, when its token
     * was verified and the service admitted.
     *
     * @param Request $request The incoming request.
     *
     * @return string|null The `_key` of the service, or `null` for any other caller.
     */
    protected function admittedServiceKey( Request $request ) :?string
    {
        if( $request->getAttribute( CheckJwtAuthentication::ATTR_AUTH_TYPE ) !== CheckJwtAuthentication::AUTH_TYPE_M2M )
        {
            return null ;
        }

        $call = $this->serviceCall ;

        if( $call === null || !$call->verified || $call->key === null || $call->key === Char::EMPTY )
        {
            return null ;
        }

        return $call->key ;
    }
}
