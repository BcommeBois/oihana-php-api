<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\MeController;
use oihana\api\controllers\auth\UsersController;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\controllers\enums\Skin;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\User;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;

/**
 * Essays `GET /me` and `PATCH /me` : the caller is read by their Zitadel
 * identifier, the field-level authorizer comes from the users controller, and
 * the edit refuses `status` before it delegates the write to the users controller
 * under the caller's own `_key`.
 */
#[CoversClass( MeController::class )]
final class MeControllerTest extends TestCase
{
    private const string CALLER_ID  = '600001' ;
    private const string CALLER_KEY = '500001' ;

    // =========================================================================
    // Constructor
    // =========================================================================

    /**
     * The users controller is read from the container by the id its init key names.
     */
    public function testTheConstructorWiresTheUsersControllerFromTheContainer() :void
    {
        $usersController = $this->usersController() ;
        $usersModel      = $this->usersModel( null ) ;

        $controller = new MeController
        (
            ControllerContainer::create([ UsersController::class => $usersController ]) ,
            [
                MeController::USERS_MODEL      => $usersModel ,
                MeController::USERS_CONTROLLER => UsersController::class ,
            ]
        ) ;

        $usersController->expects( $this->once() )
                        ->method( 'patch' )
                        ->willReturn( new Response()->withStatus( HttpStatusCode::OK ) ) ;

        $usersModel->method( 'get' )->willReturn( (object) [ Schema::_KEY => self::CALLER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::OK , $controller->patch( $this->callerRequest( 'PATCH' ) , new Response() )->getStatusCode() ) ;
    }

    // =========================================================================
    // GET
    // =========================================================================

    public function testReadingAsAnAnonymousCallerAnswers401() :void
    {
        $response = $this->controller( $this->usersModel( null ) )->get( $this->anonymousRequest( 'GET' ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
    }

    public function testReadingWithoutUsersModelAnswers500() :void
    {
        $response = $this->controller()->get( $this->callerRequest( 'GET' ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Users model not available' ) ;
    }

    public function testReadingAnUnknownCallerAnswers404() :void
    {
        $response = $this->controller( $this->usersModel( null ) )->get( $this->callerRequest( 'GET' ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
    }

    /**
     * Without a users controller, no authorizer is posed : the caller is read by
     * their identifier with the full skin, and nothing else.
     */
    public function testTheCallerIsReadByTheirIdentifierWithTheFullSkin() :void
    {
        $read = null ;

        $usersModel = $this->usersModel( null ) ;

        $usersModel->method( 'get' )->willReturnCallback
        (
            function( array $init ) use ( &$read ) :object
            {
                $read = $init ;
                return (object) [ Schema::_KEY => self::CALLER_KEY , Schema::NAME => 'Alice' ] ;
            }
        ) ;

        $response = $this->controller( $usersModel )->get( $this->callerRequest( 'GET' ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( 'Alice' , $this->body( $response )[ Output::RESULT ][ Schema::NAME ] ?? null ) ;
        $this->assertSame( [ Arango::KEY => Schema::IDENTIFIER , Arango::VALUE => self::CALLER_ID , Arango::SKIN => Skin::FULL ] , $read ) ;
    }

    /**
     * The field-level authorizer of the users controller travels to the read.
     */
    public function testTheAuthorizerOfTheUsersControllerTravelsToTheRead() :void
    {
        $authorizer = fn( string $subject ) :bool => false ;
        $read       = null ;

        $usersController = $this->usersController() ;
        $usersController->expects( $this->once() )->method( 'authorizerForRequest' )->willReturn( $authorizer ) ;
        $usersController->expects( $this->never() )->method( 'patch' ) ;

        $usersModel = $this->usersModel( null ) ;

        $usersModel->method( 'get' )->willReturnCallback
        (
            function( array $init ) use ( &$read ) :object
            {
                $read = $init ;
                return (object) [ Schema::_KEY => self::CALLER_KEY ] ;
            }
        ) ;

        $response = $this->controller( $usersModel , $usersController )->get( $this->callerRequest( 'GET' ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( $authorizer , $read[ Arango::AUTHORIZER ] ?? null ) ;
    }

    // =========================================================================
    // PATCH
    // =========================================================================

    public function testEditingAsAnAnonymousCallerAnswers401() :void
    {
        $response = $this->controller( $this->usersModel( null ) )->patch( $this->anonymousRequest( 'PATCH' ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
    }

    public function testEditingWithoutUsersControllerAnswers500() :void
    {
        $response = $this->controller( $this->usersModel( null ) )->patch( $this->callerRequest( 'PATCH' ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'MeController is not fully wired (usersModel + usersController required)' ) ;
    }

    public function testEditingWithoutUsersModelAnswers500() :void
    {
        $usersController = $this->usersController() ;
        $usersController->expects( $this->never() )->method( 'patch' ) ;

        $response = $this->controller( null , $usersController )->patch( $this->callerRequest( 'PATCH' ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'MeController is not fully wired (usersModel + usersController required)' ) ;
    }

    /**
     * 🚨 A caller never disables their own account : `status` is refused, even null.
     */
    public function testTheStatusIsRefusedEvenWhenNull() :void
    {
        $usersController = $this->usersController() ;
        $usersController->expects( $this->never() )->method( 'patch' ) ;

        $request  = $this->callerRequest( 'PATCH' )->withParsedBody([ User::STATUS => null ]) ;
        $response = $this->controller( $this->usersModel( null ) , $usersController )->patch( $request , new Response() ) ;
        $body     = $this->body( $response ) ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $response->getStatusCode() ) ;
        $this->assertSame( 'The status field is not allowed on /me' , $body[ Output::DETAILS ] ?? null ) ;
        $this->assertSame( [ User::STATUS => [ 'The status field is not allowed.' ] ] , $body[ Output::ERRORS ] ?? null ) ;
    }

    public function testEditingAnUnknownCallerAnswers404() :void
    {
        $usersController = $this->usersController() ;
        $usersController->expects( $this->never() )->method( 'patch' ) ;

        $request  = $this->callerRequest( 'PATCH' )->withParsedBody([ Schema::GIVEN_NAME => 'Alice' ]) ;
        $response = $this->controller( $this->usersModel( null ) , $usersController )->patch( $request , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
    }

    /**
     * The edit is delegated to the users controller, under the `_key` of the caller.
     */
    public function testTheEditIsDelegatedUnderTheKeyOfTheCaller() :void
    {
        $request  = $this->callerRequest( 'PATCH' )->withParsedBody([ Schema::GIVEN_NAME => 'Alice' ]) ;
        $answered = new Response()->withStatus( HttpStatusCode::OK ) ;

        $usersController = $this->usersController() ;

        $usersController->expects( $this->once() )
                        ->method( 'patch' )
                        ->with( $request , $this->isInstanceOf( ResponseInterface::class ) , [ Arango::ID => self::CALLER_KEY ] )
                        ->willReturn( $answered ) ;

        $usersModel = $this->usersModel( null ) ;
        $usersModel->method( 'get' )->willReturn( (object) [ Schema::_KEY => self::CALLER_KEY ] ) ;

        $this->assertSame( $answered , $this->controller( $usersModel , $usersController )->patch( $request , new Response() ) ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * A request without authenticated caller.
     */
    private function anonymousRequest( string $method ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( $method , '/me' ) ;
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
     * A request carrying the authenticated caller.
     */
    private function callerRequest( string $method ) :ServerRequestInterface
    {
        return $this->anonymousRequest( $method )->withAttribute( RequestAttribute::USER_ID , self::CALLER_ID ) ;
    }

    /**
     * Builds the controller through its constructor, the dependencies given as instances.
     */
    private function controller( ?Documents $usersModel = null , ?UsersController $usersController = null ) :MeController
    {
        return new MeController
        (
            ControllerContainer::create( $usersController ? [ UsersController::class => $usersController ] : [] ) ,
            [
                MeController::USERS_MODEL      => $usersModel ,
                MeController::USERS_CONTROLLER => $usersController ? UsersController::class : null ,
            ]
        ) ;
    }

    /**
     * A users controller double, its constructor skipped.
     */
    private function usersController() :UsersController
    {
        return $this->getMockBuilder( UsersController::class )
                    ->disableOriginalConstructor()
                    ->onlyMethods([ 'authorizerForRequest' , 'patch' ])
                    ->getMock() ;
    }

    /**
     * A users model answering the given user to any read, until a test says otherwise.
     */
    private function usersModel( ?object $user ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        if( $user !== null )
        {
            $model->method( 'get' )->willReturn( $user ) ;
        }

        return $model ;
    }
}
