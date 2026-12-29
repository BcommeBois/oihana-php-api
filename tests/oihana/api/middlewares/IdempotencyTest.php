<?php

namespace tests\oihana\api\middlewares ;

use RuntimeException ;

use oihana\api\middlewares\Idempotency ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;
use oihana\middleware\idempotency\IdempotencyDecision ;
use oihana\middleware\idempotency\IdempotencyRecord ;
use oihana\middleware\idempotency\IdempotencyStore ;
use oihana\middleware\idempotency\InMemoryIdempotencyStore ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;
use Psr\Log\LoggerInterface ;

use ReflectionClass ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * Tests for the Idempotency middleware.
 *
 * Uses reflection to bypass the DI-heavy parent constructor, and an in-memory store, so every
 * test runs isolated and without ArangoDB.
 */
#[CoversClass( Idempotency::class )]
class IdempotencyTest extends TestCase
{
    public function testTheConstructorReadsItsSettings() :void
    {
        $store      = new InMemoryIdempotencyStore() ;
        $middleware = new Idempotency
        (
            ControllerContainer::create() ,
            [
                Idempotency::ENABLED        => true ,
                Idempotency::EXCLUDED_PATHS => [ '/exports' , 1 ] ,
                Idempotency::LEASE          => 30 ,
                Idempotency::REQUIRED_PATHS => [ '/orders' , 1 ] ,
                Idempotency::STORE          => $store ,
                Idempotency::TTL            => 60 ,
            ]
        ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertTrue( $read( 'enabled' ) ) ;
        $this->assertSame( [ '/exports' ] , $read( 'excludedPaths' ) ) ;
        $this->assertSame( 30 , $read( 'lease' ) ) ;
        $this->assertSame( [ '/orders' ] , $read( 'requiredPaths' ) ) ;
        $this->assertSame( $store , $read( 'store' ) ) ;
        $this->assertSame( 60 , $read( 'ttl' ) ) ;
    }

    public function testMistypedSettingsFallBackOnTheDefaults() :void
    {
        $middleware = new Idempotency
        (
            ControllerContainer::create() ,
            [
                Idempotency::ENABLED        => 'true' ,
                Idempotency::EXCLUDED_PATHS => '/exports' ,
                Idempotency::LEASE          => 0 ,
                Idempotency::REQUIRED_PATHS => '/orders' ,
                Idempotency::STORE          => 'store' ,
                Idempotency::TTL            => -1 ,
            ]
        ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertFalse( $read( 'enabled' ) , 'only the boolean true turns it on' ) ;
        $this->assertSame( [] , $read( 'excludedPaths' ) ) ;
        $this->assertSame( Idempotency::DEFAULT_LEASE , $read( 'lease' ) ) ;
        $this->assertSame( [] , $read( 'requiredPaths' ) ) ;
        $this->assertNull( $read( 'store' ) ) ;
        $this->assertSame( Idempotency::DEFAULT_TTL , $read( 'ttl' ) ) ;
    }

    /**
     * The exception of the action still goes up when the key cannot be released : the
     * failure of the store is only logged.
     */
    public function testAKeyThatCannotBeReleasedIsLoggedAndTheFailureStillGoesUp() :void
    {
        $store = new class extends InMemoryIdempotencyStoreProxy
        {
            public function release( string $key ) :void
            {
                throw new RuntimeException( 'store down' ) ;
            }
        } ;

        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->once() )->method( 'error' )->with( $this->stringContains( 'could not be released after the action failed — store down' ) ) ;

        $middleware = $this->createMiddleware( $store ) ;
        new ReflectionClass( Idempotency::class )->getProperty( 'logger' )->setValue( $middleware , $logger ) ;

        $throwing = new class implements RequestHandlerInterface
        {
            public function handle( ServerRequestInterface $request ) :ResponseInterface
            {
                throw new RuntimeException( 'action failed' ) ;
            }
        } ;

        $this->expectExceptionMessage( 'action failed' ) ;

        $middleware->process( $this->createRequest() , $throwing ) ;
    }

    /**
     * `proceed()` is open to a subclass : without a store, the response of the action is
     * returned as it is, with nothing kept.
     */
    public function testWithoutAStoreTheActionIsAnsweredAsItIs() :void
    {
        $middleware = $this->createMiddleware() ;
        new ReflectionClass( Idempotency::class )->getProperty( 'store' )->setValue( $middleware , null ) ;

        $response = new ReflectionClass( Idempotency::class )->getMethod( 'proceed' )->invoke
        (
            $middleware ,
            $this->createRequest() ,
            $this->createHandler() ,
            new IdempotencyDecision( 'proceed' , self::KEY ) ,
            [] ,
            'user-1'
        ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;
        $this->assertSame( 1 , $this->calls ) ;
    }

    private const string KEY = '0b9f6c1e-4a7d-4c2a-9e51-3f8d2b7a6c10' ;

    private int $calls = 0 ;

    private function createMiddleware
    (
        ?IdempotencyStore $store         = null ,
        bool              $enabled       = true ,
        array             $requiredPaths = [] ,
        array             $excludedPaths = [] ,
    )
    :Idempotency
    {
        $ref        = new ReflectionClass( Idempotency::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'enabled'       )->setValue( $middleware , $enabled ) ;
        $ref->getProperty( 'excludedPaths' )->setValue( $middleware , $excludedPaths ) ;
        $ref->getProperty( 'requiredPaths' )->setValue( $middleware , $requiredPaths ) ;
        $ref->getProperty( 'store'         )->setValue( $middleware , $store ?? new InMemoryIdempotencyStore() ) ;

        return $middleware ;
    }

    /**
     * A handler that counts its calls and answers a creation, or the given status.
     */
    private function createHandler( int $status = HttpStatusCode::CREATED ) :RequestHandlerInterface
    {
        return new class( $this->calls , $status ) implements RequestHandlerInterface
        {
            public function __construct( private int &$calls , private readonly int $status ) {}

            public function handle( ServerRequestInterface $request ) :ResponseInterface
            {
                $this->calls++ ;
                $response = new Response( $this->status )->withHeader( HttpHeader::LOCATION , '/appointments/' . $this->calls ) ;
                $response->getBody()->write( json_encode( [ 'id' => $this->calls ] ) ) ;
                return $response ;
            }
        } ;
    }

    private function createRequest
    (
        string  $method = 'POST' ,
        string  $path   = '/appointments' ,
        ?string $key    = self::KEY ,
        array   $body   = [ 'name' => 'Visit' ] ,
        ?string $userId = 'user-1' ,
    )
    :ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( $method , $path )->withParsedBody( $body ) ;

        if( $key !== null )
        {
            $request = $request->withHeader( HttpHeader::IDEMPOTENCY_KEY , $key ) ;
        }

        return $userId === null ? $request : $request->withAttribute( RequestAttribute::USER_ID , $userId ) ;
    }

    private function reasonOf( ResponseInterface $response ) :?string
    {
        $body = json_decode( (string) $response->getBody() , true ) ;
        return is_array( $body ) ? ( $body[ Output::REASON ] ?? null ) : null ;
    }

    public function testAReplayGetsTheFirstAnswerWithoutRunningTheActionAgain() :void
    {
        $middleware = $this->createMiddleware() ;
        $handler    = $this->createHandler() ;

        $first  = $middleware->process( $this->createRequest() , $handler ) ;
        $replay = $middleware->process( $this->createRequest() , $handler ) ;

        $this->assertSame( 1 , $this->calls , 'The action ran once' ) ;
        $this->assertSame( HttpStatusCode::CREATED , $first->getStatusCode() ) ;
        $this->assertFalse( $first->hasHeader( HttpHeader::IDEMPOTENT_REPLAYED ) ) ;

        $this->assertSame( HttpStatusCode::CREATED , $replay->getStatusCode() ) ;
        $this->assertSame( 'true' , $replay->getHeaderLine( HttpHeader::IDEMPOTENT_REPLAYED ) ) ;
        $this->assertSame( '/appointments/1' , $replay->getHeaderLine( HttpHeader::LOCATION ) ) ;
        $this->assertSame( '{"id":1}' , (string) $replay->getBody() ) ;
    }

    public function testTheSameKeyWithAnotherBodyIsRefused() :void
    {
        $middleware = $this->createMiddleware() ;
        $handler    = $this->createHandler() ;

        $middleware->process( $this->createRequest() , $handler ) ;

        $response = $middleware->process( $this->createRequest( body : [ 'name' => 'Call' ] ) , $handler ) ;

        $this->assertSame( 1 , $this->calls ) ;
        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $response->getStatusCode() ) ;
        $this->assertSame( 'idempotency_key_reused' , $this->reasonOf( $response ) ) ;
    }

