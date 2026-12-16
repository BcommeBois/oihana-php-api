<?php

namespace tests\oihana\api\middlewares ;

use InvalidArgumentException ;

use oihana\api\middlewares\Cors ;

use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpMethod ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use ReflectionClass ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

/**
 * Tests for the Cors middleware.
 *
 * Uses reflection to bypass the DI-heavy parent constructor and inject
 * the configuration directly on the middleware properties, so every test
 * exercises a deterministic, isolated configuration.
 */
#[CoversClass( Cors::class )]
#[AllowMockObjectsWithoutExpectations]
class CorsTest extends TestCase
{
    /**
     * Creates a Cors middleware with the given configuration. Bypasses
     * the DI-heavy parent constructor.
     *
     * @param bool                     $enabled
     * @param list<string>|string|null $allowedOrigins
     * @param list<string>             $allowedMethods
     * @param list<string>             $allowedHeaders
     * @param list<string>             $exposedHeaders
     * @param bool                     $allowCredentials
     * @param int                      $maxAge
     *
     * @throws \ReflectionException
     */
    private function createMiddleware
    (
        bool             $enabled          = true ,
        array|string|null $allowedOrigins  = null ,
        array            $allowedMethods   = [] ,
        array            $allowedHeaders   = [] ,
        array            $exposedHeaders   = [] ,
        bool             $allowCredentials = false ,
        int              $maxAge           = 0 ,
    )
    :Cors
    {
        $ref        = new ReflectionClass( Cors::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'allowCredentials' )->setValue( $middleware , $allowCredentials ) ;
        $ref->getProperty( 'allowedHeaders'   )->setValue( $middleware , $allowedHeaders   ) ;
        $ref->getProperty( 'allowedMethods'   )->setValue( $middleware , $allowedMethods   ) ;
        $ref->getProperty( 'allowedOrigins'   )->setValue( $middleware , $allowedOrigins   ) ;
        $ref->getProperty( 'enabled'          )->setValue( $middleware , $enabled          ) ;
        $ref->getProperty( 'exposedHeaders'   )->setValue( $middleware , $exposedHeaders   ) ;
        $ref->getProperty( 'maxAge'           )->setValue( $middleware , $maxAge           ) ;

        return $middleware ;
    }

    /**
     * Creates a mock request handler that returns a response with the
     * given status code.
     */
    private function createHandler( int $status = 200 ) :RequestHandlerInterface
    {
        $handler = $this->createMock( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( $status ) ) ;

        return $handler ;
    }

    /**
     * Creates a request with the given method, optional Origin and
     * optional preflight headers.
     */
    private function createRequest
    (
        string  $method                = 'GET' ,
        ?string $origin                = null ,
        ?string $requestMethodHeader   = null ,
        ?string $requestHeadersHeader  = null ,
    )
    :ServerRequestInterface
    {
        $request = ( new ServerRequestFactory() )->createServerRequest( $method , '/test' ) ;

        if ( $origin !== null )
        {
            $request = $request->withHeader( HttpHeader::ORIGIN , $origin ) ;
        }

        if ( $requestMethodHeader !== null )
        {
            $request = $request->withHeader( HttpHeader::ACCESS_CONTROL_REQUEST_METHOD , $requestMethodHeader ) ;
        }

        if ( $requestHeadersHeader !== null )
        {
            $request = $request->withHeader( HttpHeader::ACCESS_CONTROL_REQUEST_HEADERS , $requestHeadersHeader ) ;
        }

        return $request ;
    }

    // =========================================================================
    // Kill switch — enabled = false
    // =========================================================================

