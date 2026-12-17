<?php

namespace tests\oihana\api\controllers\auth;

use Casbin\Enforcer;

use oihana\api\controllers\auth\UsersPermissionsEffectiveController;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;

/**
 * Essays `GET /users/{id}/permissions/effective` : the user is read by its `_key`,
 * its Zitadel identifier is handed to Casbin, and the implicit permissions are
 * flattened like on `/me/permissions/effective`.
 */
#[CoversClass( UsersPermissionsEffectiveController::class )]
final class UsersPermissionsEffectiveControllerTest extends TestCase
{
    private const string DOMAIN   = 'example-api' ;
    private const string USER_ID  = '600001' ;
    private const string USER_KEY = '500001' ;

    public function testAMissingIdAnswers400() :void
    {
        $response = $this->controller()->get( $this->request() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'Missing user id' ) ;
    }

    public function testAMissingUsersModelAnswers500() :void
    {
        $response = $this->controller()->get( $this->request() , new Response() , [ Schema::ID => self::USER_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Users model not configured' ) ;
    }

    public function testAnUnknownUserAnswersAnEmptyResult() :void
    {
        $response = $this->controller( $this->usersModel( null ) )->get( $this->request() , new Response() , [ Schema::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertNull( $this->body( $response )[ Output::RESULT ] ?? null ) ;
    }

    public function testAUserWithoutIdentifierHasNoPermission() :void
    {
        $user     = (object) [ Schema::_KEY => self::USER_KEY ] ;
        $response = $this->controller( $this->usersModel( $user ) , $this->createStub( Enforcer::class ) )->get( $this->request() , new Response() , [ Schema::ID => self::USER_KEY ] ) ;

        $this->assertEmptyPermissions( $response ) ;
    }

    public function testWithoutEnforcerTheUserHasNoPermission() :void
    {
        $response = $this->controller( $this->usersModel( $this->user() ) )->get( $this->request() , new Response() , [ Schema::ID => self::USER_KEY ] ) ;

        $this->assertEmptyPermissions( $response ) ;
    }

    /**
     * The user is read by its `_key`, and its identifier (made safe for Casbin)
     * is what the enforcer is asked about.
     */
    public function testThePermissionsOfTheUserAreFlattenedWithTheirTotal() :void
    {
        $usersModel = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $usersModel->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => $init === [ Arango::KEY => Schema::_KEY , Arango::VALUE => self::USER_KEY ] ? $this->user() : null
        ) ;

        $enforcer = $this->createMock( Enforcer::class ) ;

        $enforcer->expects( $this->once() )
                 ->method( 'getImplicitPermissionsForUser' )
                 ->with( 'n_' . self::USER_ID , self::DOMAIN )
                 ->willReturn
                 ([
                     [ 'role_1' , self::DOMAIN , 'users' , 'GET' , 'allow' ] ,
                     [] ,
                 ]) ;

        $response = $this->controller( $usersModel , $enforcer )->get( $this->request() , new Response() , [ Schema::ID => self::USER_KEY ] ) ;
        $body     = $this->body( $response ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( 2 , $body[ Output::TOTAL ] ?? null ) ;
        $this->assertSame
        (
            [
                [ 'subject' => 'role_1' , 'domain' => self::DOMAIN , 'object' => 'users' , 'action' => 'GET' , 'effect' => 'allow' ] ,
                [ 'subject' => ''       , 'domain' => ''           , 'object' => ''      , 'action' => ''    , 'effect' => 'allow' ] ,
            ] ,
            $body[ Output::RESULT ] ?? null
        ) ;
    }

    /**
     * Asserts an empty list of permissions with a total of zero.
     */
    private function assertEmptyPermissions( ResponseInterface $response ) :void
    {
        $body = $this->body( $response ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [] , $body[ Output::RESULT ] ?? null ) ;
        $this->assertSame( 0 , $body[ Output::TOTAL ] ?? null ) ;
    }

    /**
     * Asserts a failure response with its status and details.
     */
    private function assertFailure( ResponseInterface $response , int $code , string $details ) :void
    {
        $this->assertSame( $code , $response->getStatusCode() ) ;
        $this->assertSame( $details , $this->body( $response )[ Output::DETAILS ] ?? null ) ;
    }

    /**
     * Decodes the JSON body of a response.
     *
     * @return array<string, mixed>
     */
    private function body( ResponseInterface $response ) :array
    {
        return json_decode( (string) $response->getBody() , true ) ?? [] ;
    }

    /**
     * Builds the controller through its constructor.
     */
    private function controller( ?Documents $usersModel = null , ?Enforcer $enforcer = null ) :UsersPermissionsEffectiveController
    {
        return new UsersPermissionsEffectiveController
        (
            ControllerContainer::create( $enforcer ? [ Enforcer::class => $enforcer ] : [] ) ,
            [
                UsersPermissionsEffectiveController::USERS_MODEL => $usersModel ,
                UsersPermissionsEffectiveController::ENFORCER    => $enforcer ? Enforcer::class : null ,
                UsersPermissionsEffectiveController::DOMAIN      => self::DOMAIN ,
            ]
        ) ;
    }

    /**
     * The request of the route.
     */
    private function request() :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/users/' . self::USER_KEY . '/permissions/effective' ) ;
    }

    /**
     * The user, carrying its Zitadel identifier.
     */
    private function user() :object
    {
        return (object) [ Schema::_KEY => self::USER_KEY , Schema::IDENTIFIER => self::USER_ID ] ;
    }

    /**
     * A users model answering the given user to any read.
     */
    private function usersModel( ?object $user ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;
        $model->method( 'get' )->willReturn( $user ) ;

        return $model ;
    }
}
