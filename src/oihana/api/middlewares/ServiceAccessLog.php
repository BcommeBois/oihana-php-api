<?php

namespace oihana\api\middlewares ;

use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\enums\SensitiveQueryParameter ;
use oihana\api\enums\ServiceLogField ;
use oihana\enums\Char ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\ContainerInterface ;
use Psr\Container\NotFoundExceptionInterface ;
use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Server\MiddlewareInterface ;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler ;
use Psr\Log\LoggerInterface ;
use Psr\Log\LogLevel ;

use Slim\Exception\HttpException ;

use Throwable ;

use function oihana\api\helpers\http\maskQueryString ;
use function oihana\api\helpers\http\responseListCounts ;
use function oihana\api\helpers\http\responseReason ;
use function oihana\api\helpers\http\statusLogLevel ;
use function oihana\api\helpers\routing\casbinRoutePattern ;
use function oihana\core\container\resolveDependency ;

/**
 * Writes one line per request of a service account (M2M), answered or
 * refused, in a log of its own.
 *
 * The line tells which service called, from where, what it asked for, what
 * the API answered and why :
 *
 * ```
 * 2026-11-27 05:00:12 m2m INFO GET /products 200 {"service":"123456789","name":"fournisseur-exemple","verified":true,"ip":"192.0.2.10","route":"/products","query":"skin=application&limit=500","ms":184,"count":500,"total":12000}
 * 2026-11-27 05:00:13 m2m WARNING GET /products 400 {"service":"123456789",…,"query":"limit=0","reason":"limit_out_of_range","ms":9}
 * ```
 *
 * 🔑 One writer for every refusal : the refusals of a service are born at
 * several heights — `429` in {@see RateLimit} and {@see ServiceRateLimit},
 * `401` / `403` / `503` in {@see CheckJwtAuthentication}, `400` in {@see ServicePagination}, `403` in
 * {@see Authorized}, the rest in the controller. This middleware sits above
 * all of them, and reads who called from the {@see ServiceCall} they fill —
 * a request attribute written below never comes back up. The order is
 * declared by {@see \oihana\api\init\applicationMiddlewares()}.
 *
 * Rules :
 * - a request that no layer named as coming from a service writes nothing :
 *   a user session, an anonymous call, a token that cannot be decoded, an
 *   answer given before the caller is known (`404` of an unknown route…) ;
 * - `verified` is `false` when the service was read from a token the API
 *   did not verify : a `429` of {@see RateLimit} (too many calls from one
 *   address in the name of a service), or a forged token refused afterwards ;
 *   a `429` with `verified` `true` comes from {@see ServiceRateLimit} : the
 *   service used up its own quota ;
 * - 🔒 never written : the `Authorization` header, the token, the bodies of
 *   the request and of the response, the message of an exception ; the
 *   query parameters that name a secret ({@see SensitiveQueryParameter}) are
 *   masked ;
 * - a log that cannot be written never breaks the request : the failure goes
 *   to the main log ;
 * - an exception is written as a `500` (or the status of a Slim
 *   {@see HttpException}) with its class, then thrown again, untouched, for
 *   the error middleware.
 *
 * Configuration is injected via `$init` (DI factory pattern, see
 * `definitions/@api/auth/middlewares.php`).
 *
 * @package oihana\api\middlewares
 * @author  Marc Alcaraz
 */
