<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\middlewares\ConditionalRequest ;

use oihana\enums\HashAlgorithm ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use ReflectionClass ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * Tests for the ConditionalRequest middleware.
 *
 * Uses reflection to bypass the DI-heavy parent constructor and set the
 * configuration directly. The ETag is a hash of the body, so each test can
 * recompute the expected value to drive the `If-None-Match` branch
 * deterministically.
 */
#[CoversClass( ConditionalRequest::class )]
#[AllowMockObjectsWithoutExpectations]
class ConditionalRequestTest extends TestCase
{
    public function testTheConstructorReadsItsSettings() :void
    {
        $middleware = new ConditionalRequest( ControllerContainer::create() , [ ConditionalRequest::ENABLED => false , ConditionalRequest::ALGO => 'md5' ] ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertFalse( $read( 'enabled' ) ) ;
        $this->assertSame( 'md5' , $read( 'algo' ) ) ;
    }

    public function testMistypedSettingsFallBackOnTheDefaults() :void
    {
        $middleware = new ConditionalRequest( ControllerContainer::create() , [ ConditionalRequest::ENABLED => 'no' , ConditionalRequest::ALGO => 'not-an-algorithm' ] ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertTrue( $read( 'enabled' ) ) ;
        $this->assertSame( ConditionalRequest::DEFAULT_ALGO , $read( 'algo' ) ) ;
    }

    private const string ALGO = HashAlgorithm::XXH128 ;

    /**
     * @throws \ReflectionException
     */
    private function createMiddleware( bool $enabled = true , string $algo = self::ALGO ) :ConditionalRequest
    {
        $ref        = new ReflectionClass( ConditionalRequest::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'enabled' )->setValue( $middleware , $enabled ) ;
        $ref->getProperty( 'algo'    )->setValue( $middleware , $algo    ) ;

        return $middleware ;
    }

    /**
     * Builds a handler that always returns the given response. Lets each test
     * decide the status / body / headers the controller "produced".
     */
    private function createHandler( ResponseInterface $response ) :RequestHandlerInterface
    {
        $handler = $this->createMock( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( $response ) ;

        return $handler ;
    }

    /**
     * @param array<string, string> $headers
     */
    private function response( int $status , string $body , array $headers = [] ) :Response
    {
        $response = new Response( $status ) ;
        $response->getBody()->write( $body ) ;

        foreach ( $headers as $name => $value )
        {
            $response = $response->withHeader( $name , $value ) ;
        }

        return $response ;
    }

    private function request( string $method , ?string $ifNoneMatch = null ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( $method , 'https://example.test/resource' ) ;

        return $ifNoneMatch === null ? $request : $request->withHeader( HttpHeader::IF_NONE_MATCH , $ifNoneMatch ) ;
    }

    private function etagOf( string $body ) :string
    {
        return '"' . hash( self::ALGO , $body ) . '"' ;
    }

    public function testGetWithBodyGetsEtagAndCacheControl() :void
    {
        $response = $this->createMiddleware()
                         ->process( $this->request( 'GET' ) , $this->createHandler( $this->response( HttpStatusCode::OK , 'hello' ) ) ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( $this->etagOf( 'hello' ) , $response->getHeaderLine( HttpHeader::ETAG ) ) ;
        $this->assertSame( ConditionalRequest::CACHE_CONTROL_READ , $response->getHeaderLine( HttpHeader::CACHE_CONTROL ) ) ;
        $this->assertSame( 'hello' , (string) $response->getBody() ) ;
    }

    public function testMatchingIfNoneMatchReturns304WithEmptyBody() :void
    {
        $etag     = $this->etagOf( 'hello' ) ;
        $response = $this->createMiddleware()
                         ->process( $this->request( 'GET' , $etag ) , $this->createHandler( $this->response( HttpStatusCode::OK , 'hello' ) ) ) ;

        $this->assertSame( HttpStatusCode::NOT_MODIFIED , $response->getStatusCode() ) ;
        $this->assertSame( $etag , $response->getHeaderLine( HttpHeader::ETAG ) ) ;
        $this->assertSame( '' , (string) $response->getBody() ) ;
    }

    public function testNonMatchingIfNoneMatchReturns200() :void
    {
        $response = $this->createMiddleware()
                         ->process( $this->request( 'GET' , '"stale"' ) , $this->createHandler( $this->response( HttpStatusCode::OK , 'hello' ) ) ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( $this->etagOf( 'hello' ) , $response->getHeaderLine( HttpHeader::ETAG ) ) ;
    }

    public function testWriteMethodIsUntouched() :void
    {
        $response = $this->createMiddleware()
                         ->process( $this->request( 'POST' ) , $this->createHandler( $this->response( HttpStatusCode::OK , 'hello' ) ) ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::ETAG ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::CACHE_CONTROL ) ) ;
    }

    public function testNon200IsUntouched() :void
    {
        $response = $this->createMiddleware()
                         ->process( $this->request( 'GET' ) , $this->createHandler( $this->response( HttpStatusCode::NOT_FOUND , 'nope' ) ) ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::ETAG ) ) ;
    }

    public function testEmptyBodyIsUntouched() :void
    {
        $response = $this->createMiddleware()
                         ->process( $this->request( 'GET' ) , $this->createHandler( $this->response( HttpStatusCode::OK , '' ) ) ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::ETAG ) ) ;
    }

    public function testExistingCacheControlIsRespected() :void
    {
        $response = $this->createMiddleware()
                         ->process
                         (
                             $this->request( 'GET' ) ,
                             $this->createHandler( $this->response( HttpStatusCode::OK , 'logs' , [ HttpHeader::CACHE_CONTROL => 'no-store' ] ) )
                         ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::ETAG ) ) ;
        $this->assertSame( 'no-store' , $response->getHeaderLine( HttpHeader::CACHE_CONTROL ) ) ;
    }

    public function testKillSwitchBypassesTheMiddleware() :void
    {
        $response = $this->createMiddleware( enabled: false )
                         ->process( $this->request( 'GET' ) , $this->createHandler( $this->response( HttpStatusCode::OK , 'hello' ) ) ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::ETAG ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::CACHE_CONTROL ) ) ;
    }
}
