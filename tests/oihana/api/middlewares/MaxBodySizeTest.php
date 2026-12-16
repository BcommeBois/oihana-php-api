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
    private function createMiddleware( bool $enabled = true , int $maxBytes = 100 ) :MaxBodySize
    {
        $ref        = new ReflectionClass( MaxBodySize::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'enabled'  )->setValue( $middleware , $enabled  ) ;
        $ref->getProperty( 'maxBytes' )->setValue( $middleware , $maxBytes ) ;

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

    private function requestWithContentLength( ?string $value ) :\Psr\Http\Message\ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , 'https://example.test/resource' ) ;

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

    public function testKillSwitchBypassesTheCheck() :void
    {
        $response = $this->createMiddleware( enabled: false , maxBytes: 100 )
                         ->process( $this->requestWithContentLength( '999999' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }
}
