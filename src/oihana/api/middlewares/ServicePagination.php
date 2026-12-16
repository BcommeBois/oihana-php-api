<?php

namespace oihana\api\middlewares ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\enums\ApiReason ;
use oihana\controllers\Controller ;
use oihana\enums\FilterOption ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Server\MiddlewareInterface ;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler ;

use ReflectionException ;

use Slim\Psr7\Response ;

use xyz\oihana\schema\Pagination ;

/**
 * Bounds the pagination of the service accounts (M2M).
 *
 * The pagination of the API accepts `?limit=0`, which means « the whole
 * collection », and silently replaces an out-of-range `limit` or `offset`
 * with its default value (`prepareLimit()` of `oihana/php-controllers`).
 * Both are wanted by the application, which loads some small referentials
 * whole. A service account harvests instead : a `limit=0` on a large
 * collection can exhaust the memory of PHP, and an `offset` silently reset
 * to `0` sends a harvester back to the first page, again and again.
 *
 * For a request authenticated as a service account — the
 * {@see CheckJwtAuthentication::ATTR_AUTH_TYPE} attribute set to
 * {@see CheckJwtAuthentication::AUTH_TYPE_M2M} — this middleware checks the
 * two query parameters before anything reads them :
 * - `limit`, when present, is an integer from {@see self::MIN_LIMIT} to
 *   {@see self::MAX_LIMIT}, otherwise `400 limit_out_of_range` ;
 * - `offset`, when present, is an integer from `0` to {@see self::MAX_OFFSET},
 *   otherwise `400 offset_out_of_range`.
 *
 * A missing parameter keeps its default value. Every other caller — a user
 * session, an anonymous request — passes through untouched.
 *
 * Runs inside {@see CheckJwtAuthentication}, which sets the attribute. The
 * order is declared by {@see \oihana\api\init\applicationMiddlewares()}.
 * Configuration is injected via `$init` (DI factory pattern, see
 * `definitions/@api/auth/middlewares.php`).
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class ServicePagination extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new ServicePagination middleware instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::MAX_LIMIT}: int — the largest page of a service
     *                             - {@see self::MAX_OFFSET}: int — the largest offset of a service
     *                             - {@see self::MIN_LIMIT}: int — the smallest page of a service, never below `1`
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
        $this->initializeBounds( $init ) ;
    }

    /**
     * The default largest page of a service account.
     */
    public const int DEFAULT_MAX_LIMIT = 500 ;

    /**
     * The default largest offset of a service account : the default
     * `[pagination] maxLimit`, beyond which the pagination of the API
     * resets the offset to `0`.
     */
    public const int DEFAULT_MAX_OFFSET = 100000 ;

    /**
     * The default smallest page of a service account. Never below `1` :
     * `0` means « the whole collection ».
     */
    public const int DEFAULT_MIN_LIMIT = 1 ;

    /**
     * Initialization key for the largest page of a service account.
     */
    public const string MAX_LIMIT = 'maxLimit' ;

    /**
     * Initialization key for the largest offset of a service account.
     */
    public const string MAX_OFFSET = 'maxOffset' ;

    /**
     * Initialization key for the smallest page of a service account.
     */
    public const string MIN_LIMIT = 'minLimit' ;

    /**
     * The largest page a service account may ask for.
     */
    protected int $maxLimit = self::DEFAULT_MAX_LIMIT ;

    /**
     * The largest offset a service account may ask for.
     */
    protected int $maxOffset = self::DEFAULT_MAX_OFFSET ;

    /**
     * The smallest page a service account may ask for.
     */
    protected int $minLimit = self::DEFAULT_MIN_LIMIT ;

    /**
     * Initializes the bounds of a service account from an array. A missing
     * or invalid bound keeps its default ; the smallest page never goes
     * below `1`, and the largest page never below the smallest one.
     *
     * @param array<string, mixed> $init The {@see self::MIN_LIMIT}, {@see self::MAX_LIMIT} and {@see self::MAX_OFFSET} bounds.
     *
     * @return static Returns the current instance for method chaining.
     */
    public function initializeBounds( array $init = [] ) :static
    {
        $minLimit  = $init[ self::MIN_LIMIT  ] ?? self::DEFAULT_MIN_LIMIT  ;
        $maxLimit  = $init[ self::MAX_LIMIT  ] ?? self::DEFAULT_MAX_LIMIT  ;
        $maxOffset = $init[ self::MAX_OFFSET ] ?? self::DEFAULT_MAX_OFFSET ;

        $this->minLimit  = is_int( $minLimit  ) && $minLimit  >= 1               ? $minLimit  : self::DEFAULT_MIN_LIMIT  ;
        $this->maxLimit  = is_int( $maxLimit  ) && $maxLimit  >= $this->minLimit ? $maxLimit  : max( self::DEFAULT_MAX_LIMIT , $this->minLimit ) ;
        $this->maxOffset = is_int( $maxOffset ) && $maxOffset >= 0               ? $maxOffset : self::DEFAULT_MAX_OFFSET ;

        return $this ;
    }

    /**
     * Refuses the request of a service account whose `limit` or `offset`
     * is out of its bounds, and lets every other request through.
     *
     * @param Request        $request The incoming request.
     * @param RequestHandler $handler The next handler.
     *
     * @return ResponseInterface The refusal, or the response of the handler.
     */
    public function process( Request $request , RequestHandler $handler ) :ResponseInterface
    {
        if( $request->getAttribute( CheckJwtAuthentication::ATTR_AUTH_TYPE ) !== CheckJwtAuthentication::AUTH_TYPE_M2M )
        {
            return $handler->handle( $request ) ;
        }

        $query = $request->getQueryParams() ;

        if( array_key_exists( Pagination::LIMIT , $query ) && !$this->isWithin( $query[ Pagination::LIMIT ] , $this->minLimit , $this->maxLimit ) )
        {
            return $this->refuse
            (
                $request ,
                ApiReason::LIMIT_OUT_OF_RANGE ,
                sprintf( 'The limit of a service account must be an integer from %d to %d : page with limit and offset.' , $this->minLimit , $this->maxLimit )
            ) ;
        }

        if( array_key_exists( Pagination::OFFSET , $query ) && !$this->isWithin( $query[ Pagination::OFFSET ] , 0 , $this->maxOffset ) )
        {
            return $this->refuse
            (
                $request ,
                ApiReason::OFFSET_OUT_OF_RANGE ,
                sprintf( 'The offset of a service account must be an integer from 0 to %d.' , $this->maxOffset )
            ) ;
        }

        return $handler->handle( $request ) ;
    }

    /**
     * Indicates whether a query value is an integer between two bounds, both included.
     *
     * @param mixed $value The raw query value : a string, or an array for `?limit[]=`.
     * @param int   $min   The lower bound.
     * @param int   $max   The upper bound.
     *
     * @return bool `true` when the value is an integer within the bounds.
     */
    protected function isWithin( mixed $value , int $min , int $max ) :bool
    {
        if( !is_string( $value ) )
        {
            return false ;
        }

        return filter_var
        (
            $value ,
            FILTER_VALIDATE_INT ,
            [ FilterOption::OPTIONS => [ FilterOption::MIN_RANGE => $min , FilterOption::MAX_RANGE => $max ] ]
        ) !== false ;
    }

    /**
     * Builds a `400` refusal in the error format of the API, carrying its `reason`.
     *
     * @param Request $request The incoming request.
     * @param string  $reason  The {@see ApiReason} code.
     * @param string  $details The human-readable explanation.
     *
     * @return ResponseInterface The refusal.
     */
    protected function refuse( Request $request , string $reason , string $details ) :ResponseInterface
    {
        return $this->fail( $request , new Response() , HttpStatusCode::BAD_REQUEST , $details , [ Output::REASON => $reason ] )
            ?? new Response( HttpStatusCode::BAD_REQUEST ) ;
    }
}
