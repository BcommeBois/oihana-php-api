<?php

namespace oihana\api\middlewares ;

use DI\Container;

use DI\DependencyException;
use DI\NotFoundException;
use oihana\api\enums\Config;
use oihana\controllers\Controller;
use oihana\enums\Char;
use oihana\enums\http\HttpStatusCode;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use ReflectionException;

/**
 * Stops the application if is retired.
 */
class Retired extends Controller implements MiddlewareInterface
{
    /**
     * @var ResponseFactoryInterface
     */
    private ResponseFactoryInterface $responseFactory;

    /**
     * Creates a new Retired instance.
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
     * @param Request $request
     * @param RequestHandler $handler
     * @return Response
     */
    public function process( Request $request , RequestHandler $handler ) : Response
    {
        $retired = $this->config[ Config::APP ][ Config::RETIRED ] ?? false ; // TODO use a property and the DI container injection in the definitions
        if( $retired === true )
        {
            $next     = $this->config[ Config::NEXT    ] ?? Char::EMPTY ;
            $version  = $this->config[ Config::VERSION ] ?? Char::EMPTY ;
            $response = $this->responseFactory->createResponse() ;
            return $this->fail( $request , $response , HttpStatusCode::MOVED_PERMANENTLY , "You use the version `$version` which you need to retire. Use now the version `$next`." ) ;
        }
        return $handler->handle( $request ) ;
    }
}

