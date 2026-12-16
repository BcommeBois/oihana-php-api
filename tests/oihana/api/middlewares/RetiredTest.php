<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\enums\Config ;
use oihana\api\middlewares\Retired ;
use oihana\enums\http\HttpStatusCode ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use Slim\Psr7\Factory\ResponseFactory ;
use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * A version of the API that is retired answers every request with a `301` naming
 * the version to use instead ; a version in service lets every request through.
 */
#[CoversClass( Retired::class )]
final class RetiredTest extends TestCase
{
    public function testAVersionInServiceLetsTheRequestThrough() :void
    {
        $response = $this->process( [ Config::APP => [ Config::RETIRED => false ] ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testOnlyTheBooleanTrueRetiresTheVersion() :void
    {
        $response = $this->process( [ Config::APP => [ Config::RETIRED => 'yes' ] ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testARetiredVersionNamesTheNextOne() :void
    {
        $response = $this->process( [ Config::APP => [ Config::RETIRED => true ] , Config::VERSION => '1.0.0' , Config::NEXT => '2.0.0' ] ) ;

        $this->assertSame( HttpStatusCode::MOVED_PERMANENTLY , $response->getStatusCode() ) ;
        $this->assertStringContainsString( 'You use the version `1.0.0` which you need to retire. Use now the version `2.0.0`.' , (string) $response->getBody() ) ;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function process( array $config ) :ResponseInterface
    {
        $middleware = new Retired( new ResponseFactory() , ControllerContainer::create() ) ;

        $middleware->config = $config ;

        $handler = $this->createStub( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( HttpStatusCode::OK ) ) ;

        return $middleware->process( new ServerRequestFactory()->createServerRequest( 'GET' , '/products' ) , $handler ) ;
    }
}
