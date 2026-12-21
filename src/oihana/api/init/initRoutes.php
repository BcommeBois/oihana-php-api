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
 * With a cache, the table of the routes is written once and read by the next requests. It is the one of the routes this
 * very request built : a route added, or one that fails, never sends an address to another controller. A table that
 * cannot be written is logged, and the API goes on without it.
 *
 * @param Container   $container  The DI container reference.
 * @param string|null $cache      The path of the cached table, without the fingerprint of the routes the file is named
 *                                after ({@see cacheRoutes()}) ; null keeps none.
 * @param string      $definition The container entry listing the routes to build.
 *
 * @return void
 *
 * @throws DependencyException
 * @throws NotFoundException
 */
function initRoutes
(
    Container $container  ,
    ?string   $cache      = null ,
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

        if( $cache !== null )
        {
            $app = $container->get( App::class ) ;

            if( !$app instanceof App )
            {
                throw new Exception( 'the App definition return an invalid App instance.' ) ;
            }

            cacheRoutes( $app->getRouteCollector() , $cache ) ;
        }
    }
    catch ( Exception $exception )
    {
        $logger?->warning( 'initRoutes failed, ' . $exception->getMessage() ) ;
    }
}