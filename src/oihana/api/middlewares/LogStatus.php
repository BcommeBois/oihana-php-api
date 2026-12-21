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
 * Writes a line in the log for every answer : its method, its status and its address.
 *
 * The routes of {@see self::$ignoreLogRoutes} are left out : their addresses may hold a secret, the token of a share link
 * among them. Only a server error on one of them is written, with the pattern of the route instead of the address.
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
                $this->logger->error( $this->isIgnored( $request ) ? sprintf( '%s %s %s' , $method , $code , $this->getRoute( $request )?->getPattern() ) : $message ) ;
            }
        }

        // tracks analytics here

        return $response ;
    }

    /**
     * Whether the route of a request is one of those the log leaves out.
     *
     * @param Request $request The request.
     *
     * @return bool
     */
    protected function isIgnored( Request $request ) :bool
    {
        if( !isset( $this->ignoreLogRoutes ) )
        {
            return false ;
        }

        $route = (string) $this->getRoute( $request )?->getPattern() ;

        return array_any( $this->ignoreLogRoutes , static fn( mixed $pattern ) :bool => is_string( $pattern ) && fnmatch( $pattern , $route ) ) ;
    }

    /**
     * Whether an answer that is no server error is written in the log.
     *
     * @param Request $request The request.
     *
     * @return bool
     */
    protected function validateRoute( Request $request ) :bool
    {
        return isset( $this->ignoreLogRoutes ) && !$this->isIgnored( $request ) && $request->getMethod() != HttpMethod::OPTIONS ;
    }
}