<?php

namespace oihana\api\init;

use Exception ;
use Throwable ;
use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use Psr\Log\LoggerInterface;

use Slim\App;

use function oihana\core\container\resolveDependency;

/**
 * Initialize all slim php routes.
 *
 * Every route listed under `$definition` is built in turn. A route that fails to build — its
 * definition missing from the container, a controller that throws — does not stop the others : the
 * API keeps serving every route that did build. It is never silent either : each failure is logged
 * as a warning naming the route and the reason, followed by one line counting them all.
 *
 * The routes are built on every request, so a broken route writes its warning on every request. It
 * is meant to : a healthy tree builds every route and logs nothing, and a line in the log is always a
 * real defect to fix.
 *
 * @param Container $container  The DI container reference.
 * @param string    $cache      The cache file path.
 * @param string    $definition The container entry listing the routes to build.
 *
 * @return void
 *
 * @throws DependencyException
 * @throws NotFoundException
 */
function initRoutes
(
    Container $container  ,
    string    $cache      = 'routes.php' ,
    string    $definition = 'routes'
)
: void
{
    $logger = resolveDependency( LoggerInterface::class , $container ) ;
    $logger = $logger instanceof LoggerInterface ? $logger : null ;

    try
    {
        if( $container->has( $definition ) )
        {
            $definitions = $container->get( $definition ) ;
            if( is_array( $definitions ) && count( $definitions ) > 0 )
            {
                $failed = [] ;

                foreach ( $definitions as $route )
                {
                    $name = is_string( $route ) ? $route : get_debug_type( $route ) ;

                    try
                    {
                        $container->get( $name )() ;
                    }
                    catch( Throwable $ex )
                    {
                        $logger?->warning( 'initRoutes: ' . $name . ' failed to build --> ' . $ex->getMessage() ) ;
                        $failed[] = $name ;
                    }
                }

                if( count( $failed ) > 0 )
                {
                    $logger?->warning( 'initRoutes: ' . count( $failed ) . ' route(s) failed: ' . implode( ', ' , $failed ) ) ;
                }
            }
            else
            {
                throw new Exception( 'the routes enumeration list is empty.' ) ;
            }
        }
        else
        {
            throw new Exception( 'the routes definition not exist in the DI container.' ) ;
        }

        $collector = $container->get( App::class )->getRouteCollector() ;
        $collector->setCacheFile( $cache ) ;
    }
    catch ( Exception $exception )
    {
        $logger?->warning( 'initRoutes failed, ' . $exception->getMessage() ) ;
    }
}