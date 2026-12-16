<?php

namespace oihana\api\middlewares ;

use DI\Container ;
use DI\DependencyException ;
use DI\NotFoundException ;

use oihana\api\init\BootTimer ;
use oihana\controllers\Controller ;
use oihana\enums\http\HttpHeader ;

use oihana\middleware\enums\ResponseTimeOption ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Server\MiddlewareInterface ;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler ;

use ReflectionException ;

use function oihana\middleware\helpers\observability\withResponseTime ;

/**
 * Stamps the server processing time on every outgoing response.
 *
 * Captures `microtime(true)` when the request enters the middleware, lets
 * the rest of the chain run, then delegates to {@see withResponseTime}
 * (from `oihana/php-middleware`) to add the duration header. Two formats,
 * selected by {@see self::USE_SERVER_TIMING} :
 *
 * - **`false` (default)** — `X-Response-Time: 42.50ms` (Express / Koa
 *   convention, readable by any HTTP client).
 * - **`true`** — W3C `Server-Timing: boot;dur=140.20, total;dur=42.50`, parsed
 *   natively by the Chromium / Firefox DevTools "Network" tab and by APM
 *   ingesters. The `boot` metric is the time PHP spent **before** the first
 *   middleware — autoload, definitions, container, session — read from the
 *   `REQUEST_TIME_FLOAT` the SAPI stamps when the request comes in. It is what
 *   tells a slow framework start from a slow route, and it only exists in this
 *   format : `X-Response-Time` keeps its single value. The milestones
 *   `api/main.php` lays in {@see BootTimer} follow it, one metric per step
 *   (`boot.autoload`, `boot.definitions`, …), so a slow start names its cause.
 *
 * Wired near the head of the Slim chain so the measured duration covers
 * essentially the whole request lifecycle — including the responses that
 * inner middlewares short-circuit (413, 429, 204) and the errors Slim's
 * error middleware renders inside it, which still carry the timing on their
 * way out. The order is declared by
 * {@see \oihana\api\init\applicationMiddlewares()}.
 *
 * Configuration is injected via `$init` (DI factory pattern, see
 * `definitions/@api/observability/middlewares.php`) — the middleware never
 * reads `$this->config[...]` directly.
 *
 * Kill switch : set {@see self::ENABLED} to `false` to bypass the
 * middleware entirely (no header added, request passes straight through).
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class ResponseTime extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new ResponseTime middleware instance.
     *
     * @param Container            $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::ENABLED}: bool
     *                             - {@see self::PRECISION}: int
     *                             - {@see self::USE_SERVER_TIMING}: bool
     *                             - {@see self::SERVER_TIMING_METRIC}: string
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

        $enabled          = $init[ self::ENABLED              ] ?? true ;
        $precision        = $init[ self::PRECISION            ] ?? 2 ;
        $useServerTiming  = $init[ self::USE_SERVER_TIMING    ] ?? false ;
        $metric           = $init[ self::SERVER_TIMING_METRIC ] ?? self::DEFAULT_METRIC ;

        $this->enabled         = is_bool( $enabled         ) ? $enabled         : true ;
        $this->precision       = is_int ( $precision       ) && $precision >= 0 ? $precision : 2 ;
        $this->useServerTiming = is_bool( $useServerTiming ) ? $useServerTiming : false ;
        $this->metric          = is_string( $metric ) && $metric !== '' ? $metric : self::DEFAULT_METRIC ;
    }

    /**
     * The `Server-Timing` metric carrying the time spent before the first middleware.
     */
    public const string BOOT_METRIC = 'boot' ;

    /**
     * Default `Server-Timing` metric name.
     */
    public const string DEFAULT_METRIC = 'total' ;

    /**
     * Initialization key for the enabled flag.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * Initialization key for the decimal precision of the duration.
     */
    public const string PRECISION = 'precision' ;

    /**
     * Initialization key for the `Server-Timing` metric name.
     */
    public const string SERVER_TIMING_METRIC = 'serverTimingMetric' ;

    /**
     * Initialization key for the `Server-Timing` vs `X-Response-Time` toggle.
     */
    public const string USE_SERVER_TIMING = 'useServerTiming' ;

    /**
     * Whether the middleware is active. When `false`, the request is
     * forwarded untouched (no timing header). Break-glass switch.
     */
    protected bool $enabled = true ;

    /**
     * `Server-Timing` metric name (used only when {@see self::$useServerTiming}).
     */
    protected string $metric = self::DEFAULT_METRIC ;

    /**
     * Number of decimal places in the formatted duration.
     */
    protected int $precision = 2 ;

    /**
     * Whether to emit `Server-Timing` instead of `X-Response-Time`.
     */
    protected bool $useServerTiming = false ;

    /**
     * Times the request and stamps the duration header on the response.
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

        $start    = microtime( true ) ;
        $response = $handler->handle( $request ) ;

        $response = withResponseTime( $response , $start ,
        [
            ResponseTimeOption::PRECISION            => $this->precision ,
            ResponseTimeOption::USE_SERVER_TIMING    => $this->useServerTiming ,
            ResponseTimeOption::SERVER_TIMING_METRIC => $this->metric ,
        ]) ;

        return $this->useServerTiming ? $this->withBootTime( $request , $response , $start ) : $response ;
    }

    /**
     * Prepends the `boot` metric to the `Server-Timing` header : the time between
     * the moment the SAPI received the request (`REQUEST_TIME_FLOAT`) and the
     * moment this middleware saw it — followed by one `boot.<step>` metric per
     * milestone {@see BootTimer} holds, in the order `main.php` laid them.
     *
     * A request without that server parameter — a unit test, an exotic SAPI —
     * gets no `boot` metric rather than a made-up one.
     *
     * @param Request           $request  The incoming request, read for its server parameters.
     * @param ResponseInterface $response The response already stamped with the app metric.
     * @param float             $start    The timestamp this middleware captured at entry.
     *
     * @return ResponseInterface
     */
    protected function withBootTime( Request $request , ResponseInterface $response , float $start ) : ResponseInterface
    {
        $received = $request->getServerParams()[ 'REQUEST_TIME_FLOAT' ] ?? null ;

        if ( !is_float( $received ) && !is_int( $received ) )
        {
            return $response ;
        }

        $bootMs  = max( 0.0 , ( $start - (float) $received ) * 1000.0 ) ;
        $metrics = [ self::BOOT_METRIC . ';dur=' . number_format( $bootMs , $this->precision , '.' , '' ) ] ;

        foreach ( BootTimer::durations( (float) $received ) as $step => $durationMs )
        {
            $metrics[] = self::BOOT_METRIC . '.' . $step . ';dur=' . number_format( $durationMs , $this->precision , '.' , '' ) ;
        }

        $total = $response->getHeaderLine( HttpHeader::SERVER_TIMING ) ;

        if ( $total !== '' )
        {
            $metrics[] = $total ;
        }

        return $response->withHeader( HttpHeader::SERVER_TIMING , implode( ', ' , $metrics ) ) ;
    }
}
