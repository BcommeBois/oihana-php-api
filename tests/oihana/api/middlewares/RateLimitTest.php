<?php

namespace tests\oihana\api\middlewares;

use Memcached;

use oihana\api\middlewares\ClientIp;
use oihana\api\auth\m2m\ServiceCall;
use oihana\api\middlewares\RateLimit;
use oihana\arango\models\Documents;
use oihana\enums\http\AuthScheme;
use oihana\enums\http\HttpHeader;
use oihana\enums\Output;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Server\RequestHandlerInterface;

use ReflectionClass;
use ReflectionMethod;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Psr7\Stream;

use RuntimeException;

use tests\oihana\api\controllers\ControllerContainer;

/**
 * Tests for the RateLimit middleware.
 *
 * Uses reflection to bypass the DI-heavy constructor and inject
 * a mocked Memcached client for deterministic counter behavior.
 */
#[CoversClass( RateLimit::class )]
#[AllowMockObjectsWithoutExpectations]
class RateLimitTest extends TestCase
{
    public function testTheConstructorReadsItsSettingsAndItsServices() :void
    {
        $memcached = $this->createStub( Memcached::class ) ;
        $call      = new ServiceCall() ;

        $middleware = new RateLimit
        (
            ControllerContainer::create( [ 'cache' => $memcached , 'service.call' => $call ] ) ,
            [
                RateLimit::MEMCACHED         => 'cache' ,
                RateLimit::AUTH_PATHS        => [ '/auth/*' ] ,
                RateLimit::ENABLED           => 1 ,
                RateLimit::PUBLIC_AUTH_PATHS => [ '/password-reset' ] ,
                RateLimit::RULES             => [ RateLimit::RULE_DEFAULT => [ RateLimit::LIMIT => 10 , RateLimit::WINDOW => 60 ] ] ,
                RateLimit::SERVICE_CALL      => 'service.call' ,
            ]
        ) ;

        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertSame( $memcached , $read( 'memcached' ) ) ;
        $this->assertSame( [ '/auth/*' ] , $read( 'authPaths' ) ) ;
        $this->assertTrue( $read( 'enabled' ) ) ;
        $this->assertSame( [ '/password-reset' ] , $read( 'publicAuthPaths' ) ) ;
        $this->assertSame( [ RateLimit::RULE_DEFAULT => [ RateLimit::LIMIT => 10 , RateLimit::WINDOW => 60 ] ] , $read( 'rateLimitRules' ) ) ;
        $this->assertSame( $call , $read( 'serviceCall' ) ) ;
    }

    public function testWithoutSettingsTheConstructorLimitsNothing() :void
    {
        $middleware = new RateLimit( ControllerContainer::create() , [ RateLimit::SERVICE_CALL => 'missing' ] ) ;

        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertFalse( $read( 'enabled' ) ) ;
        $this->assertSame( [] , $read( 'rateLimitRules' ) ) ;
        $this->assertNull( $read( 'serviceCall' ) ) ;
    }

    /**
     * A body the e-mail cannot be read from — not readable, not JSON, empty, an e-mail
     * that is not a string — counts on the address only : the quota of one e-mail never trips.
     */
    public function testABodyWithoutAReadableEmailOnlyCountsTheAddress() :void
    {
        $writeOnly = new Stream( fopen( 'php://output' , 'w' ) ) ;

        $requests =
        [
            'not readable'           => fn() => $this->createJsonRequest()->withBody( $writeOnly ) ,
            'not JSON'               => function()
            {
                $request = ( new ServerRequestFactory() )->createServerRequest( 'POST' , '/password-reset' ) ;
                $request->getBody()->write( 'email=alice@example.com' ) ;
                $request->getBody()->rewind() ;
                return $request->withAttribute( ClientIp::ATTRIBUTE , '127.0.0.1' ) ;
            } ,
            'an empty body'          => fn() => ( new ServerRequestFactory() )->createServerRequest( 'POST' , '/password-reset' )->withAttribute( ClientIp::ATTRIBUTE , '127.0.0.1' ) ,
            'an e-mail not a string' => fn() => $this->createJsonRequest( body: [ 'email' => 42 ] ) ,
        ] ;

        foreach( $requests as $case => $request )
        {
            $this->store = [] ;

            $middleware = $this->createMiddleware
            (
                rules:
                [
                    RateLimit::RULE_PUBLIC_AUTH =>
                    [
                        RateLimit::IP    => [ RateLimit::LIMIT => 10 , RateLimit::WINDOW => 60  ] ,
                        RateLimit::EMAIL => [ RateLimit::LIMIT => 1  , RateLimit::WINDOW => 300 ] ,
                    ] ,
                ] ,
                publicAuthPaths: [ '/password-reset' ]
            ) ;

            foreach( [ 1 , 2 ] as $time )
            {
                $this->assertSame( 200 , $middleware->process( $request() , $this->createHandler() )->getStatusCode() , "$case, call $time" ) ;
            }
        }
    }

    public function testM2MASubThatIsNotAStringFallsBackToIpKeyed() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware( servicesModel: $fixture->mock ) ;

        $result = $middleware->process( $this->createBearerRequest( $this->forgeJwt([ 'sub' => 42 ]) ) , $this->createHandler() ) ;

        $this->assertEquals( '50' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
        $this->assertSame( 0 , $fixture->callCount ) ;
    }

    /**
     * Services that cannot be read leave the caller on the bucket of its address, and the
     * miss is cached like an unknown service.
     */
    public function testM2MServicesThatCannotBeReadFallBackToIpKeyed() :void
    {
        $services = $this->createMock( Documents::class ) ;
        $services->expects( $this->once() )->method( 'get' )->willThrowException( new RuntimeException( 'Arango down' ) ) ;

        $middleware = $this->createMiddleware( servicesModel: $services ) ;
        $request    = $this->createBearerRequest( $this->forgeJwt([ 'sub' => 'service-sub-A' ]) ) ;

        $this->assertEquals( '50' , $middleware->process( $request , $this->createHandler() )->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
        $this->assertEquals( '50' , $middleware->process( $request , $this->createHandler() )->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) , 'the second call is answered by the cache' ) ;
    }

