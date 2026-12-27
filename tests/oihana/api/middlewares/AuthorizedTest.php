<?php

namespace tests\oihana\api\middlewares ;

use Casbin\Enforcer ;

use oihana\api\enums\ApiReason ;
use oihana\api\middlewares\Authorized ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;
use Psr\Log\LogLevel ;

use ReflectionClass ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\http\RefusalAssertionTrait ;

use function oihana\auth\helpers\casbinSafeSubject ;

/**
 * The gate of the permissions : the caller CheckJwtAuthentication has named is
 * asked of Casbin, on the route and the HTTP method, in the domain of the API.
 *
 * Casbin itself is answered by a stand-in : what is essayed is what the middleware
 * asks, and what it does of the answer.
 */
#[CoversClass( Authorized::class )]
final class AuthorizedTest extends TestCase
{
    use RefusalAssertionTrait ;

    private RecordingLogger $logger ;

    /**
     * The request the next handler received, or null when the middleware answered.
     */
    private ?ServerRequestInterface $reached = null ;

    protected function setUp() :void
    {
        $this->logger  = new RecordingLogger() ;
        $this->reached = null ;
    }

    public function testTheConstructorReadsItsDomainItsEnforcerAndItsPassthrough() :void
    {
        $enforcer   = $this->enforcer( true ) ;
        $middleware = new Authorized
        (
            ControllerContainer::create( [ 'casbin' => $enforcer ] ) ,
            [
                Authorized::AUTH_ENABLED       => true ,
                Authorized::DOMAIN             => 'api' ,
                Authorized::ENFORCER           => 'casbin' ,
                Authorized::PASSTHROUGH_ROUTES => [ '/version' ] ,
            ]
        ) ;

        $this->assertSame( 'api'           , $this->read( $middleware , 'domain'            ) ) ;
        $this->assertSame( $enforcer       , $this->read( $middleware , 'enforcer'          ) ) ;
        $this->assertTrue( $this->read( $middleware , 'authEnabled' ) ) ;
        $this->assertSame( [ '/version' ]  , $this->read( $middleware , 'passthroughRoutes' ) ) ;
    }

    public function testWithoutSettingsTheConstructorLetsEverythingThrough() :void
    {
        $middleware = new Authorized( ControllerContainer::create() ) ;

        $this->assertSame( '' , $this->read( $middleware , 'domain' ) ) ;
        $this->assertNull( $this->read( $middleware , 'enforcer' ) ) ;
        $this->assertFalse( $this->read( $middleware , 'authEnabled' ) ) ;
    }

    public function testWithoutAuthenticationNothingIsAsked() :void
    {
        $response = $this->middleware( $this->enforcer( false , never : true ) , enabled : false )->process( $this->request() , $this->handler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertNotNull( $this->reached ) ;
    }

    public function testARouteLetThroughIsNotAsked() :void
    {
        $response = $this->middleware( $this->enforcer( false , never : true ) , passthrough : [ '/version' ] )->process( $this->request( '/version' ) , $this->handler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testACallerNobodyNamedIsAnswered401() :void
    {
        $response = $this->middleware( $this->enforcer( false , never : true ) )->process( $this->request( user : null ) , $this->handler() ) ;

        $this->assertSame( HttpStatusCode::UNAUTHORIZED , $response->getStatusCode() ) ;
        $this->assertNull( $this->reached ) ;
    }

    public function testWithoutAnEnforcerTheCallerGoesThrough() :void
    {
        $response = $this->middleware( null )->process( $this->request() , $this->handler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    /**
     * The subject is made safe for Casbin — a user key of digits is not a number —
     * and asked in the domain, on the path and the method of the request.
     */
    public function testAnAllowedCallerGoesThrough() :void
    {
        $enforcer = $this->createMock( Enforcer::class ) ;
        $enforcer->expects( $this->once() )->method( 'enforce' )->with( casbinSafeSubject( '42' ) , 'api' , '/products' , 'GET' )->willReturn( true ) ;

        $response = $this->middleware( $enforcer )->process( $this->request() , $this->handler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertNotNull( $this->reached ) ;
    }

    public function testARefusedCallerIsAnswered403AndLogged() :void
    {
        $response = $this->middleware( $this->enforcer( false ) )->process( $this->request() , $this->handler() ) ;

        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::PERMISSION_DENIED ) ;
        $this->assertNull( $this->reached ) ;
        $this->assertSame( LogLevel::INFO , $this->logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertSame( 'Access denied: user=42 domain=api path=/products method=GET' , $this->logger->lines[ 0 ][ 'message' ] ) ;
    }

    private function enforcer( bool $allowed , bool $never = false ) :Enforcer
    {
        if( $never )
        {
            $enforcer = $this->createMock( Enforcer::class ) ;
            $enforcer->expects( $this->never() )->method( 'enforce' ) ;

            return $enforcer ;
        }

        $enforcer = $this->createStub( Enforcer::class ) ;
        $enforcer->method( 'enforce' )->willReturn( $allowed ) ;

        return $enforcer ;
    }

    private function handler() :RequestHandlerInterface
    {
        return new class( $this->reached ) implements RequestHandlerInterface
        {
            public function __construct( private ?ServerRequestInterface &$reached ) {}

            public function handle( ServerRequestInterface $request ) :ResponseInterface
            {
                $this->reached = $request ;
                return new Response() ;
            }
        } ;
    }

    /**
     * @param list<string> $passthrough
     */
    private function middleware( ?Enforcer $enforcer , bool $enabled = true , array $passthrough = [] ) :Authorized
    {
        $ref        = new ReflectionClass( Authorized::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'authEnabled'       )->setValue( $middleware , $enabled ) ;
        $ref->getProperty( 'domain'            )->setValue( $middleware , 'api' ) ;
        $ref->getProperty( 'enforcer'          )->setValue( $middleware , $enforcer ) ;
        $ref->getProperty( 'passthroughRoutes' )->setValue( $middleware , $passthrough ) ;

        $middleware->setLogger( $this->logger ) ;

        return $middleware ;
    }

    private function read( Authorized $middleware , string $property ) :mixed
    {
        return new ReflectionClass( Authorized::class )->getProperty( $property )->getValue( $middleware ) ;
    }

    private function request( string $path = '/products' , ?string $user = '42' ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.test' . $path ) ;

        return $user === null ? $request : $request->withAttribute( RequestAttribute::USER_ID , $user ) ;
    }
}
