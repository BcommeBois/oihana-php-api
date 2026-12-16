<?php

namespace tests\oihana\api\helpers\routing ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface ;

use Slim\Interfaces\DispatcherInterface ;
use Slim\Interfaces\RouteInterface ;
use Slim\Interfaces\RouteParserInterface ;
use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Routing\RouteContext ;
use Slim\Routing\RoutingResults ;

use function oihana\api\helpers\routing\casbinRoutePattern ;

/**
 * The path the Casbin policy is matched on, read from the request once the route is known.
 *
 * The substitution itself is pinned by {@see CasbinCanonicalisePathTest} ; this test pins
 * what the wrapper reads from the request, and what it answers before the routing is done.
 *
 * @package tests\oihana\api\helpers\routing
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\routing\casbinRoutePattern' )]
final class CasbinRoutePatternTest extends TestCase
{
    public function testARequestNotYetRoutedKeepsItsPath() :void
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/users/42' ) ;

        $this->assertSame( '/users/42' , casbinRoutePattern( $request ) ) ;
    }

    public function testARoutedRequestWithoutRouteKeepsItsPath() :void
    {
        $this->assertSame( '/users/42' , casbinRoutePattern( $this->routed( '/users/42' , null ) ) ) ;
    }

    public function testTheArgumentsOfTheRouteBecomeItsPlaceholders() :void
    {
        $route = $this->createStub( RouteInterface::class ) ;
        $route->method( 'getArguments' )->willReturn( [ 'id' => '42' ] ) ;

        $this->assertSame( '/users/:id' , casbinRoutePattern( $this->routed( '/users/42' , $route ) ) ) ;
    }

    private function routed( string $path , ?RouteInterface $route ) :ServerRequestInterface
    {
        $results = new RoutingResults( $this->createStub( DispatcherInterface::class ) , 'GET' , $path , RoutingResults::FOUND ) ;

        return new ServerRequestFactory()->createServerRequest( 'GET' , $path )
            ->withAttribute( RouteContext::ROUTE           , $route )
            ->withAttribute( RouteContext::ROUTE_PARSER    , $this->createStub( RouteParserInterface::class ) )
            ->withAttribute( RouteContext::ROUTING_RESULTS , $results ) ;
    }
}