    /**
     * In-memory counter storage simulating Memcached.
     */
    private array $store = [] ;

    /**
     * Every Memcached call the middleware made, as `[ method , key ]`.
     *
     * @var array<int,array{0:string,1:string}>
     */
    private array $calls = [] ;

    /**
     * How many upcoming `add()` calls lose a race : another worker creates the
     * counter just before, so `add()` answers `false`.
     */
    private int $addLoses = 0 ;

    /**
     * Creates a RateLimit middleware with the given configuration.
     */
    private function createMiddleware
    (
        bool       $enabled         = true ,
        array      $rules           = []   ,
        array      $authPaths       = []   ,
        array      $publicAuthPaths = []   ,
        ?Documents $servicesModel   = null ,
        ?ServiceCall $serviceCall   = null
    )
    :RateLimit
    {
        $defaultRules =
        [
            RateLimit::RULE_DEFAULT => [ RateLimit::LIMIT => 100  , RateLimit::WINDOW => 60 ] ,
            RateLimit::RULE_AUTH    => [ RateLimit::LIMIT => 5    , RateLimit::WINDOW => 60 ] ,
            RateLimit::RULE_WRITE   => [ RateLimit::LIMIT => 10   , RateLimit::WINDOW => 60 ] ,
            RateLimit::RULE_READ    => [ RateLimit::LIMIT => 50   , RateLimit::WINDOW => 60 ] ,
            RateLimit::RULE_M2M     => [ RateLimit::LIMIT => 5000 , RateLimit::WINDOW => 60 ] ,
        ] ;

        // Mock Memcached with in-memory store
        $memcached = $this->createMock( Memcached::class ) ;

        $memcached->method( 'get' )->willReturnCallback
        (
            function( string $key ) :mixed
            {
                $this->calls[] = [ 'get' , $key ] ;
                return $this->store[ $key ] ?? false ;
            }
        ) ;

        $memcached->method( 'set' )->willReturnCallback
        (
            function( string $key , $value ) :bool
            {
                $this->calls[] = [ 'set' , $key ] ;
                $this->store[ $key ] = $value ;
                return true ;
            }
        ) ;

        // Like the real client : incrementing an absent key answers false, it creates nothing.
        $memcached->method( 'increment' )->willReturnCallback
        (
            function( string $key ) :int|false
            {
                $this->calls[] = [ 'increment' , $key ] ;

                if( !isset( $this->store[ $key ] ) )
                {
                    return false ;
                }

                return ++$this->store[ $key ] ;
            }
        ) ;

        // Atomic creation : only the first caller wins ; a lost race leaves the other worker's cell behind.
        $memcached->method( 'add' )->willReturnCallback
        (
            function( string $key , $value ) :bool
            {
                $this->calls[] = [ 'add' , $key ] ;

                if( $this->addLoses > 0 )
                {
                    $this->addLoses-- ;
                    $this->store[ $key ] = 1 ;
                    return false ;
                }

                if( isset( $this->store[ $key ] ) )
                {
                    return false ;
                }

                $this->store[ $key ] = $value ;
                return true ;
            }
        ) ;

        $ref        = new ReflectionClass( RateLimit::class ) ;
        $middleware  = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'memcached'       )->setValue( $middleware , $memcached       ) ;
        $ref->getProperty( 'enabled'         )->setValue( $middleware , $enabled         ) ;
        $ref->getProperty( 'rateLimitRules'  )->setValue( $middleware , !empty( $rules ) ? $rules : $defaultRules ) ;
        $ref->getProperty( 'authPaths'       )->setValue( $middleware , $authPaths       ) ;
        $ref->getProperty( 'publicAuthPaths' )->setValue( $middleware , $publicAuthPaths ) ;
        $ref->getProperty( 'servicesModel'   )->setValue( $middleware , $servicesModel   ) ;
        $ref->getProperty( 'serviceCall'     )->setValue( $middleware , $serviceCall     ) ;