    public function testDisabledMiddlewarePassesRequestThroughUntouched() :void
    {
        $middleware = $this->createMiddleware( enabled: false , allowedOrigins: [ 'https://app.example.com' ] , allowCredentials: true ) ;

        $response = $middleware->process
        (
            $this->createRequest( 'GET' , 'https://app.example.com' ) ,
            $this->createHandler() ,
        ) ;

        $this->assertEquals( 200 , $response->getStatusCode() ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::ACCESS_CONTROL_ALLOW_ORIGIN      ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::ACCESS_CONTROL_ALLOW_METHODS     ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::ACCESS_CONTROL_ALLOW_HEADERS     ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::ACCESS_CONTROL_ALLOW_CREDENTIALS ) ) ;
    }

    // =========================================================================
    // Non-CORS request (no Origin header) — pass through
    // =========================================================================

    public function testNonCorsRequestGetsNoCorsHeader() :void
    {
        $middleware = $this->createMiddleware( allowedOrigins: [ 'https://app.example.com' ] ) ;

        // GET without Origin header is not a CORS request.
        $response = $middleware->process( $this->createRequest( 'GET' ) , $this->createHandler() ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::ACCESS_CONTROL_ALLOW_ORIGIN ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::VARY                       ) ) ;
    }

    // =========================================================================
    // Allowlist behaviour
    // =========================================================================

    public function testAllowedOriginInListIsEchoed() :void
    {
        $middleware = $this->createMiddleware( allowedOrigins: [ 'https://app.example.com' , 'https://admin.example.com' ] ) ;

        $response = $middleware->process
        (
            $this->createRequest( 'GET' , 'https://admin.example.com' ) ,
            $this->createHandler() ,
        ) ;

        $this->assertSame( 'https://admin.example.com' , $response->getHeaderLine( HttpHeader::ACCESS_CONTROL_ALLOW_ORIGIN ) ) ;
    }

    public function testDisallowedOriginGetsNoCorsHeader() :void
    {
        $middleware = $this->createMiddleware( allowedOrigins: [ 'https://app.example.com' ] ) ;

        $response = $middleware->process
        (
            $this->createRequest( 'GET' , 'https://evil.example.com' ) ,
            $this->createHandler() ,
        ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::ACCESS_CONTROL_ALLOW_ORIGIN ) ) ;
    }

    public function testVaryOriginIsAddedWithAllowlist() :void
    {
        $middleware = $this->createMiddleware( allowedOrigins: [ 'https://app.example.com' ] ) ;

        $response = $middleware->process
        (
            $this->createRequest( 'GET' , 'https://app.example.com' ) ,
            $this->createHandler() ,
        ) ;

        $this->assertStringContainsString( 'Origin' , $response->getHeaderLine( HttpHeader::VARY ) ) ;
    }

    public function testVaryOriginNotDuplicatedWhenAlreadyPresent() :void
    {
        // Handler already stamped Vary: Origin (e.g. upstream content negotiation).
        // The Cors helper must add it idempotently — not duplicate it.
        $handler = $this->createMock( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn
        (
            ( new Response( 200 ) )->withHeader( HttpHeader::VARY , 'Origin' )
        ) ;

        $middleware = $this->createMiddleware( allowedOrigins: [ 'https://app.example.com' ] ) ;

        $response = $middleware->process
        (
            $this->createRequest( 'GET' , 'https://app.example.com' ) ,
            $handler ,
        ) ;

        // Vary header should contain Origin exactly once (no duplication).
        $varyLine = $response->getHeaderLine( HttpHeader::VARY ) ;
        $this->assertSame( 1 , substr_count( $varyLine , 'Origin' ) ) ;
    }

    public function testWildcardOriginEmitsNoVary() :void
    {
        $middleware = $this->createMiddleware( allowedOrigins: '*' ) ;

        $response = $middleware->process
        (
            $this->createRequest( 'GET' , 'https://anyone.example.com' ) ,
            $this->createHandler() ,
        ) ;

        $this->assertSame( '*' , $response->getHeaderLine( HttpHeader::ACCESS_CONTROL_ALLOW_ORIGIN ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::VARY ) ) ;
    }

    // =========================================================================
    // `*` + credentials guard — vendor helper throws
    // =========================================================================

    public function testWildcardWithCredentialsThrows() :void
    {
        $middleware = $this->createMiddleware
        (
            allowedOrigins   : '*' ,
            allowCredentials : true ,
        ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $middleware->process
        (
            $this->createRequest( 'GET' , 'https://app.example.com' ) ,
            $this->createHandler() ,
        ) ;
    }

    // =========================================================================
    // Preflight (OPTIONS + Access-Control-Request-Method)
    // =========================================================================

    public function testPreflightShortCircuitedWith204() :void
    {
        $middleware = $this->createMiddleware
        (
            allowedOrigins : [ 'https://app.example.com' ] ,
            allowedMethods : [ HttpMethod::GET , HttpMethod::POST , HttpMethod::DELETE ] ,
        ) ;

        $response = $middleware->process
        (
            $this->createRequest( HttpMethod::OPTIONS , 'https://app.example.com' , HttpMethod::DELETE ) ,
            $this->createHandler( 200 ) ,
        ) ;

        // OPTIONS short-circuits to 204 No Content (handler not invoked).
        $this->assertEquals( 204 , $response->getStatusCode() ) ;
    }

    public function testPreflightCarriesAllowMethods() :void
    {
        $middleware = $this->createMiddleware
        (
            allowedOrigins : [ 'https://app.example.com' ] ,
            allowedMethods : [ HttpMethod::GET , HttpMethod::POST , HttpMethod::DELETE ] ,
        ) ;

        $response = $middleware->process
        (
            $this->createRequest( HttpMethod::OPTIONS , 'https://app.example.com' , HttpMethod::DELETE ) ,
            $this->createHandler() ,
        ) ;

        $allowMethods = $response->getHeaderLine( HttpHeader::ACCESS_CONTROL_ALLOW_METHODS ) ;
        $this->assertStringContainsString( HttpMethod::GET    , $allowMethods ) ;
        $this->assertStringContainsString( HttpMethod::POST   , $allowMethods ) ;
        $this->assertStringContainsString( HttpMethod::DELETE , $allowMethods ) ;
    }

    public function testPreflightCarriesAllowHeaders() :void
    {
        $middleware = $this->createMiddleware
        (
            allowedOrigins : [ 'https://app.example.com' ] ,
            allowedMethods : [ HttpMethod::GET ] ,
            allowedHeaders : [ HttpHeader::AUTHORIZATION , HttpHeader::CONTENT_TYPE ] ,
        ) ;

        $response = $middleware->process
        (
            $this->createRequest( HttpMethod::OPTIONS , 'https://app.example.com' , HttpMethod::GET , HttpHeader::AUTHORIZATION ) ,
            $this->createHandler() ,
        ) ;

        $allowHeaders = $response->getHeaderLine( HttpHeader::ACCESS_CONTROL_ALLOW_HEADERS ) ;
        $this->assertStringContainsString( HttpHeader::AUTHORIZATION , $allowHeaders ) ;
        $this->assertStringContainsString( HttpHeader::CONTENT_TYPE  , $allowHeaders ) ;
    }

    public function testPreflightCarriesMaxAge() :void
    {
        $middleware = $this->createMiddleware
        (
            allowedOrigins : [ 'https://app.example.com' ] ,
            allowedMethods : [ HttpMethod::GET ] ,
            maxAge         : 600 ,
        ) ;

        $response = $middleware->process
        (
            $this->createRequest( HttpMethod::OPTIONS , 'https://app.example.com' , HttpMethod::GET ) ,
            $this->createHandler() ,
        ) ;

        $this->assertSame( '600' , $response->getHeaderLine( HttpHeader::ACCESS_CONTROL_MAX_AGE ) ) ;
    }

    // =========================================================================
    // Credentials & exposed headers
    // =========================================================================

    public function testCredentialsHeaderEmittedWhenAllowed() :void
    {
        $middleware = $this->createMiddleware
        (
            allowedOrigins   : [ 'https://app.example.com' ] ,
            allowCredentials : true ,
        ) ;

        $response = $middleware->process
        (
            $this->createRequest( 'GET' , 'https://app.example.com' ) ,
            $this->createHandler() ,
        ) ;

        $this->assertSame( 'true' , $response->getHeaderLine( HttpHeader::ACCESS_CONTROL_ALLOW_CREDENTIALS ) ) ;
    }

    public function testExposedHeadersEmittedWhenConfigured() :void
    {
        $middleware = $this->createMiddleware
        (
            allowedOrigins : [ 'https://app.example.com' ] ,
            exposedHeaders : [ 'X-Request-Id' , 'X-Total-Count' ] ,
        ) ;

        $response = $middleware->process
        (
            $this->createRequest( 'GET' , 'https://app.example.com' ) ,
            $this->createHandler() ,
        ) ;

        $exposed = $response->getHeaderLine( HttpHeader::ACCESS_CONTROL_EXPOSE_HEADERS ) ;
        $this->assertStringContainsString( 'X-Request-Id'  , $exposed ) ;
        $this->assertStringContainsString( 'X-Total-Count' , $exposed ) ;
    }
}