class ServiceAccessLog implements MiddlewareInterface
{
    /**
     * Creates a new ServiceAccessLog middleware instance.
     *
     * @param ContainerInterface   $container The DI container reference.
     * @param array<string, mixed> $init Supports :
     *                             - {@see self::ACCESS_LOG}: the log of the service accounts — an instance, or its container key
     *                             - {@see self::ENABLED}: bool — `false` writes nothing
     *                             - {@see self::LOGGER}: the main log, which receives the failures of the access log — an instance, or its container key
     *                             - {@see self::MAX_QUERY_LENGTH}: int — the query string is cut beyond it ; `0` keeps it whole
     *                             - {@see self::SERVICE_CALL}: the {@see ServiceCall} of the request — an instance, or its container key
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( ContainerInterface $container , array $init = [] )
    {
        $accessLog      = $this->dependency( $init[ self::ACCESS_LOG   ] ?? null , $container ) ;
        $logger         = $this->dependency( $init[ self::LOGGER       ] ?? null , $container ) ;
        $serviceCall    = $this->dependency( $init[ self::SERVICE_CALL ] ?? null , $container ) ;
        $maxQueryLength = $init[ self::MAX_QUERY_LENGTH ] ?? self::DEFAULT_MAX_QUERY_LENGTH ;

        $this->accessLog      = $accessLog   instanceof LoggerInterface ? $accessLog   : null ;
        $this->enabled        = ( $init[ self::ENABLED ] ?? true ) === true ;
        $this->logger         = $logger      instanceof LoggerInterface ? $logger      : null ;
        $this->maxQueryLength = is_int( $maxQueryLength ) ? $maxQueryLength : self::DEFAULT_MAX_QUERY_LENGTH ;
        $this->serviceCall    = $serviceCall instanceof ServiceCall     ? $serviceCall : null ;
    }

    /**
     * Initialization key for the log of the service accounts.
     */
    public const string ACCESS_LOG = 'accessLog' ;

    /**
     * The name of the log of the service accounts : its files are `m2m-YYYY-MM-DD.log`.
     */
    public const string CHANNEL = 'm2m' ;

    /**
     * What is appended to a query string cut to its largest length.
     */
    public const string CUT_MARK = '…' ;

    /**
     * The default largest length of the query string, in characters.
     */
    public const int DEFAULT_MAX_QUERY_LENGTH = 1000 ;

    /**
     * The default number of days a file of the log is kept.
     */
    public const int DEFAULT_RETENTION = 90 ;

    /**
     * Initialization key for the enabled flag.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * The permissions of a file of the log : read by its owner and its group only. The
     * production and the staging share one machine.
     */
    public const int FILE_PERMISSIONS = 0o640 ;

    /**
     * The largest number of bytes read at the head of a list, for its `count` and `total`.
     */
    public const int LIST_HEAD_LENGTH = 1024 ;

    /**
     * Initialization key for the main log.
     */
    public const string LOGGER = 'logger' ;

    /**
     * What replaces the value of a secret query parameter.
     */
    public const string MASK = '***' ;

    /**
     * Initialization key for the largest length of the query string.
     */
    public const string MAX_QUERY_LENGTH = 'maxQueryLength' ;

    /**
     * The largest number of bytes read in the body of a refusal, for its `reason`.
     */
    public const int REFUSAL_LENGTH = 8192 ;

    /**
     * Initialization key for the {@see ServiceCall} of the request.
     */
    public const string SERVICE_CALL = 'serviceCall' ;

    /**
     * The log of the service accounts.
     */
    protected ?LoggerInterface $accessLog = null ;

    /**
     * Whether the lines are written.
     */
    protected bool $enabled = true ;

    /**
     * The main log, which receives the failures of the access log.
     */
    protected ?LoggerInterface $logger = null ;

    /**
     * The largest length of the query string, in characters ; `0` keeps it whole.
     */
    protected int $maxQueryLength = self::DEFAULT_MAX_QUERY_LENGTH ;

    /**
     * The record of the service that calls, filled by the inner layers.
     */
    protected ?ServiceCall $serviceCall = null ;

    /**
     * Lets the request through, then writes its line when it comes from a service account.
     *
     * @param Request        $request The incoming request.
     * @param RequestHandler $handler The next handler.
     *
     * @return ResponseInterface The response of the handler, untouched.
     *
     * @throws Throwable The exception of the handler, thrown again untouched.
     */
    public function process( Request $request , RequestHandler $handler ) :ResponseInterface
    {
        if( !$this->enabled || $this->accessLog === null || $this->serviceCall === null )
        {
            return $handler->handle( $request ) ;
        }

        $start = (int) hrtime( true ) ;

        try
        {
            $response = $handler->handle( $request ) ;
        }
        catch( Throwable $exception )
        {
            $this->write( $request , null , $exception , $start ) ;
            throw $exception ;
        }

        $this->write( $request , $response , null , $start ) ;

        return $response ;
    }

