<?php

namespace tests\oihana\api\helpers\routing ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface ;

use Slim\Factory\AppFactory ;
use Slim\Interfaces\DispatcherInterface ;
use Slim\Interfaces\RouteInterface ;
use Slim\Interfaces\RouteParserInterface ;
use Slim\Middleware\RoutingMiddleware ;
use Slim\Psr7\Factory\ResponseFactory ;
use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Routing\RouteContext ;
use Slim\Routing\RoutingResults ;

use function oihana\api\helpers\routing\casbinRoutePattern ;

/**
 * The path the Casbin policy is matched on, read from the request once the route is known.
 *
 * It is the template of the route the request took, whatever the values it holds, and the path itself before the routing is done.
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

    /**
     * Without a pattern that matches, the values of the arguments are looked for in the path.
     */
    public function testAPatternThatDoesNotMatchLeavesTheArguments() :void
    {
        $route = $this->createStub( RouteInterface::class ) ;
        $route->method( 'getArguments' )->willReturn( [ 'id' => '42' ] ) ;
        $route->method( 'getPattern' )->willReturn( '/users/{id}' ) ;

        $this->assertSame( '/base/users/:id' , casbinRoutePattern( $this->routed( '/base/users/42' , $route ) ) ) ;
    }

    /**
     * A pattern, a path that takes it, and the template of the permission.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function paths() :array
    {
        return
        [
            'no argument'                      => [ '/users/count'                                , '/users/count'             , '/users/count'                 ] ,
            'a number'                         => [ '/users/{id:[0-9]+}'                          , '/users/42'                , '/users/:id'                   ] ,
            'an optional segment left out'     => [ '/policies[/{id:[0-9]+}]'                     , '/policies'                , '/policies'                    ] ,
            'an optional segment'              => [ '/policies[/{id:[0-9]+}]'                     , '/policies/42'             , '/policies/:id'                ] ,
            'an encoded value'                 => [ '/quotes/{id:[0-9]+}/lines/{value:[0-9:]+}'   , '/quotes/42/lines/42%3A77' , '/quotes/:id/lines/:value'     ] ,
            'an accent and a space'            => [ '/things/{name}'                              , '/things/caf%C3%A9%20noir' , '/things/:name'                ] ,
            'a value that is the last word'    => [ '/legal/{id}/retire'                          , '/legal/retire/retire'     , '/legal/:id/retire'            ] ,
            'a value that is the first word'   => [ '/legal/{id}'                                 , '/legal/legal'             , '/legal/:id'                   ] ,
            'a value that is every word'       => [ '/legal/{id}/legal'                           , '/legal/legal/legal'       , '/legal/:id/legal'             ] ,
            'two equal values'                 => [ '/roles/{id:[0-9]+}/permissions/{key:[0-9]+}' , '/roles/7/permissions/7'   , '/roles/:id/permissions/:key'  ] ,
            'a value that is another argument' => [ '/legal/{id}/versions/{version:[0-9]+}'       , '/legal/12/versions/12'    , '/legal/:id/versions/:version' ] ,
        ] ;
    }

    /**
     * The request goes through the real routing of Slim, as it does before {@see \oihana\api\middlewares\Authorized}.
     */
    #[DataProvider( 'paths' )]
    public function testTheTemplateIsTheOneOfTheRoute( string $pattern , string $path , string $template ) :void
    {
        $app = AppFactory::create( new ResponseFactory() ) ;
        $app->get( $pattern , static fn() => null ) ;

        $request = new RoutingMiddleware( $app->getRouteResolver() , $app->getRouteCollector()->getRouteParser() )
                 ->performRouting( new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.org' . $path ) ) ;

        $this->assertSame( $template , casbinRoutePattern( $request ) ) ;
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
