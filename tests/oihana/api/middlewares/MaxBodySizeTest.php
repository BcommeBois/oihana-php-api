<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\middlewares\MaxBodySize ;

use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Server\RequestHandlerInterface ;

use ReflectionClass ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

/**
 * Tests for the MaxBodySize middleware.
 *
 * Uses reflection to bypass the DI-heavy parent constructor and set the
 * configuration directly, so every test runs a deterministic, isolated
 * limit.
 */
#[CoversClass( MaxBodySize::class )]
#[AllowMockObjectsWithoutExpectations]
class MaxBodySizeTest extends TestCase
{
    /**
     * Creates a MaxBodySize middleware with the given configuration,
     * bypassing the parent constructor.
     *
     * @throws \ReflectionException
     */
    /**
     * @param array<mixed> $routes
     */
    private function createMiddleware( bool $enabled = true , int $maxBytes = 100 , array $routes = [] ) :MaxBodySize
    {
        $ref        = new ReflectionClass( MaxBodySize::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'enabled'  )->setValue( $middleware , $enabled  ) ;
        $ref->getProperty( 'maxBytes' )->setValue( $middleware , $maxBytes ) ;
        $ref->getProperty( 'routes'   )->setValue( $middleware , $routes   ) ;

        return $middleware ;
    }

    /**
     * Creates a handler that always answers 200. Used to confirm the
     * request was forwarded (vs short-circuited with 413).
     */
    private function createHandler() :RequestHandlerInterface
    {
        $handler = $this->createMock( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( HttpStatusCode::OK ) ) ;

        return $handler ;
    }

    private function requestWithContentLength( ?string $value , string $path = '/resource' ) :\Psr\Http\Message\ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , 'https://example.test' . $path ) ;

        return $value === null ? $request : $request->withHeader( HttpHeader::CONTENT_LENGTH , $value ) ;
    }

    public function testBodyWithinLimitPassesThrough() :void
    {
        $response = $this->createMiddleware( maxBytes: 100 )
                         ->process( $this->requestWithContentLength( '50' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testBodyAtLimitPassesThrough() :void
    {
        $response = $this->createMiddleware( maxBytes: 100 )
                         ->process( $this->requestWithContentLength( '100' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testOversizedBodyIsRejected() :void
    {
        $response = $this->createMiddleware( maxBytes: 100 )
                         ->process( $this->requestWithContentLength( '101' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::PAYLOAD_TOO_LARGE , $response->getStatusCode() ) ;
    }

    public function testMissingContentLengthPassesThrough() :void
    {
        $response = $this->createMiddleware( maxBytes: 100 )
                         ->process( $this->requestWithContentLength( null ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testMalformedContentLengthIsRejected() :void
    {
        $response = $this->createMiddleware( maxBytes: 100 )
                         ->process( $this->requestWithContentLength( 'abc' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::PAYLOAD_TOO_LARGE , $response->getStatusCode() ) ;
    }

    public function testNegativeContentLengthIsRejected() :void
    {
        $response = $this->createMiddleware( maxBytes: 100 )
                         ->process( $this->requestWithContentLength( '-1' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::PAYLOAD_TOO_LARGE , $response->getStatusCode() ) ;
    }

    public function testTheRouteOfThePathGivesItsCeiling() :void
    {
        $middleware = $this->createMiddleware( maxBytes: 100 , routes: [ [ MaxBodySize::PATH => '/uploads' , MaxBodySize::MAX_BYTES => 1000 ] ] ) ;

        $this->assertSame( HttpStatusCode::OK                , $middleware->process( $this->requestWithContentLength( '500'  , '/uploads'    ) , $this->createHandler() )->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::OK                , $middleware->process( $this->requestWithContentLength( '1000' , '/uploads/42' ) , $this->createHandler() )->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::PAYLOAD_TOO_LARGE , $middleware->process( $this->requestWithContentLength( '1001' , '/uploads/42' ) , $this->createHandler() )->getStatusCode() ) ;
    }

    public function testAnotherPathKeepsTheGeneralCeiling() :void
    {
        $middleware = $this->createMiddleware( maxBytes: 100 , routes: [ [ MaxBodySize::PATH => '/uploads' , MaxBodySize::MAX_BYTES => 1000 ] ] ) ;

        $this->assertSame( HttpStatusCode::PAYLOAD_TOO_LARGE , $middleware->process( $this->requestWithContentLength( '500' , '/orders'   ) , $this->createHandler() )->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::PAYLOAD_TOO_LARGE , $middleware->process( $this->requestWithContentLength( '500' , '/uploadsX' ) , $this->createHandler() )->getStatusCode() ) ;
    }

    public function testABadlyWrittenRouteKeepsTheGeneralCeiling() :void
    {
        $middleware = $this->createMiddleware( maxBytes: 100 , routes: [ [ MaxBodySize::PATH => 'uploads' , MaxBodySize::MAX_BYTES => 1000 ] ] ) ;

        $this->assertSame( HttpStatusCode::PAYLOAD_TOO_LARGE , $middleware->process( $this->requestWithContentLength( '500' , '/uploads' ) , $this->createHandler() )->getStatusCode() ) ;
    }

    public function testKillSwitchBypassesTheCheck() :void
    {
        $response = $this->createMiddleware( enabled: false , maxBytes: 100 )
                         ->process( $this->requestWithContentLength( '999999' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }
}
