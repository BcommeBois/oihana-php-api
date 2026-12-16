<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\MeServicesController;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\files\enums\FileMimeType;
use oihana\zitadel\ZitadelClient;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use ReflectionClass;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Guards the order of the checks on the self-service surface when Zitadel is not configured.
 *
 * The Zitadel failures themselves live in the shared `ZitadelServiceTrait` and are covered by
 * `ServicesControllerTest`. What is proper to `/me/services` is the order : the caller's identity
 * and the ownership of the service come first, so that a user who does not own a service learns
 * nothing about the Zitadel configuration ; then the 503, before anything is written or deleted.
 *
 * The values are fictional. Mocks are used as stubs unless a call count is the point of the test.
 */
#[CoversClass( MeServicesController::class )]
#[AllowMockObjectsWithoutExpectations]
final class MeServicesControllerTest extends TestCase
{
    private const string CALLER_ID   = '600001' ;
    private const string CALLER_KEY  = '500001' ;
    private const string SERVICE_KEY = '100001' ;

    public function testCreationWithoutZitadelAnswers503AndWritesNothing() :void
    {
        $model = $this->documents() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $request  = $this->request( 'POST' , '/me/services' )->withParsedBody( [ 'name' => 'fictional-service' , 'policies' => [ '700001' ] ] ) ;
        $response = $this->controller( $model )->post( $request , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'Zitadel client is not configured' ) ;
    }

    public function testCreationAskingForCborAnswers406AndWritesNothing() :void
    {
        $model = $this->documents() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $request  = $this->request( 'POST' , '/me/services' )
            ->withHeader( HttpHeader::ACCEPT , FileMimeType::CBOR )
            ->withParsedBody( [ 'name' => 'fictional-service' , 'policies' => [ '700001' ] ] ) ;

        $response = $this->controller( $model )->post( $request , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_ACCEPTABLE , 'This route answers in JSON only' ) ;
    }

    public function testRotatingTheServiceOfSomeoneElseAnswers403BeforeTheZitadelCheck() :void
    {
        $model = $this->documents( $this->service( owner : '500002' ) ) ;

        $request  = $this->request( 'POST' , '/me/services/' . self::SERVICE_KEY . '/rotate-key' ) ;
        $response = $this->controller( $model )->rotateKey( $request , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'This service does not belong to you' ) ;
    }

    public function testRotatingOwnServiceWithoutZitadelAnswers503() :void
    {
        $request  = $this->request( 'POST' , '/me/services/' . self::SERVICE_KEY . '/rotate-key' ) ;
        $response = $this->controller( $this->documents( $this->service() ) )->rotateKey( $request , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'Zitadel client is not configured' ) ;
    }

    public function testDeletingOwnLinkedServiceWithoutZitadelAnswers503AndDeletesNothing() :void
    {
        $model = $this->documents( $this->service() ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $request  = $this->request( 'DELETE' , '/me/services/' . self::SERVICE_KEY ) ;
        $response = $this->controller( $model )->delete( $request , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'Zitadel client is not configured' ) ;
    }

    // ---------------------------------------------------------------- helpers

    private function assertFailure( mixed $response , int $status , string $details ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( $status , $response->getStatusCode() ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertSame( $details , $body[ 'details' ] ?? null ) ;
    }

    /**
     * A controller built without its DI constructor and without a Zitadel client, the caller resolving
     * to `CALLER_KEY`.
     */
    private function controller( Documents $model , ?ZitadelClient $zitadel = null ) :MeServicesController
    {
        $users = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' ] )
            ->getMock() ;

        $users->method( 'get' )->willReturn( (object) [ '_key' => self::CALLER_KEY ] ) ;

        $reflection = new ReflectionClass( MeServicesController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $reflection->getProperty( 'model'         )->setValue( $controller , $model ) ;
        $reflection->getProperty( 'usersModel'    )->setValue( $controller , $users ) ;
        $reflection->getProperty( 'zitadelClient' )->setValue( $controller , $zitadel ) ;

        return $controller ;
    }

    /**
     * The services model, `get()` answering the given document.
     */
    private function documents( ?object $service = null ) :Documents&MockObject
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' , 'insert' , 'delete' ] )
            ->getMock() ;

        $model->method( 'get' )->willReturn( $service ) ;

        return $model ;
    }

    private function request( string $method , string $path ) :ServerRequestInterface
    {
        return new ServerRequestFactory()
            ->createServerRequest( $method , $path )
            ->withAttribute( RequestAttribute::USER_ID , self::CALLER_ID ) ;
    }

    /**
     * A service document linked to Zitadel, owned by the caller unless told otherwise.
     */
    private function service( string $owner = self::CALLER_KEY ) :object
    {
        return (object)
        [
            '_key'       => self::SERVICE_KEY ,
            'name'       => 'fictional-service' ,
            'identifier' => '200001' ,
            'owner'      => $owner ,
            'protected'  => false ,
        ] ;
    }
}
