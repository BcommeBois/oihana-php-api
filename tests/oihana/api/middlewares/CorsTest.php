<?php

namespace tests\oihana\api\middlewares ;

use InvalidArgumentException ;

use oihana\api\middlewares\Cors ;

use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use ReflectionClass ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;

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
    public function testTheConstructorReadsItsSettings() :void
    {
        $middleware = new Cors
        (
            ControllerContainer::create() ,
            [
                Cors::ALLOW_CREDENTIALS => true ,
                Cors::ALLOWED_HEADERS   => [ 'X-Request-Id' , 3 ] ,
                Cors::ALLOWED_METHODS   => [ 'GET' ] ,
                Cors::ALLOWED_ORIGINS   => [ 'https://app.example.com' , 5 ] ,
                Cors::ENABLED           => false ,
                Cors::EXPOSED_HEADERS   => [ 'X-Total-Count' ] ,
                Cors::MAX_AGE           => 600 ,
                Cors::PUBLIC_PATHS      => [ '/files/' , 'files/' , '/' , '//' , '' , 5 , [ '/nested/' ] , '/public/' ] ,
            ]
        ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertTrue( $read( 'allowCredentials' ) ) ;
        $this->assertSame( [ 'X-Request-Id' ] , $read( 'allowedHeaders' ) ) ;
        $this->assertSame( [ 'GET' ] , $read( 'allowedMethods' ) ) ;
        $this->assertSame( [ 'https://app.example.com' ] , $read( 'allowedOrigins' ) ) ;
        $this->assertFalse( $read( 'enabled' ) ) ;
        $this->assertSame( [ 'X-Total-Count' ] , $read( 'exposedHeaders' ) ) ;
        $this->assertSame( 600 , $read( 'maxAge' ) ) ;
        $this->assertSame( [ '/files/' , '/public/' ] , $read( 'publicPaths' ) , 'a path only, and never the whole API' ) ;
    }

    public function testMistypedSettingsFallBackOnTheDefaults() :void
    {
        $middleware = new Cors
        (
            ControllerContainer::create() ,
            [
                Cors::ALLOW_CREDENTIALS => 'yes' ,
                Cors::ALLOWED_HEADERS   => 'X-Request-Id' ,
                Cors::ALLOWED_METHODS   => 'GET' ,
                Cors::ENABLED           => 'no' ,
                Cors::EXPOSED_HEADERS   => 'X-Total-Count' ,
                Cors::MAX_AGE           => '600' ,
                Cors::PUBLIC_PATHS      => '/files/' ,
            ]
        ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertFalse( $read( 'allowCredentials' ) ) ;
        $this->assertSame( [] , $read( 'allowedHeaders' ) ) ;
        $this->assertSame( [] , $read( 'allowedMethods' ) ) ;
        $this->assertNull( $read( 'allowedOrigins' ) ) ;
        $this->assertTrue( $read( 'enabled' ) ) ;
        $this->assertSame( [] , $read( 'exposedHeaders' ) ) ;
        $this->assertSame( 0 , $read( 'maxAge' ) ) ;
        $this->assertSame( [] , $read( 'publicPaths' ) ) ;
    }

    /**
     * The allowed origins : one origin, a list, or nothing — an empty string or any
     * other value allows none.
     */
    public function testTheAllowedOriginsAreReadAsOneOriginOrAList() :void
    {
        foreach( [ [ 'https://app.example.com' , 'https://app.example.com' ] , [ '' , null ] , [ 42 , null ] ] as [ $value , $expected ] )
        {
            $middleware = new Cors( ControllerContainer::create() , [ Cors::ALLOWED_ORIGINS => $value ] ) ;

            $this->assertSame( $expected , new ReflectionClass( $middleware )->getProperty( 'allowedOrigins' )->getValue( $middleware ) , var_export( $value , true ) ) ;
        }
    }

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
     * @param list<string>             $publicPaths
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
        array            $publicPaths      = [] ,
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
        $ref->getProperty( 'publicPaths'      )->setValue( $middleware , $publicPaths      ) ;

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
     * Creates a request with the given method, optional Origin,
     * optional preflight headers and path.
     */
    private function createRequest
    (
        string  $method                = 'GET' ,
        ?string $origin                = null ,
        ?string $requestMethodHeader   = null ,
        ?string $requestHeadersHeader  = null ,
        string  $path                  = '/test' ,
    )
    :ServerRequestInterface
    {
        $request = ( new ServerRequestFactory() )->createServerRequest( $method , $path ) ;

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

    public function testNonCorsRequestOnlyGetsVary() :void
    {
        $middleware = $this->createMiddleware( allowedOrigins: [ 'https://app.example.com' ] ) ;

        // GET without Origin header is not a CORS request. A browser may keep the
        // response : Vary tells it not to use it again for a page that sends an origin.
        $response = $middleware->process( $this->createRequest( 'GET' ) , $this->createHandler() ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::ACCESS_CONTROL_ALLOW_ORIGIN ) ) ;
        $this->assertSame( HttpHeader::ORIGIN , $response->getHeaderLine( HttpHeader::VARY ) ) ;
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

    public function testDisallowedOriginOnlyGetsVary() :void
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
    // Public paths
    // =========================================================================

    /**
     * Any site reads a public path, without credentials, and the response is the same for everyone : the one a
     * browser keeps for a page that sends no origin serves another page that sends one.
     */
    public function testAPublicPathIsReadByAnySiteWithoutCredentials() :void
    {
        $middleware = $this->createMiddleware
        (
            allowedOrigins   : [ 'https://app.example.com' ] ,
            allowCredentials : true ,
            publicPaths      : [ '/files/' ] ,
        ) ;

        foreach( [ null , 'https://anyone.example.com' , 'https://app.example.com' ] as $origin )
        {
            $response = $middleware->process
            (
                $this->createRequest( HttpMethod::GET , $origin , path: '/files/12' ) ,
                $this->createHandler() ,
            ) ;

            $this->assertSame( [ HttpHeader::ACCESS_CONTROL_ALLOW_ORIGIN => [ '*' ] ] , $response->getHeaders() , $origin ?? 'no origin' ) ;
        }
    }

    /**
     * An error on a public path says why to the site that asked : its script reads the status.
     */
    public function testAnErrorOnAPublicPathIsReadByAnySite() :void
    {
        $response = $this->createMiddleware( allowedOrigins: [ 'https://app.example.com' ] , publicPaths: [ '/files/' ] )->process
        (
            $this->createRequest( HttpMethod::GET , 'https://anyone.example.com' , path: '/files/404' ) ,
            $this->createHandler( HttpStatusCode::NOT_FOUND ) ,
        ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $response->getStatusCode() ) ;
        $this->assertSame( '*' , $response->getHeaderLine( HttpHeader::ACCESS_CONTROL_ALLOW_ORIGIN ) ) ;
    }

    /**
     * Every other path keeps the list of origins, even when it holds the public path further on.
     */
    public function testTheOtherPathsKeepTheAllowlist() :void
    {
        $middleware = $this->createMiddleware
        (
            allowedOrigins   : [ 'https://app.example.com' ] ,
            allowCredentials : true ,
            publicPaths      : [ '/files/' ] ,
        ) ;

        foreach( [ '/medias/12/content' , '/files' , '/filesystem' , '/links/files/12' , '/FILES/12' ] as $path )
        {
            $refused = $middleware->process( $this->createRequest( HttpMethod::GET , 'https://anyone.example.com' , path: $path ) , $this->createHandler() ) ;
            $allowed = $middleware->process( $this->createRequest( HttpMethod::GET , 'https://app.example.com'    , path: $path ) , $this->createHandler() ) ;

            $this->assertFalse( $refused->hasHeader( HttpHeader::ACCESS_CONTROL_ALLOW_ORIGIN ) , $path ) ;
            $this->assertSame( 'https://app.example.com' , $allowed->getHeaderLine( HttpHeader::ACCESS_CONTROL_ALLOW_ORIGIN      ) , $path ) ;
            $this->assertSame( 'true'                    , $allowed->getHeaderLine( HttpHeader::ACCESS_CONTROL_ALLOW_CREDENTIALS ) , $path ) ;
        }
    }

    public function testThePreflightOfAPublicPathAnswersAnySite() :void
    {
        $response = $this->createMiddleware
        (
            allowedOrigins   : [ 'https://app.example.com' ] ,
            allowedMethods   : [ HttpMethod::GET ] ,
            allowCredentials : true ,
            publicPaths      : [ '/files/' ] ,
        )
        ->process
        (
            $this->createRequest( HttpMethod::OPTIONS , 'https://anyone.example.com' , HttpMethod::GET , path: '/files/12' ) ,
            $this->createHandler() ,
        ) ;

        $this->assertSame( HttpStatusCode::NO_CONTENT , $response->getStatusCode() ) ;
        $this->assertSame( '*'             , $response->getHeaderLine( HttpHeader::ACCESS_CONTROL_ALLOW_ORIGIN  ) ) ;
        $this->assertSame( HttpMethod::GET , $response->getHeaderLine( HttpHeader::ACCESS_CONTROL_ALLOW_METHODS ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::ACCESS_CONTROL_ALLOW_CREDENTIALS ) ) ;
    }

    public function testTheKillSwitchClosesThePublicPathsToo() :void
    {
        $response = $this->createMiddleware( enabled: false , publicPaths: [ '/files/' ] )->process
        (
            $this->createRequest( HttpMethod::GET , 'https://anyone.example.com' , path: '/files/12' ) ,
            $this->createHandler() ,
        ) ;

        $this->assertSame( [] , $response->getHeaders() ) ;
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