    /**
     * Builds the context of a line.
     *
     * @param ServiceCall            $call      The service that called.
     * @param Request                $request   The request.
     * @param ResponseInterface|null $response  The response, or `null` when an exception stopped the request.
     * @param Throwable|null         $exception The exception that stopped the request.
     * @param int                    $status    The status written on the line.
     * @param int                    $start     The start of the request, from `hrtime( true )`.
     *
     * @return array<string, mixed> The context, keyed by {@see ServiceLogField}.
     */
    protected function context( ServiceCall $call , Request $request , ?ResponseInterface $response , ?Throwable $exception , int $status , int $start ) :array
    {
        $context =
        [
            ServiceLogField::SERVICE  => $call->key ,
            ServiceLogField::NAME     => $call->name ,
            ServiceLogField::VERIFIED => $call->verified ,
            ServiceLogField::IP       => ClientIp::from( $request ) ,
            ServiceLogField::ROUTE    => casbinRoutePattern( $request ) ,
        ] ;

        $query = maskQueryString
        (
            $request->getUri()->getQuery() ,
            array_filter( SensitiveQueryParameter::enums() , is_string(...) ) ,
            $this->maxQueryLength ,
            self::MASK ,
            self::CUT_MARK
        ) ;

        if( $query !== Char::EMPTY )
        {
            $context[ ServiceLogField::QUERY ] = $query ;
        }

        if( $response !== null && $status >= HttpStatusCode::BAD_REQUEST )
        {
            $reason = responseReason( $response , self::REFUSAL_LENGTH ) ;

            if( $reason !== null )
            {
                $context[ ServiceLogField::REASON ] = $reason ;
            }
        }

        $context[ ServiceLogField::MS ] = intdiv( (int) hrtime( true ) - $start , 1_000_000 ) ;

        if( $response !== null && $status < HttpStatusCode::MULTIPLE_CHOICES )
        {
            $counts = responseListCounts( $response , self::LIST_HEAD_LENGTH ) ;

            if( isset( $counts[ Output::COUNT ] ) )
            {
                $context[ ServiceLogField::COUNT ] = $counts[ Output::COUNT ] ;
            }

            if( isset( $counts[ Output::TOTAL ] ) )
            {
                $context[ ServiceLogField::TOTAL ] = $counts[ Output::TOTAL ] ;
            }
        }

        if( $exception !== null )
        {
            $context[ ServiceLogField::EXCEPTION ] = $exception::class ;
        }

        return $context ;
    }

    /**
     * Resolves a dependency given as an instance or as a container key.
     *
     * @param mixed              $dependency The instance, or its container key.
     * @param ContainerInterface $container  The DI container.
     *
     * @return mixed The instance, or `null` when it cannot be found.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    protected function dependency( mixed $dependency , ContainerInterface $container ) :mixed
    {
        return is_string( $dependency ) ? resolveDependency( $dependency , $container ) : $dependency ;
    }

    /**
     * Writes the line of a request that comes from a service account.
     *
     * @param Request                $request   The request.
     * @param ResponseInterface|null $response  The response, or `null` when an exception stopped the request.
     * @param Throwable|null         $exception The exception that stopped the request.
     * @param int                    $start     The start of the request, from `hrtime( true )`.
     */
    protected function write( Request $request , ?ResponseInterface $response , ?Throwable $exception , int $start ) :void
    {
        $call = $this->serviceCall ;

        if( $call === null || !$call->isKnown() )
        {
            return ;
        }

        try
        {
            $status = $response?->getStatusCode()
                   ?? ( $exception instanceof HttpException ? $exception->getCode() : HttpStatusCode::INTERNAL_SERVER_ERROR ) ;

            $this->accessLog?->log
            (
                statusLogLevel( $status ) ,
                sprintf( '%s %s %d' , $request->getMethod() , $request->getUri()->getPath() , $status ) ,
                $this->context( $call , $request , $response , $exception , $status , $start )
            ) ;
        }
        catch( Throwable $failure )
        {
            $this->logger?->log( LogLevel::ERROR , 'The M2M access log could not be written : ' . $failure->getMessage() ) ;
        }
    }
}
