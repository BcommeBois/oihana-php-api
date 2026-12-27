<?php

namespace oihana\api\middlewares ;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use oihana\api\enums\ApiReason;
use oihana\api\enums\Config;
use oihana\controllers\Controller;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use ReflectionException;

/**
 * Answers `503 Service Unavailable` to every request while `[app] maintenance` is on.
 *
 * The `503` carries a `Retry-After` (`[app] maintenanceRetryAfter`, 300 seconds by default) : a
 * client queue then waits that delay without counting an attempt, and holds for as long as the
 * maintenance lasts. Without it, each `503` counts as an attempt, and a maintenance longer than the
 * queue's back-off would mark every waiting action as exhausted.
 */
class UnderMaintenance extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new UnderMaintenance instance.
     * @param ResponseFactoryInterface $responseFactory The response factory
     * @param Container $container
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ReflectionException
     */
    public function __construct( ResponseFactoryInterface $responseFactory , Container $container )
    {
        parent::__construct( $container ) ;
        $this->responseFactory = $responseFactory;
    }

    /**
     * Default delay suggested in `Retry-After` while the API is in maintenance, in seconds.
     */
    public const int DEFAULT_RETRY_AFTER = 300 ;

    /**
     * Indicates whether the API is currently in maintenance mode.
     *
     * When set to `true`, certain endpoints or operations may be temporarily disabled
     * or return a maintenance response. Defaults to `false`.
     *
     * @var bool
     */
    public bool $maintenance = false ; // FIXME use the property and not the config !!

    /**
     * @var ResponseFactoryInterface
     */
    private ResponseFactoryInterface $responseFactory;

    /**
     * @param Request $request
     * @param RequestHandler $handler
     * @return Response
     */
    public function process( Request $request , RequestHandler $handler ) : Response
    {
        $app = $this->config[ Config::APP ] ?? [] ;
        $app = is_array( $app ) ? $app : [] ;

        $maintenance = $app[ Config::MAINTENANCE ] ?? false ; // TODO use a property and the DI container injection in the definitions
        if( $maintenance === true )
        {
            $retryAfter = $app[ Config::MAINTENANCE_RETRY_AFTER ] ?? self::DEFAULT_RETRY_AFTER ;
            $retryAfter = is_int( $retryAfter ) && $retryAfter > 0 ? $retryAfter : self::DEFAULT_RETRY_AFTER ;

            $response = $this->responseFactory->createResponse() ;
            $response = $this->fail( $request , $response , HttpStatusCode::SERVICE_UNAVAILABLE , options : [ Output::REASON => ApiReason::MAINTENANCE ] )
                      ?? $response->withStatus( HttpStatusCode::SERVICE_UNAVAILABLE ) ;

            return $response->withHeader( HttpHeader::RETRY_AFTER , (string) $retryAfter ) ;
        }
        return $handler->handle( $request ) ;
    }
}
