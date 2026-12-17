<?php

namespace tests\oihana\api\controllers\auth;

use Casbin\Enforcer;

use oihana\api\controllers\auth\ServicesPermissionsEffectiveController;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;

use xyz\oihana\schema\auth\Permission;

/**
 * Essays `GET /services/{id}/permissions/effective` : the permissions Casbin resolves for the
 * namespaced subject of the service, in the shape of `/me/permissions`.
 *
 * The values are fictional.
 */
#[CoversClass( ServicesPermissionsEffectiveController::class )]
final class ServicesPermissionsEffectiveControllerTest extends TestCase
{
    private const string DOMAIN      = 'fictional-domain' ;
    private const string SERVICE_KEY = '100001' ;

    /**
     * The Casbin subject of the service : `service:{_key}`, which `casbinSafeSubject()` keeps as it is.
     */
    private const string SUBJECT = 'service:100001' ;

    public function testReadingWithoutAServiceAnswers400() :void
    {
        $response = $this->controller( $this->services( $this->service() ) )->get( $this->request() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'Missing service id' ) ;
    }

    public function testReadingWithoutTheServicesModelAnswers500() :void
    {
        $response = $this->controller( null )->get( $this->request() , new Response() , [ Schema::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Services model not configured' ) ;
    }

    /**
     * An unknown service answers a success carrying no result, not a 404.
     */
    public function testAnUnknownServiceAnswersAnEmptySuccess() :void
    {
        $response = $this->controller( $this->services( null ) , $this->enforcer( [] ) )->get( $this->request() , new Response() , [ Schema::ID => self::SERVICE_KEY ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertNull( $this->body( $response )[ Output::RESULT ] ?? null ) ;
    }

    public function testWithoutAnEnforcerNoPermissionIsAnswered() :void
    {
        $response = $this->controller( $this->services( $this->service() ) )->get( $this->request() , new Response() , [ Schema::ID => self::SERVICE_KEY ] ) ;

        $this->assertPermissions( $response , [] ) ;
    }

    public function testAServiceWithoutKeyHasNoPermission() :void
    {
        $enforcer = $this->createMock( Enforcer::class ) ;
        $enforcer->expects( $this->never() )->method( 'getImplicitPermissionsForUser' ) ;

        $response = $this->controller( $this->services( (object) [] ) , $enforcer )->get( $this->request() , new Response() , [ Schema::ID => self::SERVICE_KEY ] ) ;

        $this->assertPermissions( $response , [] ) ;
    }

    /**
     * The rows of Casbin become objects ; a missing effect reads as `allow`.
     */
    public function testThePermissionsOfTheServiceAreAnsweredInTheShapeOfMePermissions() :void
    {
        $enforcer = $this->createMock( Enforcer::class ) ;
        $enforcer->expects( $this->once() )->method( 'getImplicitPermissionsForUser' )->with( self::SUBJECT , self::DOMAIN )->willReturn
        ([
            [ self::SUBJECT , self::DOMAIN , '/things' , 'GET'  , 'deny' ] ,
            [ self::SUBJECT , self::DOMAIN , '/things' , 'POST' ] ,
        ]) ;

        $response = $this->controller( $this->services( $this->service() ) , $enforcer )->get( $this->request() , new Response() , [ Schema::ID => self::SERVICE_KEY ] ) ;

        $this->assertPermissions
        (
            $response ,
            [
                [ Permission::SUBJECT => self::SUBJECT , Permission::DOMAIN => self::DOMAIN , Permission::OBJECT => '/things' , Permission::ACTION => 'GET'  , Permission::EFFECT => 'deny'  ] ,
                [ Permission::SUBJECT => self::SUBJECT , Permission::DOMAIN => self::DOMAIN , Permission::OBJECT => '/things' , Permission::ACTION => 'POST' , Permission::EFFECT => 'allow' ] ,
            ]
        ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Asserts a failure response with its status and details.
     */
    private function assertFailure( mixed $response , int $code , string $details ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( $code , $response->getStatusCode() ) ;
        $this->assertSame( $details , $this->body( $response )[ Output::DETAILS ] ?? null ) ;
    }

    /**
     * Asserts a success carrying the given permissions and their count.
     *
     * @param list<array<string, string>> $permissions The permissions expected.
     */
    private function assertPermissions( mixed $response , array $permissions ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

        $body = $this->body( $response ) ;

        $this->assertSame( $permissions , $body[ Output::RESULT ] ?? null ) ;
        $this->assertSame( count( $permissions ) , $body[ Output::TOTAL ] ?? null ) ;
    }

    /**
     * Decodes the JSON body of a response.
     *
     * @return array<array-key, mixed>
     */
    private function body( ResponseInterface $response ) :array
    {
        $body = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $body ) ? $body : [] ;
    }

    /**
     * Builds the controller through its constructor, the enforcer reached through the container.
     */
    private function controller( ?Documents $services , ?Enforcer $enforcer = null ) :ServicesPermissionsEffectiveController
    {
        return new ServicesPermissionsEffectiveController
        (
            ControllerContainer::create( $enforcer === null ? [] : [ Enforcer::class => $enforcer ] ) ,
            [
                ServicesPermissionsEffectiveController::DOMAIN         => self::DOMAIN ,
                ServicesPermissionsEffectiveController::ENFORCER       => $enforcer === null ? null : Enforcer::class ,
                ServicesPermissionsEffectiveController::SERVICES_MODEL => $services ,
            ]
        ) ;
    }

    /**
     * An enforcer granting the given rows.
     *
     * @param list<list<string>> $permissions The rows `[ subject , domain , object , action , effect ]`.
     */
    private function enforcer( array $permissions ) :Enforcer&Stub
    {
        $enforcer = $this->createStub( Enforcer::class ) ;

        $enforcer->method( 'getImplicitPermissionsForUser' )->willReturn( $permissions ) ;

        return $enforcer ;
    }

    /**
     * A request of an administrator.
     */
    private function request() :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/services/' . self::SERVICE_KEY . '/permissions/effective' ) ;
    }

    /**
     * A service document.
     */
    private function service() :object
    {
        return (object) [ Schema::_KEY => self::SERVICE_KEY ] ;
    }

    /**
     * A services model answering the given service to any read, by its `_key`.
     */
    private function services( ?object $service ) :Documents&Stub
    {
        $services = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' ] )->getStub() ;

        $services->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => ( $init[ Arango::KEY ] ?? null ) === Schema::_KEY && ( $init[ Arango::VALUE ] ?? null ) === self::SERVICE_KEY ? $service : null
        ) ;

        return $services ;
    }
}