    public function testAKeyStillRunningIsRefusedWithRetryAfter() :void
    {
        $store = new InMemoryIdempotencyStore() ;
        $first = $this->createMiddleware( $store ) ;

        $nested  = null ;
        $handler = new class( $nested , $this->createMiddleware( $store ) , $this->createRequest() ) implements RequestHandlerInterface
        {
            public function __construct( private ?ResponseInterface &$nested , private readonly Idempotency $middleware , private readonly ServerRequestInterface $request ) {}

            public function handle( ServerRequestInterface $request ) :ResponseInterface
            {
                $this->nested = $this->middleware->process( $this->request , $this ) ;
                return new Response( HttpStatusCode::CREATED ) ;
            }
        } ;

        $first->process( $this->createRequest() , $handler ) ;

        $this->assertNotNull( $nested ) ;
        $this->assertSame( HttpStatusCode::TOO_MANY_REQUESTS , $nested->getStatusCode() ) ;
        $this->assertSame( '2' , $nested->getHeaderLine( HttpHeader::RETRY_AFTER ) ) ;
        $this->assertSame( 'idempotency_key_in_use' , $this->reasonOf( $nested ) ) ;
    }

    public function testATooLongKeyIsRefused() :void
    {
        $response = $this->createMiddleware()->process( $this->createRequest( key : str_repeat( 'a' , 300 ) ) , $this->createHandler() ) ;

        $this->assertSame( 0 , $this->calls ) ;
        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;
        $this->assertSame( 'idempotency_key_invalid' , $this->reasonOf( $response ) ) ;
    }

