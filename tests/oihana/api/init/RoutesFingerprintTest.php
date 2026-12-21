<?php

namespace tests\oihana\api\init ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Slim\Factory\AppFactory ;
use Slim\Interfaces\RouteCollectorInterface ;

use function oihana\api\init\routesFingerprint ;

/**
 * Unit coverage for {@see routesFingerprint()} : the same routes, the same fingerprint ; anything else, another.
 */
#[CoversFunction( 'oihana\api\init\routesFingerprint' )]
final class RoutesFingerprintTest extends TestCase
{
    /**
     * @param list<array{list<string>, string}> $routes
     * @param string                            $basePath
     *
     * @return RouteCollectorInterface
     */
    private static function collector( array $routes , string $basePath = '' ) :RouteCollectorInterface
    {
        $collector = AppFactory::create()->getRouteCollector() ;

        $collector->setBasePath( $basePath ) ;

        foreach ( $routes as [ $methods , $pattern ] )
        {
            $collector->map( $methods , $pattern , 'controller' ) ;
        }

        return $collector ;
    }

    /**
     * @return array<string, array{list<array{list<string>, string}>}>
     */
    public static function otherRoutes() :array
    {
        return
        [
            'one more, before'  => [ [ [ [ 'GET' ] , '/news' ] , [ [ 'GET' ] , '/users' ] , [ [ 'POST' ] , '/users' ] ] ] ,
            'one more, after'   => [ [ [ [ 'GET' ] , '/users' ] , [ [ 'POST' ] , '/users' ] , [ [ 'GET' ] , '/news' ] ] ] ,
            'one less'          => [ [ [ [ 'GET' ] , '/users' ] ] ] ,
            'none'              => [ [] ] ,
            'another order'     => [ [ [ [ 'POST' ] , '/users' ] , [ [ 'GET' ] , '/users' ] ] ] ,
            'another method'    => [ [ [ [ 'GET' ] , '/users' ] , [ [ 'PUT' ] , '/users' ] ] ] ,
            'one method more'   => [ [ [ [ 'GET' , 'HEAD' ] , '/users' ] , [ [ 'POST' ] , '/users' ] ] ] ,
            'another address'   => [ [ [ [ 'GET' ] , '/user' ] , [ [ 'POST' ] , '/users' ] ] ] ,
        ] ;
    }

    private const array ROUTES = [ [ [ 'GET' ] , '/users' ] , [ [ 'POST' ] , '/users' ] ] ;

    public function testTheSameRoutesHaveTheSameFingerprint() :void
    {
        $fingerprint = routesFingerprint( self::collector( self::ROUTES ) ) ;

        $this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/' , $fingerprint ) ;
        $this->assertSame( $fingerprint , routesFingerprint( self::collector( self::ROUTES ) ) ) ;
    }

    /**
     * @param list<array{list<string>, string}> $routes
     */
    #[DataProvider( 'otherRoutes' )]
    public function testOtherRoutesHaveAnother( array $routes ) :void
    {
        $this->assertNotSame( routesFingerprint( self::collector( self::ROUTES ) ) , routesFingerprint( self::collector( $routes ) ) ) ;
    }

    public function testAnotherBasePathHasAnother() :void
    {
        $this->assertNotSame( routesFingerprint( self::collector( self::ROUTES ) ) , routesFingerprint( self::collector( self::ROUTES , '/v2' ) ) ) ;
    }
}
