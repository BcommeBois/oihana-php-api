<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\enums\ApiReason ;
use oihana\api\enums\Config ;
use oihana\api\middlewares\UnderMaintenance ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use ReflectionClass ;

use Slim\Psr7\Factory\ResponseFactory ;
use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\http\RefusalAssertionTrait ;

/**
 * Tests for the UnderMaintenance middleware.
 *
 * Uses reflection to bypass the DI-heavy parent constructor and set the configuration directly.
 */
#[CoversClass( UnderMaintenance::class )]
#[AllowMockObjectsWithoutExpectations]
class UnderMaintenanceTest extends TestCase
{
    use RefusalAssertionTrait ;

    public function testTheConstructorKeepsItsResponseFactory() :void
    {
        $factory    = new ResponseFactory() ;
        $middleware = new UnderMaintenance( $factory , ControllerContainer::create() ) ;

        $this->assertSame( $factory , new ReflectionClass( $middleware )->getProperty( 'responseFactory' )->getValue( $middleware ) ) ;
    }

    /**
     * @param array<string, mixed> $app The `[app]` section.
     */
    private function createMiddleware( array $app ) :UnderMaintenance
    {
        $ref        = new ReflectionClass( UnderMaintenance::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'responseFactory' )->setValue( $middleware , new ResponseFactory() ) ;

        $middleware->config = [ Config::APP => $app ] ;

        return $middleware ;
    }

    private function process( array $app ) :ResponseInterface
    {
        $handler = $this->createStub( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( HttpStatusCode::OK ) ) ;

        return $this->createMiddleware( $app )->process( new ServerRequestFactory()->createServerRequest( 'POST' , '/appointments' ) , $handler ) ;
    }

    public function testOutsideMaintenanceTheRequestPasses() :void
    {
        $response = $this->process( [ Config::MAINTENANCE => false ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::RETRY_AFTER ) ) ;
    }

    public function testInMaintenanceTheAnswerIsA503WithFiveMinutesToWait() :void
    {
        $response = $this->process( [ Config::MAINTENANCE => true ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::MAINTENANCE ) ;
        $this->assertSame( '300' , $response->getHeaderLine( HttpHeader::RETRY_AFTER ) ) ;
    }

    public function testTheDelayCanBeConfigured() :void
    {
        $response = $this->process( [ Config::MAINTENANCE => true , Config::MAINTENANCE_RETRY_AFTER => 60 ] ) ;

        $this->assertSame( '60' , $response->getHeaderLine( HttpHeader::RETRY_AFTER ) ) ;
    }

    public function testAMistypedOrNonPositiveDelayFallsBackOnTheDefault() :void
    {
        foreach( [ 0 , -5 , '60' , null ] as $value )
        {
            $response = $this->process( [ Config::MAINTENANCE => true , Config::MAINTENANCE_RETRY_AFTER => $value ] ) ;

            $this->assertSame( '300' , $response->getHeaderLine( HttpHeader::RETRY_AFTER ) , var_export( $value , true ) ) ;
        }
    }
}