        return $middleware ;
    }

    /**
     * Forges a JWT with the given claim set, header `{"alg":"none"}`, and a
     * placeholder signature. The middleware decodes the payload without
     * signature verification (full crypto check belongs to CheckJwtAuthentication),
     * so a forged token is enough to exercise the M2M discrimination path.
     */
    private function forgeJwt( array $claims ) :string
    {
        $b64 = fn( string $raw ) :string => rtrim( strtr( base64_encode( $raw ) , '+/' , '-_' ) , '=' ) ;
        $header  = $b64( json_encode([ 'alg' => 'none' , 'typ' => 'JWT' ]) ) ;
        $payload = $b64( json_encode( $claims ) ) ;
        return "$header.$payload.signature" ;
    }

    /**
     * Creates a request carrying a Bearer header with the given JWT.
     */
    private function createBearerRequest
    (
        string $jwt    ,
        string $method = 'GET'       ,
        string $path   = '/test'     ,
        string $ip     = '127.0.0.1'
    )
    :\Psr\Http\Message\ServerRequestInterface
    {
        $request = ( new ServerRequestFactory() )->createServerRequest( $method , $path , [ 'REMOTE_ADDR' => $ip ] ) ;
        return $request->withAttribute( ClientIp::ATTRIBUTE , $ip )
                       ->withHeader( HttpHeader::AUTHORIZATION , AuthScheme::prefix( AuthScheme::BEARER ) . $jwt ) ;
    }

    /**
     * Creates a fake services model — an anonymous class extending `Documents`
     * with a no-op constructor and a hand-rolled `get()` override.
     *
     * PHPUnit's `createMock(Documents::class)` cannot generate a double for
     * this class because one of the parent traits exposes a method with a
     * signature the PHPUnit mock generator refuses to re-declare. A real
     * subclass bypasses the issue — PHP only inherits the parent methods
     * rather than re-emitting them via eval().
     *
     * `$fixture->mock`      → the model to inject into the middleware.
     * `$fixture->callCount` → asserts that the cache short-circuits a
     *                         second call for the same sub.
     */
    private function createServicesModelFixture( array $subToServiceKey ) :object
    {
        $fixture            = new \stdClass() ;
        $fixture->callCount = 0 ;
        $fixture->mock      = new class( $subToServiceKey , $fixture ) extends Documents
        {
            public function __construct
            (
                private array  $subToServiceKey ,
                private object $fixture
            )
            {
                // no-op : Documents parent constructor would require DI
            }

            public function get( array $init = [] ) :?object
            {
                $this->fixture->callCount++ ;
                $sub = $init[ 'value' ] ?? null ;

                if( !is_string( $sub ) || !array_key_exists( $sub , $this->subToServiceKey ) )
                {
                    return null ;
                }

                $service       = new \stdClass() ;
                $service->_key = $this->subToServiceKey[ $sub ] ;
                return $service ;
            }
        } ;

        return $fixture ;
    }

    /**
     * Creates a request with a JSON body (for publicAuth tests).
     */
    private function createJsonRequest
    (
        string $method = 'POST' ,
        string $path   = '/password-reset' ,
        string $ip     = '127.0.0.1' ,
        array  $body   = []
    )
    :\Psr\Http\Message\ServerRequestInterface
    {
        $request = ( new ServerRequestFactory() )->createServerRequest( $method , $path , [ 'REMOTE_ADDR' => $ip ] ) ;

        $request->getBody()->write( json_encode( $body ) ) ;
        $request->getBody()->rewind() ;

        return $request->withAttribute( ClientIp::ATTRIBUTE , $ip )
                       ->withHeader( HttpHeader::CONTENT_TYPE , 'application/json' ) ;
    }

    /**
     * Creates a mock request handler that returns 200 OK.
     */
    private function createHandler() :RequestHandlerInterface
    {
        $handler = $this->createMock( RequestHandlerInterface::class ) ;

        $handler->method( 'handle' )->willReturn( new Response( 200 ) ) ;

        return $handler ;
    }

    /**
     * Creates a request with the given method, path, and optional IP.
     */
    private function createRequest( string $method = 'GET' , string $path = '/test' , string $ip = '127.0.0.1' ) :mixed
    {
        $request = ( new ServerRequestFactory() )->createServerRequest( $method , $path , [ 'REMOTE_ADDR' => $ip ] ) ;

        return $request->withAttribute( ClientIp::ATTRIBUTE , $ip ) ;
    }

    // =========================================================================
    // Disabled
    // =========================================================================

    public function testDisabledMiddlewarePassesThrough() :void
    {
        $middleware = $this->createMiddleware( enabled: false ) ;

        $result = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
        $this->assertFalse( $result->hasHeader( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
    }

    // =========================================================================
    // Headers
    // =========================================================================

    public function testResponseContainsRateLimitHeaders() :void
    {
        $middleware = $this->createMiddleware() ;

        $result = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
        $this->assertTrue( $result->hasHeader( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
        $this->assertTrue( $result->hasHeader( HttpHeader::X_RATELIMIT_REMAINING ) ) ;
        $this->assertTrue( $result->hasHeader( HttpHeader::X_RATELIMIT_RESET ) ) ;
    }

    public function testRemainingDecrementsOnEachRequest() :void
    {
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_READ => [ RateLimit::LIMIT => 5 , RateLimit::WINDOW => 60 ]
            ]
        ) ;

        $handler = $this->createHandler() ;
        $request = $this->createRequest() ;

        $result1 = $middleware->process( $request , $handler ) ;
        $result2 = $middleware->process( $request , $handler ) ;
        $result3 = $middleware->process( $request , $handler ) ;

        $remaining1 = (int) $result1->getHeaderLine( HttpHeader::X_RATELIMIT_REMAINING ) ;
        $remaining3 = (int) $result3->getHeaderLine( HttpHeader::X_RATELIMIT_REMAINING ) ;

        $this->assertGreaterThan( $remaining3 , $remaining1 ) ;
    }

    // =========================================================================
    // Atomic counters
    // =========================================================================

    public function testARequestIsCountedEvenWhenAnotherWorkerCreatedTheCounterFirst() :void
    {
        $middleware = $this->createMiddleware
        (
            rules: [ RateLimit::RULE_READ => [ RateLimit::LIMIT => 5 , RateLimit::WINDOW => 60 ] ]
        ) ;

        // Another worker creates the counter between our failed increment and our add.
        $this->addLoses = 1 ;

        $result = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        // Both requests are counted : 2 of 5, three left.
        $this->assertSame( '3' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_REMAINING ) ) ;
    }

    public function testASteadyCounterCostsOneRoundTrip() :void
    {
        $middleware = $this->createMiddleware() ;
        $handler    = $this->createHandler() ;

        $middleware->process( $this->createRequest() , $handler ) ;

        $this->calls = [] ;

        $middleware->process( $this->createRequest() , $handler ) ;

        $this->assertSame( [ 'increment' ] , array_column( $this->calls , 0 ) ) ;
    }

    // =========================================================================
    // 429 Too Many Requests
    // =========================================================================

    public function testExceedingLimitReturns429() :void
    {
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_READ => [ RateLimit::LIMIT => 3 , RateLimit::WINDOW => 60 ]
            ]
        ) ;

        $handler = $this->createHandler() ;
        $request = $this->createRequest() ;

        // Exhaust the limit
        $middleware->process( $request , $handler ) ; // 1
        $middleware->process( $request , $handler ) ; // 2
        $middleware->process( $request , $handler ) ; // 3

        // This should be blocked
        $result = $middleware->process( $request , $handler ) ;

        $this->assertEquals( 429 , $result->getStatusCode() ) ;
        $this->assertTrue( $result->hasHeader( HttpHeader::RETRY_AFTER ) ) ;
        $this->assertEquals( '0' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_REMAINING ) ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;

        $this->assertSame( 'rate_limited' , $body[ Output::REASON ] ?? null , 'The client routes on the reason, as the error conventions promise' ) ;
    }

    public function testRetryAfterIsNeverBelowOneSecond() :void
    {
        $method = new ReflectionMethod( RateLimit::class , 'tooManyRequests' ) ;

        $atTheEnd = $method->invoke( $this->createMiddleware() , 10 , time() ) ;
        $passed   = $method->invoke( $this->createMiddleware() , 10 , time() - 5 ) ;

        $this->assertSame( '1' , $atTheEnd->getHeaderLine( HttpHeader::RETRY_AFTER ) , 'The window ending this very second' ) ;
        $this->assertSame( '1' , $passed->getHeaderLine( HttpHeader::RETRY_AFTER ) , 'A window end already behind the clock' ) ;
    }

    // =========================================================================
    // Route type resolution
    // =========================================================================

    public function testAuthPathUsesAuthRule() :void
    {
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_AUTH => [ RateLimit::LIMIT => 2 , RateLimit::WINDOW => 60 ] ,
                RateLimit::RULE_READ => [ RateLimit::LIMIT => 100 , RateLimit::WINDOW => 60 ] ,
            ] ,
            authPaths: [ '/login' , '/callback' ]
        ) ;

        $handler = $this->createHandler() ;

        // Exhaust auth limit
        $middleware->process( $this->createRequest( 'GET' , '/login' ) , $handler ) ;
        $middleware->process( $this->createRequest( 'GET' , '/login' ) , $handler ) ;

        // 3rd request to auth path → 429
        $result = $middleware->process( $this->createRequest( 'GET' , '/login' ) , $handler ) ;

        $this->assertEquals( 429 , $result->getStatusCode() ) ;
    }

    public function testWriteMethodUsesWriteRule() :void
    {
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_WRITE => [ RateLimit::LIMIT => 2 , RateLimit::WINDOW => 60 ] ,
                RateLimit::RULE_READ  => [ RateLimit::LIMIT => 100 , RateLimit::WINDOW => 60 ] ,
            ]
        ) ;

        $handler = $this->createHandler() ;

        $middleware->process( $this->createRequest( 'POST' , '/roles' ) , $handler ) ;
        $middleware->process( $this->createRequest( 'POST' , '/roles' ) , $handler ) ;

        $result = $middleware->process( $this->createRequest( 'POST' , '/roles' ) , $handler ) ;

        $this->assertEquals( 429 , $result->getStatusCode() ) ;
    }

    public function testGetMethodUsesReadRule() :void
    {
        $middleware = $this->createMiddleware() ;

        $result = $middleware->process( $this->createRequest( 'GET' , '/products' ) , $this->createHandler() ) ;

        $this->assertEquals( '50' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
    }

    public function testRootInAuthPathsCapturesOnlyTheRoot() :void
    {
        // `[auth].passthrough` lists `/` for the public root page. Matched by prefix, it sent
        // every path of the API to the `auth` rule.
        $middleware = $this->createMiddleware( authPaths: [ '/' , '/login' ] ) ;

        $root     = $middleware->process( $this->createRequest( 'GET'  , '/'         ) , $this->createHandler() ) ;
        $products = $middleware->process( $this->createRequest( 'GET'  , '/products' ) , $this->createHandler() ) ;
        $roles    = $middleware->process( $this->createRequest( 'POST' , '/roles'    ) , $this->createHandler() ) ;

        $this->assertEquals( '5'  , $root->getHeaderLine    ( HttpHeader::X_RATELIMIT_LIMIT ) , 'the root itself stays on the auth rule' ) ;
        $this->assertEquals( '50' , $products->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) , 'a read elsewhere takes the read rule' ) ;
        $this->assertEquals( '10' , $roles->getHeaderLine   ( HttpHeader::X_RATELIMIT_LIMIT ) , 'a write elsewhere takes the write rule' ) ;
    }

    public function testAuthPathsAcceptThePassthroughPatterns() :void
    {
        $middleware = $this->createMiddleware( authPaths: [ '/webhooks/**' ] ) ;

        $result = $middleware->process( $this->createRequest( 'POST' , '/webhooks/zitadel/password-changed' ) , $this->createHandler() ) ;

        $this->assertEquals( '5' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
    }

    /**
     * The list of the authentication may name a method : the limit reads it as the authentication does.
     */
    public function testAPathMayNameItsMethod() :void
    {
        $middleware = $this->createMiddleware( publicAuthPaths: [ 'POST /password-reset' ] , authPaths: [ 'GET /callback' ] ) ;

        $limit = fn( string $method , string $path ) :string => $middleware->process( $this->createRequest( $method , $path ) , $this->createHandler() )->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) ;

        $this->assertSame   ( '5'  , $limit( 'GET'  , '/callback' ) , 'the auth rule' ) ;
        $this->assertSame   ( '10' , $limit( 'POST' , '/callback' ) , 'the write rule' ) ;
        $this->assertSame   ( '50' , $limit( 'GET'  , '/password-reset' ) , 'the read rule' ) ;
        $this->assertNotSame( '10' , $limit( 'POST' , '/password-reset' ) , 'the rule of the public authentication' ) ;
    }

    public function testPublicAuthPathsMatchExactly() :void
    {
        $middleware = $this->createMiddleware( publicAuthPaths: [ '/password-reset' ] ) ;

        $result = $middleware->process( $this->createJsonRequest( path: '/password-reset/unknown' ) , $this->createHandler() ) ;

        $this->assertEquals( '10' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) , 'a path below a public auth route is an ordinary write' ) ;
    }

    // =========================================================================
    // IP isolation
    // =========================================================================

    public function testDifferentIpsHaveSeparateLimits() :void
    {
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_READ => [ RateLimit::LIMIT => 2 , RateLimit::WINDOW => 60 ]
            ]
        ) ;

        $handler = $this->createHandler() ;

        // IP 1 exhausts limit
        $middleware->process( $this->createRequest( 'GET' , '/test' , '10.0.0.1' ) , $handler ) ;
        $middleware->process( $this->createRequest( 'GET' , '/test' , '10.0.0.1' ) , $handler ) ;

        $blocked = $middleware->process( $this->createRequest( 'GET' , '/test' , '10.0.0.1' ) , $handler ) ;

        // IP 2 still has quota
        $allowed = $middleware->process( $this->createRequest( 'GET' , '/test' , '10.0.0.2' ) , $handler ) ;

        $this->assertEquals( 429 , $blocked->getStatusCode() ) ;
        $this->assertEquals( 200 , $allowed->getStatusCode() ) ;
    }

    // =========================================================================
    // publicAuth rule — per-IP + per-email dual counter
    // =========================================================================

    public function testPublicAuthPathUsesPublicAuthRule() :void
    {
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_PUBLIC_AUTH =>
                [
                    RateLimit::IP    => [ RateLimit::LIMIT => 3 , RateLimit::WINDOW => 60  ] ,
                    RateLimit::EMAIL => [ RateLimit::LIMIT => 1 , RateLimit::WINDOW => 300 ] ,
                ] ,
            ] ,
            publicAuthPaths: [ '/password-reset' ]
        ) ;

        $handler = $this->createHandler() ;
        $request = $this->createJsonRequest( body: [ 'email' => 'alice@example.com' ] ) ;

        // First request passes.
        $result = $middleware->process( $request , $handler ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
        $this->assertSame( '3' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
    }

    public function testPublicAuthBlocksOnIpQuotaExcess() :void
    {
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_PUBLIC_AUTH =>
                [
                    RateLimit::IP    => [ RateLimit::LIMIT => 2 , RateLimit::WINDOW => 60  ] ,
                    RateLimit::EMAIL => [ RateLimit::LIMIT => 5 , RateLimit::WINDOW => 300 ] ,
                ] ,
            ] ,
            publicAuthPaths: [ '/password-reset' ]
        ) ;

        $handler = $this->createHandler() ;

        // Three different emails, same IP — IP quota should exhaust first.
        $middleware->process( $this->createJsonRequest( body: [ 'email' => 'a@example.com' ] ) , $handler ) ;
        $middleware->process( $this->createJsonRequest( body: [ 'email' => 'b@example.com' ] ) , $handler ) ;

        $blocked = $middleware->process( $this->createJsonRequest( body: [ 'email' => 'c@example.com' ] ) , $handler ) ;

        $this->assertEquals( 429 , $blocked->getStatusCode() ) ;
    }

    public function testPublicAuthBlocksOnEmailQuotaExcess() :void
    {
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_PUBLIC_AUTH =>
                [
                    RateLimit::IP    => [ RateLimit::LIMIT => 100 , RateLimit::WINDOW => 60  ] ,
                    RateLimit::EMAIL => [ RateLimit::LIMIT => 1   , RateLimit::WINDOW => 300 ] ,
                ] ,
            ] ,
            publicAuthPaths: [ '/password-reset' ]
        ) ;

        $handler = $this->createHandler() ;

        // Two different IPs, same email — email quota exhausts on the 2nd request.
        $middleware->process( $this->createJsonRequest( ip: '10.0.0.1' , body: [ 'email' => 'victim@example.com' ] ) , $handler ) ;

        $blocked = $middleware->process( $this->createJsonRequest( ip: '10.0.0.2' , body: [ 'email' => 'victim@example.com' ] ) , $handler ) ;

        $this->assertEquals( 429 , $blocked->getStatusCode() ) ;
    }

    public function testPublicAuthNormalisesEmailCase() :void
    {
        // Mixed-case emails hash to the same bucket (email addresses are
        // case-insensitive on the local part of most providers — we
        // conservatively normalise).
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_PUBLIC_AUTH =>
                [
                    RateLimit::IP    => [ RateLimit::LIMIT => 100 , RateLimit::WINDOW => 60  ] ,
                    RateLimit::EMAIL => [ RateLimit::LIMIT => 1   , RateLimit::WINDOW => 300 ] ,
                ] ,
            ] ,
            publicAuthPaths: [ '/password-reset' ]
        ) ;

        $handler = $this->createHandler() ;

        $middleware->process( $this->createJsonRequest( ip: '10.0.0.1' , body: [ 'email' => 'User@Example.com' ] ) , $handler ) ;

        $blocked = $middleware->process( $this->createJsonRequest( ip: '10.0.0.2' , body: [ 'email' => 'user@example.com' ] ) , $handler ) ;

        $this->assertEquals( 429 , $blocked->getStatusCode() ) ;
    }

    public function testPublicAuthMissingEmailOnlyAppliesIpQuota() :void
    {
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_PUBLIC_AUTH =>
                [
                    RateLimit::IP    => [ RateLimit::LIMIT => 10 , RateLimit::WINDOW => 60  ] ,
                    RateLimit::EMAIL => [ RateLimit::LIMIT => 1  , RateLimit::WINDOW => 300 ] ,
                ] ,
            ] ,
            publicAuthPaths: [ '/password-reset' ]
        ) ;

        $handler = $this->createHandler() ;

        // Body with no `email` — email counter is skipped, IP counter applies.
        $result = $middleware->process( $this->createJsonRequest( body: [ 'other' => 'value' ] ) , $handler ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
    }

    // =========================================================================
    // publicAuth rule — per-userId counter (invitations/accept-password)
    // =========================================================================

    public function testPublicAuthBlocksOnUserIdQuotaExcess() :void
    {
        // Two different IPs, same userId — userId quota exhausts on the 2nd request.
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_PUBLIC_AUTH =>
                [
                    RateLimit::IP      => [ RateLimit::LIMIT => 100 , RateLimit::WINDOW => 60  ] ,
                    RateLimit::USER_ID => [ RateLimit::LIMIT => 1   , RateLimit::WINDOW => 300 ] ,
                ] ,
            ] ,
            publicAuthPaths: [ '/invitations/accept-password' ]
        ) ;

        $handler = $this->createHandler() ;

        $middleware->process
        (
            $this->createJsonRequest
            (
                path: '/invitations/accept-password' ,
                ip:   '10.0.0.1' ,
                body: [ 'userId' => '370318091386618702' , 'verificationCode' => 'ABC123' , 'password' => 'P@ss' ]
            ) ,
            $handler
        ) ;

        $blocked = $middleware->process
        (
            $this->createJsonRequest
            (
                path: '/invitations/accept-password' ,
                ip:   '10.0.0.2' ,
                body: [ 'userId' => '370318091386618702' , 'verificationCode' => 'XYZ789' , 'password' => 'P@ss' ]
            ) ,
            $handler
        ) ;

        $this->assertEquals( 429 , $blocked->getStatusCode() ) ;
    }

    public function testPublicAuthDifferentUserIdsHaveSeparateLimits() :void
    {
        // Same IP, different userIds — userId counter does not bleed across users.
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_PUBLIC_AUTH =>
                [
                    RateLimit::IP      => [ RateLimit::LIMIT => 100 , RateLimit::WINDOW => 60  ] ,
                    RateLimit::USER_ID => [ RateLimit::LIMIT => 1   , RateLimit::WINDOW => 300 ] ,
                ] ,
            ] ,
            publicAuthPaths: [ '/invitations/accept-password' ]
        ) ;

        $handler = $this->createHandler() ;

        $first = $middleware->process
        (
            $this->createJsonRequest
            (
                path: '/invitations/accept-password' ,
                body: [ 'userId' => 'user-a' , 'verificationCode' => 'c' , 'password' => 'p' ]
            ) ,
            $handler
        ) ;

        $second = $middleware->process
        (
            $this->createJsonRequest
            (
                path: '/invitations/accept-password' ,
                body: [ 'userId' => 'user-b' , 'verificationCode' => 'c' , 'password' => 'p' ]
            ) ,
            $handler
        ) ;

        $this->assertEquals( 200 , $first->getStatusCode() ) ;
        $this->assertEquals( 200 , $second->getStatusCode() ) ;
    }

    public function testPublicAuthMissingUserIdOnlyAppliesIpQuota() :void
    {
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_PUBLIC_AUTH =>
                [
                    RateLimit::IP      => [ RateLimit::LIMIT => 10 , RateLimit::WINDOW => 60  ] ,
                    RateLimit::USER_ID => [ RateLimit::LIMIT => 1  , RateLimit::WINDOW => 300 ] ,
                ] ,
            ] ,
            publicAuthPaths: [ '/invitations/accept-password' ]
        ) ;

        $handler = $this->createHandler() ;

        // Body with no `userId` — userId counter is skipped, IP counter applies.
        $result = $middleware->process
        (
            $this->createJsonRequest
            (
                path: '/invitations/accept-password' ,
                body: [ 'other' => 'value' ]
            ) ,
            $handler
        ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
    }

    public function testPublicAuthEmailAndUserIdAreIndependent() :void
    {
        // Both email and userId are configured. A request carrying only email
        // exhausts the email counter without affecting the userId counter,
        // and vice-versa.
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_PUBLIC_AUTH =>
                [
                    RateLimit::IP      => [ RateLimit::LIMIT => 100 , RateLimit::WINDOW => 60  ] ,
                    RateLimit::EMAIL   => [ RateLimit::LIMIT => 1   , RateLimit::WINDOW => 300 ] ,
                    RateLimit::USER_ID => [ RateLimit::LIMIT => 1   , RateLimit::WINDOW => 300 ] ,
                ] ,
            ] ,
            publicAuthPaths: [ '/password-reset' , '/invitations/accept-password' ]
        ) ;

        $handler = $this->createHandler() ;

        // Exhaust email counter on /password-reset.
        $middleware->process
        (
            $this->createJsonRequest( path: '/password-reset' , body: [ 'email' => 'victim@example.com' ] ) ,
            $handler
        ) ;
        $blockedEmail = $middleware->process
        (
            $this->createJsonRequest( path: '/password-reset' , ip: '10.0.0.2' , body: [ 'email' => 'victim@example.com' ] ) ,
            $handler
        ) ;

        // userId-only request still passes — counter buckets are independent.
        $userOk = $middleware->process
        (
            $this->createJsonRequest
            (
                path: '/invitations/accept-password' ,
                ip:   '10.0.0.3' ,
                body: [ 'userId' => 'user-x' , 'verificationCode' => 'c' , 'password' => 'p' ]
            ) ,
            $handler
        ) ;

        $this->assertEquals( 429 , $blockedEmail->getStatusCode() ) ;
        $this->assertEquals( 200 , $userOk->getStatusCode() ) ;
    }

    public function testPublicAuthPriorityOverAuthPaths() :void
    {
        // `/password-reset` listed in BOTH authPaths and publicAuthPaths —
        // publicAuth must win (stricter).
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_AUTH =>
                [
                    RateLimit::LIMIT => 100 , RateLimit::WINDOW => 60 ,
                ] ,
                RateLimit::RULE_PUBLIC_AUTH =>
                [
                    RateLimit::IP    => [ RateLimit::LIMIT => 1 , RateLimit::WINDOW => 60  ] ,
                    RateLimit::EMAIL => [ RateLimit::LIMIT => 5 , RateLimit::WINDOW => 300 ] ,
                ] ,
            ] ,
            authPaths      : [ '/password-reset' ] ,
            publicAuthPaths: [ '/password-reset' ]
        ) ;

        $handler = $this->createHandler() ;

        $middleware->process( $this->createJsonRequest( body: [ 'email' => 'a@example.com' ] ) , $handler ) ;
        $blocked = $middleware->process( $this->createJsonRequest( body: [ 'email' => 'b@example.com' ] ) , $handler ) ;

        $this->assertEquals( 429 , $blocked->getStatusCode() , 'publicAuth IP quota (1) should win over authPaths (100)' ) ;
    }

    // =========================================================================
    // M2M Service Account discrimination
    // =========================================================================

    public function testM2MServiceMatchUsesM2MBucket() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware( servicesModel: $fixture->mock ) ;

        $jwt     = $this->forgeJwt([ 'sub' => 'service-sub-A' ]) ;
        $request = $this->createBearerRequest( $jwt ) ;

        $result = $middleware->process( $request , $this->createHandler() ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
        $this->assertEquals( '5000' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) , 'M2M bucket limit should be active' ) ;

        $counters = array_filter( array_keys( $this->store ) , fn( string $key ) => !str_contains( $key , ':resolve:' ) ) ;

        $this->assertSame( [ 'ratelimit:m2m:ip:127.0.0.1:' ] , array_values( array_map( fn( string $key ) => preg_replace( '/\d+$/' , '' , $key ) , $counters ) ) , 'the token is not verified : counted on the address' ) ;
        $this->assertEmpty( array_filter( $counters , fn( string $key ) => str_contains( $key , 'svc-42' ) ) , 'never on the counter of the service' ) ;
    }

    public function testM2MKeepsTheRateLimitHeadersWrittenBelow() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware( servicesModel: $fixture->mock ) ;
        $handler    = $this->createMock( RequestHandlerInterface::class ) ;

        $handler->method( 'handle' )->willReturn
        (
            new Response( 200 )->withHeader( HttpHeader::X_RATELIMIT_LIMIT     , '7'  )
                               ->withHeader( HttpHeader::X_RATELIMIT_REMAINING , '6'  )
                               ->withHeader( HttpHeader::X_RATELIMIT_RESET     , '42' )
        ) ;

        $result = $middleware->process( $this->createBearerRequest( $this->forgeJwt([ 'sub' => 'service-sub-A' ]) ) , $handler ) ;

        $this->assertSame( '7'  , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT     ) , 'the quota of the service wins' ) ;
        $this->assertSame( '6'  , $result->getHeaderLine( HttpHeader::X_RATELIMIT_REMAINING ) ) ;
        $this->assertSame( '42' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_RESET     ) ) ;
    }

    public function testM2MWritesTheQuotaOfTheAddressWhenNothingBelowDid() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware( servicesModel: $fixture->mock ) ;

        $result = $middleware->process( $this->createBearerRequest( $this->forgeJwt([ 'sub' => 'service-sub-A' ]) ) , $this->createHandler() ) ;

        $this->assertSame( '5000' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT     ) ) ;
        $this->assertSame( '4999' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_REMAINING ) ) ;
        $this->assertNotSame( '' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_RESET ) ) ;
    }

    public function testM2MServiceIsSuspectedForTheAccessLog() :void
    {
        $call       = new ServiceCall() ;
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware( servicesModel: $fixture->mock , serviceCall: $call ) ;

        $middleware->process( $this->createBearerRequest( $this->forgeJwt([ 'sub' => 'service-sub-A' ]) ) , $this->createHandler() ) ;

        $this->assertSame( 'svc-42' , $call->key ) ;
        $this->assertFalse( $call->verified , 'the token is not verified by the rate limit' ) ;
    }

    public function testM2MServiceIsSuspectedEvenWhenTheQuotaIsExceeded() :void
    {
        $call       = new ServiceCall() ;
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware
        (
            rules         : [ RateLimit::RULE_M2M => [ RateLimit::LIMIT => 1 , RateLimit::WINDOW => 60 ] ] ,
            servicesModel : $fixture->mock ,
            serviceCall   : $call
        ) ;

        $middleware->process( $this->createBearerRequest( $this->forgeJwt([ 'sub' => 'service-sub-A' ]) ) , $this->createHandler() ) ;
        $result = $middleware->process( $this->createBearerRequest( $this->forgeJwt([ 'sub' => 'service-sub-A' ]) ) , $this->createHandler() ) ;

        $this->assertSame( 429 , $result->getStatusCode() ) ;
        $this->assertSame( 'svc-42' , $call->key ) ;
    }

    public function testAUserIsNeverSuspectedForTheAccessLog() :void
    {
        $call       = new ServiceCall() ;
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware( servicesModel: $fixture->mock , serviceCall: $call ) ;

        $middleware->process( $this->createBearerRequest( $this->forgeJwt([ 'sub' => 'human-sub' ]) ) , $this->createHandler() ) ;

        $this->assertFalse( $call->isKnown() ) ;
    }

    public function testM2MBucketIsReachedWhenTheRootIsAnAuthPath() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware( authPaths: [ '/' ] , servicesModel: $fixture->mock ) ;

        $request = $this->createBearerRequest( $this->forgeJwt([ 'sub' => 'service-sub-A' ]) , 'GET' , '/products' ) ;
        $result  = $middleware->process( $request , $this->createHandler() ) ;

        $this->assertEquals( '5000' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
    }

    public function testM2MAbsentBearerFallsBackToIpKeyed() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware( servicesModel: $fixture->mock ) ;

        $result = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
        $this->assertEquals( '50' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) , 'Should use the read bucket (limit=50)' ) ;
        $this->assertSame( 0 , $fixture->callCount , 'Services model must NOT be queried when no Bearer is present' ) ;
    }

    public function testM2MMalformedJwtFallsBackToIpKeyed() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware( servicesModel: $fixture->mock ) ;

        // 2 segments instead of 3 — decodeJwtClaims returns null
        $request = $this->createBearerRequest( 'not.a-jwt' ) ;

        $result = $middleware->process( $request , $this->createHandler() ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
        $this->assertEquals( '50' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
        $this->assertSame( 0 , $fixture->callCount , 'Malformed token must not reach the services lookup' ) ;
    }

    public function testM2MUnknownSubFallsBackAndCachesNegative() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware( servicesModel: $fixture->mock ) ;

        $jwt     = $this->forgeJwt([ 'sub' => 'pkce-user-X' ]) ;
        $request = $this->createBearerRequest( $jwt ) ;

        $result = $middleware->process( $request , $this->createHandler() ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
        $this->assertEquals( '50' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) , 'PKCE fallback should use the read bucket' ) ;

        $negativeFound = false ;

        foreach( $this->store as $key => $value )
        {
            if( str_contains( $key , ':m2m:resolve:' ) && $value === '__NOT_M2M__' )
            {
                $negativeFound = true ;
                break ;
            }
        }

        $this->assertTrue( $negativeFound , 'Negative cache sentinel must be stored for unknown sub' ) ;
    }

    public function testM2MPositiveCacheAvoidsLookupOnSecondCall() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware( servicesModel: $fixture->mock ) ;

        $jwt     = $this->forgeJwt([ 'sub' => 'service-sub-A' ]) ;
        $request = $this->createBearerRequest( $jwt ) ;

        $middleware->process( $request , $this->createHandler() ) ;
        $middleware->process( $request , $this->createHandler() ) ;
        $middleware->process( $request , $this->createHandler() ) ;

        $this->assertSame( 1 , $fixture->callCount , 'Services model should be queried ONCE, subsequent calls hit the positive cache' ) ;
    }

    public function testM2MNegativeCacheAvoidsLookupOnSecondCall() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware( servicesModel: $fixture->mock ) ;

        $jwt     = $this->forgeJwt([ 'sub' => 'pkce-user-X' ]) ;
        $request = $this->createBearerRequest( $jwt ) ;

        $middleware->process( $request , $this->createHandler() ) ;
        $middleware->process( $request , $this->createHandler() ) ;
        $middleware->process( $request , $this->createHandler() ) ;

        $this->assertSame( 1 , $fixture->callCount , 'PKCE chatty caller should query the services model exactly once per TTL window' ) ;
    }

    public function testM2MServicesModelNullDisablesDiscrimination() :void
    {
        $middleware = $this->createMiddleware( servicesModel: null ) ;

        $jwt     = $this->forgeJwt([ 'sub' => 'service-sub-A' ]) ;
        $request = $this->createBearerRequest( $jwt ) ;

        $result = $middleware->process( $request , $this->createHandler() ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
        $this->assertEquals( '50' , $result->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) , 'Without servicesModel, M2M detection is off — falls back to read bucket' ) ;
    }

    public function testM2MExceedingQuotaReturns429() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-42' ]) ;
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_READ => [ RateLimit::LIMIT => 100 , RateLimit::WINDOW => 60 ] ,
                RateLimit::RULE_M2M  => [ RateLimit::LIMIT => 3   , RateLimit::WINDOW => 60 ] ,
            ] ,
            servicesModel: $fixture->mock
        ) ;

        $jwt     = $this->forgeJwt([ 'sub' => 'service-sub-A' ]) ;
        $request = $this->createBearerRequest( $jwt ) ;
        $handler = $this->createHandler() ;

        $middleware->process( $request , $handler ) ;
        $middleware->process( $request , $handler ) ;
        $middleware->process( $request , $handler ) ;
        $blocked = $middleware->process( $request , $handler ) ;

        $this->assertEquals( 429 , $blocked->getStatusCode() ) ;
    }

    public function testM2MTokensFromTwoAddressesHaveSeparateCounters() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-A' ]) ;
        $middleware = $this->createMiddleware
        (
            rules:
            [
                RateLimit::RULE_READ => [ RateLimit::LIMIT => 100 , RateLimit::WINDOW => 60 ] ,
                RateLimit::RULE_M2M  => [ RateLimit::LIMIT => 2   , RateLimit::WINDOW => 60 ] ,
            ] ,
            servicesModel: $fixture->mock
        ) ;

        $jwt     = $this->forgeJwt([ 'sub' => 'service-sub-A' ]) ;
        $handler = $this->createHandler() ;

        $middleware->process( $this->createBearerRequest( $jwt , ip: '192.0.2.1' ) , $handler ) ;
        $middleware->process( $this->createBearerRequest( $jwt , ip: '192.0.2.1' ) , $handler ) ;
        $blocked = $middleware->process( $this->createBearerRequest( $jwt , ip: '192.0.2.1' ) , $handler ) ;
        $other   = $middleware->process( $this->createBearerRequest( $jwt , ip: '192.0.2.2' ) , $handler ) ;

        $this->assertSame( 429 , $blocked->getStatusCode() , 'the first address used up its quota' ) ;
        $this->assertSame( 200 , $other->getStatusCode() , 'the second address has its own' ) ;
    }

    /**
     * ANOMALIES A-053 : a forged token naming a service, sent from one address
     * over its quota, never touches the counter of the service — the true
     * service, calling from its own address, still passes.
     */
    public function testAForgedTokenOverItsQuotaNeverUsesUpTheQuotaOfTheService() :void
    {
        $fixture    = $this->createServicesModelFixture([ 'service-sub-A' => 'svc-A' ]) ;
        $middleware = $this->createMiddleware
        (
            rules         : [ RateLimit::RULE_M2M => [ RateLimit::LIMIT => 1 , RateLimit::WINDOW => 60 ] ] ,
            servicesModel : $fixture->mock
        ) ;

        $forged  = $this->forgeJwt([ 'sub' => 'service-sub-A' ]) ;
        $handler = $this->createHandler() ;

        $middleware->process( $this->createBearerRequest( $forged , ip: '203.0.113.9' ) , $handler ) ;
        $refused = $middleware->process( $this->createBearerRequest( $forged , ip: '203.0.113.9' ) , $handler ) ;
        $service = $middleware->process( $this->createBearerRequest( $forged , ip: '192.0.2.1' ) , $handler ) ;

        $this->assertSame( 429 , $refused->getStatusCode() ) ;
        $this->assertSame( 200 , $service->getStatusCode() ) ;
        $this->assertEmpty( array_filter( array_keys( $this->store ) , fn( string $key ) => str_starts_with( $key , 'ratelimit:m2m:svc-A:' ) ) ) ;
    }
}