    public function testAWriteWithoutKeyIsRefusedOnARequiredPathOnly() :void
    {
        $middleware = $this->createMiddleware( requiredPaths : [ '/appointments' ] ) ;
        $handler    = $this->createHandler() ;

        $refused = $middleware->process( $this->createRequest( key : null ) , $handler ) ;
        $passed  = $middleware->process( $this->createRequest( path : '/customers' , key : null ) , $handler ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $refused->getStatusCode() ) ;
        $this->assertSame( 'idempotency_key_missing' , $this->reasonOf( $refused ) ) ;
        $this->assertSame( HttpStatusCode::CREATED , $passed->getStatusCode() ) ;
        $this->assertSame( 1 , $this->calls ) ;
    }

    /**
     * An excluded path keeps nothing, not even that the key was used : the same key runs the action each time, with any body.
     */
    public function testNothingIsKeptOfAnExcludedPath() :void
    {
        $store = $this->createMock( IdempotencyStore::class ) ;

        foreach( [ 'begin' , 'complete' , 'release' ] as $method )
        {
            $store->expects( $this->never() )->method( $method ) ;
        }

        $middleware = $this->createMiddleware( $store , requiredPaths : [ '/privacy/export' ] , excludedPaths : [ '/privacy/*' ] ) ;
        $handler    = $this->createHandler() ;

        foreach( [ '/privacy/export' , '/privacy/export/' , '/%70rivacy/export' ] as $index => $path ) // the router takes the three
        {
            $response = $middleware->process( $this->createRequest( path : $path , body : [ 'name' => $path ] ) , $handler ) ;

            $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;
            $this->assertSame( $index + 1 , $this->calls ) ;
        }

        $middleware->process( $this->createRequest( path : '/privacy/export' , key : null ) , $handler ) ; // excluded wins over required

        $this->assertSame( 4 , $this->calls ) ;
    }

    public function testAnotherPathIsKeptAsBefore() :void
    {
        $middleware = $this->createMiddleware( excludedPaths : [ '/privacy/*' ] ) ;
        $handler    = $this->createHandler() ;

        $middleware->process( $this->createRequest() , $handler ) ;
        $middleware->process( $this->createRequest() , $handler ) ;

        $this->assertSame( 1 , $this->calls ) ;
    }

    public function testAWriteWithoutKeyPassesAsBefore() :void
    {
        $middleware = $this->createMiddleware() ;
        $handler    = $this->createHandler() ;

        $middleware->process( $this->createRequest( key : null ) , $handler ) ;
        $middleware->process( $this->createRequest( key : null ) , $handler ) ;

        $this->assertSame( 2 , $this->calls ) ;
    }

