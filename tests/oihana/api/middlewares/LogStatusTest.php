<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\middlewares\LogStatus ;
use oihana\enums\http\HttpStatusCode ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;
use Psr\Log\LogLevel ;

use Slim\Factory\AppFactory ;
use Slim\Middleware\RoutingMiddleware ;
use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * The line each answer leaves in the log : a server error always, any other
 * answer only on a route that is not ignored, and never a pre-flight `OPTIONS`.
 *
 * The requests are routed by Slim itself, as the middleware sits under the routing.
 */
#[CoversClass( LogStatus::class )]
final class LogStatusTest extends TestCase
{
    private RecordingLogger $logger ;

    protected function setUp() :void
    {
        $this->logger = new RecordingLogger() ;
    }

    public function testTheIgnoredRoutesComeFromTheContainer() :void
    {
        $middleware = new LogStatus( ControllerContainer::create( [ LogStatus::IGNORE_LOG_ROUTES => [ '/logs*' ] ] ) ) ;

        $this->assertSame( [ '/logs*' ] , $middleware->ignoreLogRoutes ) ;
        $this->assertNull( new LogStatus( ControllerContainer::create() )->ignoreLogRoutes ) ;
    }

    public function testANotLoggableMiddlewareWritesNothing() :void
    {
        $response = $this->middleware( loggable : false )->process( $this->request() , $this->handler( HttpStatusCode::INTERNAL_SERVER_ERROR ) ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $response->getStatusCode() ) ;
        $this->assertSame( [] , $this->logger->lines ) ;
    }

    public function testAServerErrorIsAlwaysLogged() :void
    {
        $this->middleware( ignored : null )->process( $this->request() , $this->handler( HttpStatusCode::INTERNAL_SERVER_ERROR ) ) ;

        $this->assertSame( [ [ LogLevel::ERROR , 'GET 500 /products/7' ] ] , $this->lines() ) ;
    }

    public function testAnAnswerOnARouteThatIsNotIgnoredIsLogged() :void
    {
        $this->middleware()->process( $this->request() , $this->handler( HttpStatusCode::NOT_FOUND ) ) ;

        $this->assertSame( [ [ LogLevel::INFO , 'GET 404 /products/7' ] ] , $this->lines() ) ;
    }

    public function testAnAnswerOnAnIgnoredRouteIsNotLogged() :void
    {
        $this->middleware()->process( $this->request( '/logs/api.log' ) , $this->handler( HttpStatusCode::OK ) ) ;

        $this->assertSame( [] , $this->lines() ) ;
    }

    /**
     * The address of an ignored route may hold a secret : its server errors name the route, not the address.
     */
    public function testAServerErrorOnAnIgnoredRouteDoesNotWriteItsAddress() :void
    {
        $this->middleware()->process( $this->request( '/logs/api.log' ) , $this->handler( HttpStatusCode::SERVICE_UNAVAILABLE ) ) ;

        $this->assertSame( [ [ LogLevel::ERROR , 'GET 503 /logs/{id}' ] ] , $this->lines() ) ;
    }

    public function testAPreflightIsNotLogged() :void
    {
        $this->middleware()->process( $this->request( method : 'OPTIONS' ) , $this->handler( HttpStatusCode::NO_CONTENT ) ) ;

        $this->assertSame( [] , $this->lines() ) ;
    }

    /**
     * Without a list of ignored routes, only the server errors are logged.
     */
    public function testWithoutIgnoredRoutesOnlyTheServerErrorsAreLogged() :void
    {
        $this->middleware( ignored : null )->process( $this->request() , $this->handler( HttpStatusCode::OK ) ) ;

        $this->assertSame( [] , $this->lines() ) ;
    }

    private function handler( int $status ) :RequestHandlerInterface
    {
        $handler = $this->createStub( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( $status ) ) ;

        return $handler ;
    }

    /**
     * @return list<array{0: mixed, 1: string}>
     */
    private function lines() :array
    {
        return array_map( fn( array $line ) => [ $line[ 'level' ] , $line[ 'message' ] ] , $this->logger->lines ) ;
    }

    /**
     * @param list<string>|null $ignored
     */
    private function middleware( bool $loggable = true , ?array $ignored = [ '/logs*' ] ) :LogStatus
    {
        $middleware = new LogStatus( ControllerContainer::create() ) ;

        $middleware->ignoreLogRoutes = $ignored ;
        $middleware->loggable        = $loggable ;
        $middleware->setLogger( $this->logger ) ;

        return $middleware ;
    }

    /**
     * A request routed by Slim, as the middleware receives it.
     */
    private function request( string $path = '/products/7' , string $method = 'GET' ) :ServerRequestInterface
    {
        $app = AppFactory::create() ;

        $app->map( [ 'GET' , 'OPTIONS' ] , '/products/{id}' , fn( $request , $response ) => $response ) ;
        $app->get( '/logs/{id}' , fn( $request , $response ) => $response ) ;

        $routing = new RoutingMiddleware( $app->getRouteResolver() , $app->getRouteCollector()->getRouteParser() ) ;

        return $routing->performRouting( new ServerRequestFactory()->createServerRequest( $method , 'https://api.example.test' . $path ) ) ;
    }
}
