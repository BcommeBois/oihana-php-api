<?php

namespace oihana\api\middlewares;

use DI\Container;

use oihana\controllers\Controller;
use oihana\enums\http\HttpMethod;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

use function oihana\core\container\resolveDependency;

/**
 * The LogStatus class.
 */
class LogStatus extends Controller implements MiddlewareInterface
{
    /**
     * Creates a new LogStatus instance.
     * @param Container $container The DI Container reference.
     * @param array $init The optional properties to passed-in to initialize the object.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;
        $this->ignoreLogRoutes = resolveDependency( static::IGNORE_LOG_ROUTES , $container , $this->ignoreLogRoutes ) ;
    }

    /**
     * The 'ignoreRoutes' key.
     */
    public const string IGNORE_LOG_ROUTES = 'ignoreRoutes' ;

    public ?array $ignoreLogRoutes = null ;

    /**
     * @param Request $request
     * @param RequestHandler $handler
     * @return Response
     */
    public function process( Request $request , RequestHandler $handler ) : Response
    {
        $response = $handler->handle( $request ) ;

        if( $this->loggable )
        {
            $code   = $response->getStatusCode();
            $method = $request->getMethod() ;
            $uri    = $request->getUri() ;

            /*
            getScheme()
            getAuthority()
            getUserInfo()
            getHost()
            getPort()
            getPath()
            getBasePath()
            getQuery() (returns the full query string, e.g. a=1&b=2)
            getFragment()
            getBaseUrl()
            */

            $message = sprintf( '%s %s %s' , $method , $code , $uri->getPath() ) ;

            if( $code < 500 )
            {
                if( $this->validateRoute( $request ) )
                {
                    $this->logger->info( $message  ) ;
                }
            }
            else
            {
                $this->logger->error( $message ) ;
            }
        }

        // tracks analytics here

        return $response ;
    }

    protected function validateRoute( Request $request ) :bool
    {
        if( isset( $this->ignoreLogRoutes ) )
        {
            $route = $this->getRoute( $request )->getPattern() ;
            foreach( $this->ignoreLogRoutes as $pattern )
            {
                if( fnmatch( $pattern , $route ) )
                {
                    return false ;
                }
            }
            return $request->getMethod() != HttpMethod::OPTIONS ;
        }
        return false ;
    }
}