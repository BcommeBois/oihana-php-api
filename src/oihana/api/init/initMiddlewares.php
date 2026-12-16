<?php

namespace oihana\api\init;

use Closure;
use Exception;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;

use Slim\App;

use function oihana\core\container\resolveDependency;

/**
 * Registers the application middleware stack on the Slim app.
 *
 * The stack is declared outermost first by {@see applicationMiddlewares()} and added here
 * backwards, because Slim makes the last middleware added the outermost one.
 *
 * 🚨 **A middleware that cannot be built stops the application.** The stack is added
 * innermost first, so a factory that throws halfway leaves every outer layer out :
 * no routing, no CORS, no security headers, no error middleware — and the API would
 * go on answering, half protected, with one warning in a log nobody reads. Seen the
 * day the CSRF guard refused to be born without a session. The exception is logged
 * as an error and rethrown ; `api/main.php` turns it into a `500`.
 *
 * @param Container $container The DI container reference.
 *
 * @return void
 *
 * @throws DependencyException
 * @throws NotFoundException
 * @throws ContainerExceptionInterface
 * @throws NotFoundExceptionInterface
 */
function initMiddlewares( Container $container ) : void
{
    try
    {
        $app = $container->get( App::class ) ;
        if( $app instanceof App )
        {
            foreach( array_reverse( applicationMiddlewares( $app ) ) as $middleware )
            {
                if( $middleware instanceof Closure )
                {
                    $middleware() ;
                }
                else
                {
                    $app->add( $middleware ) ;
                }
            }
        }
        else
        {
            throw new Exception( 'the App definition return an invalid App instance.' ) ;
        }
    }
    catch ( Exception $exception )
    {
        $logger = resolveDependency( LoggerInterface::class , $container ) ;

        if ( $logger instanceof LoggerInterface )
        {
            $logger->error( 'initMiddlewares failed, the application stops : ' . $exception->getMessage() ) ;
        }

        throw $exception ;
    }

}
