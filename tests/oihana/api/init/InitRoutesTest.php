<?php

namespace tests\oihana\api\init;

use Stringable;

use DI\Container;

use PHPUnit\Framework\TestCase;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

use Slim\App;
use Slim\Factory\AppFactory;

use function oihana\api\init\initRoutes;
use function oihana\files\deleteDirectory;

/**
 * A logger that keeps the warnings it receives.
 */
final class InitRoutesLogger extends AbstractLogger
{
    /** @var array<int, string> */
    public array $warnings = [] ;

    /**
     * @param mixed                $level
     * @param string|Stringable    $message
     * @param array<string, mixed> $context
     */
    public function log( $level , string|Stringable $message , array $context = [] ) :void
    {
        $this->warnings[] = (string) $message ;
    }
}

/**
 * Unit coverage for {@see \oihana\api\init\initRoutes()}.
 *
 * A route that fails to build must neither stop the others nor pass in silence : the route
 * `GET /policies/{id}/services` was once listed but never defined, and the only trace of it was a `404`.
 */
class InitRoutesTest extends TestCase
{
    public function testEveryRouteBuiltLogsNothing() :void
    {
        [ $logger , $built ] = $this->initRoutes( [ 'route:a' , 'route:b' ] ) ;

        $this->assertSame( [ 'route:a' , 'route:b' ] , $built ) ;
        $this->assertSame( [] , $logger->warnings ) ;
    }

    /**
     * 🚨 The guard itself : the broken route is named, and the routes after it are still built.
     */
    public function testARouteThatFailsIsLoggedAndTheOthersAreBuilt() :void
    {
        [ $logger , $built ] = $this->initRoutes( [ 'route:a' , 'route:missing' , 'route:b' ] ) ;

        $this->assertSame( [ 'route:a' , 'route:b' ] , $built , 'a broken route does not stop the others' ) ;
        $this->assertCount( 2 , $logger->warnings ) ;
        $this->assertStringContainsString( 'initRoutes: route:missing failed to build' , $logger->warnings[ 0 ] ) ;
        $this->assertSame( 'initRoutes: 1 route(s) failed: route:missing' , $logger->warnings[ 1 ] ) ;
    }

    /**
     * 🚨 A route that fails renumbers the ones after it : the table of the whole list must not serve them.
     */
    public function testARouteThatFailsDoesNotSendAnAddressToAnother() :void
    {
        $directory = sys_get_temp_dir() . '/init-routes-test-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $directory ) ;

        try
        {
            foreach( [ false , true , false ] as $broken )
            {
                $app       = AppFactory::create() ;
                $logger    = new InitRoutesLogger() ;
                $container = new Container
                ([
                    LoggerInterface::class => $logger ,
                    App::class             => $app ,
                    'routes'               => [ 'route:a' , 'route:b' , 'route:c' ] ,
                    'route:a'              => fn() => fn() => $app->get( '/a' , 'a' ) ,
                    'route:b'              => fn() => fn() => $broken ? throw new \RuntimeException( 'broken' ) : $app->get( '/b' , 'b' ) ,
                    'route:c'              => fn() => fn() => $app->get( '/c' , 'c' ) ,
                ]) ;

                initRoutes( $container , $directory . '/routes.php' ) ;

                $results = $app->getRouteResolver()->computeRoutingResults( '/c' , 'GET' ) ;

                $this->assertSame( '/c' , $app->getRouteResolver()->resolveRoute( (string) $results->getRouteIdentifier() )->getPattern() ) ;
                $this->assertCount( $broken ? 2 : 0 , $logger->warnings ) ;
            }

            $this->assertCount( 2 , glob( $directory . '/routes.*.php' ) ?: [] , 'the whole list, and the one without the broken route' ) ;
        }
        finally
        {
            deleteDirectory( $directory ) ;
        }
    }

    public function testWithoutACacheNoTableIsKept() :void
    {
        $app = AppFactory::create() ;

        initRoutes( new Container( [ App::class => $app , LoggerInterface::class => new InitRoutesLogger() , 'routes' => [ 'route:a' ] , 'route:a' => fn() => fn() => $app->get( '/a' , 'a' ) ] ) ) ;

        $this->assertNull( $app->getRouteCollector()->getCacheFile() ) ;
        $this->assertSame( 1 , $app->getRouteResolver()->computeRoutingResults( '/a' , 'GET' )->getRouteStatus() ) ;
    }

    public function testACacheThatCannotBeWrittenIsLoggedAndTheRoutesAnswer() :void
    {
        $app    = AppFactory::create() ;
        $logger = new InitRoutesLogger() ;

        initRoutes( new Container( [ App::class => $app , LoggerInterface::class => $logger , 'routes' => [ 'route:a' ] , 'route:a' => fn() => fn() => $app->get( '/a' , 'a' ) ] ) , sys_get_temp_dir() . '/missing-' . bin2hex( random_bytes( 6 ) ) . '/routes.php' ) ;

        $this->assertCount( 1 , $logger->warnings ) ;
        $this->assertStringStartsWith( 'initRoutes failed, ' , $logger->warnings[ 0 ] ) ;
        $this->assertSame( 1 , $app->getRouteResolver()->computeRoutingResults( '/a' , 'GET' )->getRouteStatus() ) ;
    }

    public function testAnEmptyRouteListIsLogged() :void
    {
        $logger    = new InitRoutesLogger() ;
        $container = new Container( [ 'routes' => [] , LoggerInterface::class => $logger ] ) ;

        initRoutes( $container , sys_get_temp_dir() . '/init-routes-test-' . getmypid() . '.php' ) ;

        $this->assertSame( [ 'initRoutes failed, the routes enumeration list is empty.' ] , $logger->warnings ) ;
    }

    public function testAMissingRouteListIsLogged() :void
    {
        $logger    = new InitRoutesLogger() ;
        $container = new Container( [ LoggerInterface::class => $logger ] ) ;

        initRoutes( $container , sys_get_temp_dir() . '/init-routes-test-' . getmypid() . '.php' ) ;

        $this->assertSame( [ 'initRoutes failed, the routes definition not exist in the DI container.' ] , $logger->warnings ) ;
    }

    /**
     * Runs `initRoutes()` on a container holding the given route list, where only `route:a` and
     * `route:b` are defined.
     *
     * @param array<int, string> $routes
     *
     * @return array{ 0: InitRoutesLogger, 1: array<int, string> } The logger, and the routes built in order.
     */
    private function initRoutes( array $routes ) :array
    {
        $built     = new \ArrayObject() ;
        $logger    = new InitRoutesLogger() ;
        $container = new Container() ;

        $container->set( 'routes' , $routes ) ;
        $container->set( LoggerInterface::class , $logger ) ;
        $container->set( App::class , AppFactory::create() ) ;

        foreach( [ 'route:a' , 'route:b' ] as $id )
        {
            $container->set( $id , fn() => function() use ( $built , $id ) { $built->append( $id ) ; } ) ;
        }

        initRoutes( $container ) ;

        return [ $logger , $built->getArrayCopy() ] ;
    }
}