    public function testASafeMethodIsNeverReplayed() :void
    {
        $middleware = $this->createMiddleware() ;
        $handler    = $this->createHandler( HttpStatusCode::OK ) ;

        $middleware->process( $this->createRequest( 'GET' ) , $handler ) ;
        $response = $middleware->process( $this->createRequest( 'GET' ) , $handler ) ;

        $this->assertSame( 2 , $this->calls ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::IDEMPOTENT_REPLAYED ) ) ;
    }

    public function testARequestWithoutAccountPassesUntouched() :void
    {
        $middleware = $this->createMiddleware() ;
        $handler    = $this->createHandler() ;

        $middleware->process( $this->createRequest( userId : null ) , $handler ) ;
        $middleware->process( $this->createRequest( userId : null ) , $handler ) ;

        $this->assertSame( 2 , $this->calls , 'An anonymous key is never kept' ) ;
    }

    public function testTwoAccountsNeverShareAKey() :void
    {
        $middleware = $this->createMiddleware() ;
        $handler    = $this->createHandler() ;

        $middleware->process( $this->createRequest( userId : 'user-1' ) , $handler ) ;
        $other = $middleware->process( $this->createRequest( userId : 'user-2' ) , $handler ) ;

        $this->assertSame( 2 , $this->calls ) ;
        $this->assertFalse( $other->hasHeader( HttpHeader::IDEMPOTENT_REPLAYED ) ) ;
    }

    public function testTheKillSwitchLetsEverythingThrough() :void
    {
        $middleware = $this->createMiddleware( enabled : false ) ;
        $handler    = $this->createHandler() ;

        $middleware->process( $this->createRequest() , $handler ) ;
        $middleware->process( $this->createRequest() , $handler ) ;

        $this->assertSame( 2 , $this->calls ) ;
    }

    public function testAServerErrorIsNotKeptSoTheReplayRunsAgain() :void
    {
        $middleware = $this->createMiddleware() ;

        $failed = $middleware->process( $this->createRequest() , $this->createHandler( HttpStatusCode::SERVICE_UNAVAILABLE ) ) ;
        $retry  = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::SERVICE_UNAVAILABLE , $failed->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::CREATED , $retry->getStatusCode() ) ;
        $this->assertSame( 2 , $this->calls ) ;
    }

    public function testAnActionThatThrowsReleasesTheKey() :void
    {
        $middleware = $this->createMiddleware() ;

        $throwing = new class implements RequestHandlerInterface
        {
            public function handle( ServerRequestInterface $request ) :ResponseInterface
            {
                throw new RuntimeException( 'action failed' ) ;
            }
        } ;

        try
        {
            $middleware->process( $this->createRequest() , $throwing ) ;
            $this->fail( 'The exception of the action must be rethrown' ) ;
        }
        catch( RuntimeException $exception )
        {
            $this->assertSame( 'action failed' , $exception->getMessage() ) ;
        }

        $retry = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::CREATED , $retry->getStatusCode() ) ;
        $this->assertSame( 1 , $this->calls ) ;
    }

    public function testAResponseThatCannotBeKeptIsStillReturnedAndLogged() :void
    {
        $store = new class extends InMemoryIdempotencyStoreProxy
        {
            public function complete( string $key , IdempotencyRecord $record , int $ttl ) :void
            {
                throw new RuntimeException( 'store down' ) ;
            }
        } ;

        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->once() )
               ->method( 'error' )
               ->with( $this->logicalAnd( $this->stringContains( 'POST /appointments' ) , $this->stringContains( 'user-1' ) , $this->stringContains( 'store down' ) ) ) ;

        $middleware = $this->createMiddleware( $store ) ;
        new ReflectionClass( Idempotency::class )->getProperty( 'logger' )->setValue( $middleware , $logger ) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;
        $this->assertSame( '{"id":1}' , (string) $response->getBody() ) ;
    }
}

/**
 * An in-memory store whose methods a test may override : the shipped store is final.
 */
class InMemoryIdempotencyStoreProxy implements IdempotencyStore
{
    private InMemoryIdempotencyStore $store ;

    public function __construct()
    {
        $this->store = new InMemoryIdempotencyStore() ;
    }

    public function begin( string $key , string $fingerprint , int $lease ) :?IdempotencyRecord
    {
        return $this->store->begin( $key , $fingerprint , $lease ) ;
    }

    public function complete( string $key , IdempotencyRecord $record , int $ttl ) :void
    {
        $this->store->complete( $key , $record , $ttl ) ;
    }

    public function find( string $key ) :?IdempotencyRecord
    {
        return $this->store->find( $key ) ;
    }

    public function release( string $key ) :void
    {
        $this->store->release( $key ) ;
    }
}
