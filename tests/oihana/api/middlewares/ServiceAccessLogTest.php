<?php

namespace tests\oihana\api\middlewares ;

use DI\Container ;

use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\enums\ServiceLogField ;
use oihana\api\middlewares\ClientIp ;
use oihana\api\middlewares\ServiceAccessLog ;

use oihana\enums\http\HttpStatusCode ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;
use Psr\Log\LogLevel ;

use RuntimeException ;

use Slim\Exception\HttpNotFoundException ;
use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use Throwable ;

/**
 * Tests for the ServiceAccessLog middleware : one line per request of a
 * service account, answered or refused, never one for anybody else, and
 * never a secret in it.
 */
#[CoversClass( ServiceAccessLog::class )]
final class ServiceAccessLogTest extends TestCase
{
    private RecordingLogger $accessLog ;

    private ServiceCall $call ;

    private RecordingLogger $logger ;

    protected function setUp() :void
    {
        $this->accessLog = new RecordingLogger() ;
        $this->call      = new ServiceCall() ;
        $this->logger    = new RecordingLogger() ;
    }

    public function testAListOfAVerifiedServiceWritesAnInfoLine() :void
    {
        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        $response = $this->middleware()->process
        (
            $this->request( '/products' , 'skin=application&limit=500' , '192.0.2.10' ) ,
            $this->handler( HttpStatusCode::OK , '{"status":200,"url":"https://example.test/products","count":500,"total":12000,"result":[]}' )
        ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertCount( 1 , $this->accessLog->lines ) ;

        $line = $this->accessLog->lines[ 0 ] ;

        $this->assertSame( LogLevel::INFO , $line[ 'level' ] ) ;
        $this->assertSame( 'GET /products 200' , $line[ 'message' ] ) ;
        $this->assertSame( '1001'                       , $line[ 'context' ][ ServiceLogField::SERVICE  ] ) ;
        $this->assertSame( 'fournisseur-exemple'        , $line[ 'context' ][ ServiceLogField::NAME     ] ) ;
        $this->assertTrue (                               $line[ 'context' ][ ServiceLogField::VERIFIED ] ) ;
        $this->assertSame( '192.0.2.10'                 , $line[ 'context' ][ ServiceLogField::IP       ] ) ;
        $this->assertSame( '/products'                  , $line[ 'context' ][ ServiceLogField::ROUTE    ] ) ;
        $this->assertSame( 'skin=application&limit=500' , $line[ 'context' ][ ServiceLogField::QUERY    ] ) ;
        $this->assertSame( 500                          , $line[ 'context' ][ ServiceLogField::COUNT    ] ) ;
        $this->assertSame( 12000                        , $line[ 'context' ][ ServiceLogField::TOTAL    ] ) ;
        $this->assertIsInt( $line[ 'context' ][ ServiceLogField::MS ] ) ;
        $this->assertArrayNotHasKey( ServiceLogField::REASON    , $line[ 'context' ] ) ;
        $this->assertArrayNotHasKey( ServiceLogField::EXCEPTION , $line[ 'context' ] ) ;
    }

    public function testTheResponseIsSentWholeAfterTheLine() :void
    {
        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        $body     = '{"status":200,"count":1,"total":1,"result":[{"_key":"1"}]}' ;
        $response = $this->middleware()->process( $this->request() , $this->handler( HttpStatusCode::OK , $body ) ) ;

        $this->assertSame( $body , (string) $response->getBody() ) ;
    }

    public function testARefusalWritesAWarningWithItsReason() :void
    {
        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        $this->middleware()->process
        (
            $this->request( '/products' , 'limit=0' ) ,
            $this->handler( HttpStatusCode::BAD_REQUEST , '{"status":400,"reason":"limit_out_of_range","count":3}' )
        ) ;

        $line = $this->accessLog->lines[ 0 ] ;

        $this->assertSame( LogLevel::WARNING , $line[ 'level' ] ) ;
        $this->assertSame( 'GET /products 400' , $line[ 'message' ] ) ;
        $this->assertSame( 'limit_out_of_range' , $line[ 'context' ][ ServiceLogField::REASON ] ) ;
        $this->assertArrayNotHasKey( ServiceLogField::COUNT , $line[ 'context' ] ) ;
    }

    public function testASuccessNeverCarriesAReason() :void
    {
        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        $this->middleware()->process( $this->request() , $this->handler( HttpStatusCode::OK , '{"status":200,"reason":"a field of the document"}' ) ) ;

        $this->assertArrayNotHasKey( ServiceLogField::REASON , $this->accessLog->lines[ 0 ][ 'context' ] ) ;
    }

    public function testAServerErrorWritesAnErrorLine() :void
    {
        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        $this->middleware()->process( $this->request() , $this->handler( HttpStatusCode::SERVICE_UNAVAILABLE , '{"status":503,"reason":"authentication_unavailable"}' ) ) ;

        $this->assertSame( LogLevel::ERROR , $this->accessLog->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'authentication_unavailable' , $this->accessLog->lines[ 0 ][ 'context' ][ ServiceLogField::REASON ] ) ;
    }

    public function testASuspectedServiceIsWrittenAsNotVerified() :void
    {
        $this->call->suspect( '1001' ) ;

        $this->middleware()->process( $this->request() , $this->handler( HttpStatusCode::TOO_MANY_REQUESTS , '{"status":429,"reason":"rate_limited"}' ) ) ;

        $line = $this->accessLog->lines[ 0 ] ;

        $this->assertSame( '1001' , $line[ 'context' ][ ServiceLogField::SERVICE ] ) ;
        $this->assertNull( $line[ 'context' ][ ServiceLogField::NAME ] ) ;
        $this->assertFalse( $line[ 'context' ][ ServiceLogField::VERIFIED ] ) ;
        $this->assertSame( 'rate_limited' , $line[ 'context' ][ ServiceLogField::REASON ] ) ;
    }

    public function testAnExceptionIsWrittenWithItsClassThenThrownAgain() :void
    {
        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        $exception = new RuntimeException( 'customer 4242 of jane.doe@example.test could not be read' ) ;
        $thrown    = null ;

        try
        {
            $this->middleware()->process( $this->request() , $this->failingHandler( $exception ) ) ;
        }
        catch( Throwable $caught )
        {
            $thrown = $caught ;
        }

        $this->assertSame( $exception , $thrown ) ;
        $this->assertCount( 1 , $this->accessLog->lines ) ;

        $line = $this->accessLog->lines[ 0 ] ;

        $this->assertSame( LogLevel::ERROR , $line[ 'level' ] ) ;
        $this->assertSame( 'GET /products 500' , $line[ 'message' ] ) ;
        $this->assertSame( RuntimeException::class , $line[ 'context' ][ ServiceLogField::EXCEPTION ] ) ;
        $this->assertStringNotContainsString( 'jane.doe' , json_encode( $line ) ?: '' ) ;
    }

    public function testAnHttpExceptionIsWrittenWithItsStatus() :void
    {
        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        $request = $this->request() ;

        try
        {
            $this->middleware()->process( $request , $this->failingHandler( new HttpNotFoundException( $request ) ) ) ;
        }
        catch( HttpNotFoundException )
        {
        }

        $this->assertSame( LogLevel::WARNING , $this->accessLog->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'GET /products 404' , $this->accessLog->lines[ 0 ][ 'message' ] ) ;
    }

    public function testARequestThatComesFromNoServiceWritesNothing() :void
    {
        $response = $this->middleware()->process( $this->request() , $this->handler( HttpStatusCode::OK , '{}' ) ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [] , $this->accessLog->lines ) ;
    }

    public function testAnExceptionOfARequestThatComesFromNoServiceWritesNothing() :void
    {
        $this->expectException( RuntimeException::class ) ;

        try
        {
            $this->middleware()->process( $this->request() , $this->failingHandler( new RuntimeException( 'boom' ) ) ) ;
        }
        finally
        {
            $this->assertSame( [] , $this->accessLog->lines ) ;
        }
    }

    public function testADisabledLogWritesNothing() :void
    {
        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        $this->middleware( [ ServiceAccessLog::ENABLED => false ] )->process( $this->request() , $this->handler( HttpStatusCode::OK , '{}' ) ) ;

        $this->assertSame( [] , $this->accessLog->lines ) ;
    }

    public function testALogThatFailsNeverBreaksTheRequest() :void
    {
        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        $response = $this->middleware( [ ServiceAccessLog::ACCESS_LOG => new RecordingLogger( failing: true ) ] )
                         ->process( $this->request() , $this->handler( HttpStatusCode::OK , '{}' ) ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertCount( 1 , $this->logger->lines ) ;
        $this->assertSame( LogLevel::ERROR , $this->logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertStringContainsString( 'disk full' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testTheQueryStringIsCut() :void
    {
        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        $this->middleware( [ ServiceAccessLog::MAX_QUERY_LENGTH => 10 ] )
             ->process( $this->request( '/products' , 'filter=' . str_repeat( 'a' , 50 ) ) , $this->handler( HttpStatusCode::OK , '{}' ) ) ;

        $this->assertSame( 'filter=aaa' . ServiceAccessLog::CUT_MARK , $this->accessLog->lines[ 0 ][ 'context' ][ ServiceLogField::QUERY ] ) ;
    }

    public function testAnEmptyQueryStringIsLeftOut() :void
    {
        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        $this->middleware()->process( $this->request( '/products' , '' ) , $this->handler( HttpStatusCode::OK , '{}' ) ) ;

        $this->assertArrayNotHasKey( ServiceLogField::QUERY , $this->accessLog->lines[ 0 ][ 'context' ] ) ;
    }

    public function testATokenIsNeverWritten() :void
    {
        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        $token   = 'eyJhbGciOiJSUzI1NiJ9.secret-payload.secret-signature' ;
        $request = $this->request( '/products' , 'limit=10&access_token=' . $token . '&ID_TOKEN=' . $token )
                        ->withHeader( 'Authorization' , 'Bearer ' . $token ) ;

        $this->middleware()->process( $request , $this->handler( HttpStatusCode::OK , '{"status":200,"token":"' . $token . '"}' ) ) ;

        $written = json_encode( $this->accessLog->lines ) ?: '' ;

        $this->assertStringNotContainsString( 'secret-payload' , $written ) ;
        $this->assertSame( 'limit=10&access_token=***&ID_TOKEN=***' , $this->accessLog->lines[ 0 ][ 'context' ][ ServiceLogField::QUERY ] ) ;
    }

    public function testTheConstructorReadsItsDependenciesFromTheContainer() :void
    {
        $container = new Container() ;
        $container->set( 'access' , $this->accessLog ) ;
        $container->set( 'main'   , $this->logger    ) ;
        $container->set( 'call'   , $this->call      ) ;

        $this->call->identify( '1001' , 'fournisseur-exemple' ) ;

        new ServiceAccessLog( $container ,
        [
            ServiceAccessLog::ACCESS_LOG   => 'access' ,
            ServiceAccessLog::LOGGER       => 'main'   ,
            ServiceAccessLog::SERVICE_CALL => 'call'   ,
        ])
        ->process( $this->request() , $this->handler( HttpStatusCode::OK , '{}' ) ) ;

        $this->assertCount( 1 , $this->accessLog->lines ) ;
    }

    public function testWithoutItsLogOrItsRecordTheMiddlewareLetsTheRequestThrough() :void
    {
        $response = new ServiceAccessLog( new Container() )->process( $this->request() , $this->handler( HttpStatusCode::OK , '{}' ) ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    private function failingHandler( Throwable $exception ) :RequestHandlerInterface
    {
        $handler = $this->createStub( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willThrowException( $exception ) ;

        return $handler ;
    }

    private function handler( int $status , string $body ) :RequestHandlerInterface
    {
        $response = new Response( $status ) ;
        $response->getBody()->write( $body ) ;

        $handler = $this->createStub( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( $response ) ;

        return $handler ;
    }

    /**
     * @param array<string, mixed> $init
     */
    private function middleware( array $init = [] ) :ServiceAccessLog
    {
        return new ServiceAccessLog
        (
            new Container() ,
            [
                ServiceAccessLog::ACCESS_LOG   => $this->accessLog ,
                ServiceAccessLog::LOGGER       => $this->logger ,
                ServiceAccessLog::SERVICE_CALL => $this->call ,
                ...$init ,
            ]
        ) ;
    }

    private function request( string $path = '/products' , string $query = '' , ?string $ip = null ) :ServerRequestInterface
    {
        $uri     = 'https://example.test' . $path . ( $query === '' ? '' : '?' . $query ) ;
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , $uri ) ;

        return $ip === null ? $request : $request->withAttribute( ClientIp::ATTRIBUTE , $ip ) ;
    }
}
