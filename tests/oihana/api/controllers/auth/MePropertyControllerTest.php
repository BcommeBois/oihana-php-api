<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\MePropertyController;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\controllers\enums\ControllerParam;
use oihana\controllers\enums\Skin;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\Role;
use xyz\oihana\schema\auth\User;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;

/**
 * Essays the `/me/*` property routes : the caller is read by their Zitadel
 * identifier with the full skin, and only the configured property is answered.
 */
#[CoversClass( MePropertyController::class )]
final class MePropertyControllerTest extends TestCase
{
    private const string CALLER_ID = '600001' ;

    public function testAnAnonymousCallerAnswers401() :void
    {
        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , '/me/roles' ) ;
        $response = $this->controller( $this->usersModel( null ) , User::ROLES )->get( $request , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
    }

    public function testAMissingUsersModelAnswers500() :void
    {
        $response = $this->controller( null , User::ROLES )->get( $this->callerRequest() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Users model or property not configured' ) ;
    }

    public function testAMissingPropertyAnswers500() :void
    {
        $response = $this->controller( $this->usersModel( null ) , '' )->get( $this->callerRequest() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Users model or property not configured' ) ;
    }

    public function testAnUnknownCallerAnswers404() :void
    {
        $response = $this->controller( $this->usersModel( null ) , User::ROLES )->get( $this->callerRequest() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
    }

    /**
     * The caller is read by their identifier, hydrated with the full skin, and
     * only the configured property travels back.
     */
    public function testOnlyTheConfiguredPropertyIsAnswered() :void
    {
        $user = (object)
        [
            Schema::_KEY => '500001' ,
            Schema::NAME => 'Alice' ,
            User::ROLES  => [ (object) [ Schema::NAME => 'editor' , Role::LEVEL => 50 ] ] ,
        ] ;

        $usersModel = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $usersModel->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => $init === [ Arango::KEY => Schema::IDENTIFIER , Arango::VALUE => self::CALLER_ID , Arango::SKIN => Skin::FULL ] ? $user : null
        ) ;

        $response = $this->controller( $usersModel , User::ROLES )->get( $this->callerRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [ [ Schema::NAME => 'editor' , Role::LEVEL => 50 ] ] , $this->body( $response )[ Output::RESULT ] ?? null ) ;
    }

    /**
     * The definition may name a lighter skin, and the request has no say in it.
     */
    public function testTheAccountIsReadWithTheSkinOfTheDefinition() :void
    {
        $skins = [] ;
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturnCallback( function( array $init ) use ( &$skins ) :object
        {
            $skins[] = $init[ Arango::SKIN ] ?? null ;

            return (object) [ User::IDENTITIES => [] ] ;
        }) ;

        $request = $this->callerRequest()->withQueryParams([ ControllerParam::SKIN => Skin::FULL ]) ;

        $this->controller( $model , User::IDENTITIES , [ ControllerParam::SKIN_DEFAULT => Skin::COMPACT ] )->get( $request , new Response() ) ;
        $this->controller( $model , User::IDENTITIES , [ ControllerParam::SKIN_DEFAULT => null          ] )->get( $request , new Response() ) ;

        $this->assertSame( [ Skin::COMPACT , Skin::FULL ] , $skins ) ;
    }

    /**
     * A property the user document does not carry answers null, not an error.
     */
    public function testAnAbsentPropertyAnswersNull() :void
    {
        $response = $this->controller( $this->usersModel( (object) [ Schema::_KEY => '500001' ] ) , User::PERMISSIONS )->get( $this->callerRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertNull( $this->body( $response )[ Output::RESULT ] ?? null ) ;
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
    private function callerRequest() :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/me/roles' )
                                         ->withAttribute( RequestAttribute::USER_ID , self::CALLER_ID ) ;
    }

    /**
     * Builds the controller through its constructor.
     *
     * @param array<string, mixed> $options
     */
    private function controller( ?Documents $usersModel , string $property , array $options = [] ) :MePropertyController
    {
        return new MePropertyController
        (
            ControllerContainer::create() ,
            [
                MePropertyController::USERS_MODEL => $usersModel ,
                MePropertyController::PROPERTY    => $property ,
                ...$options ,
            ]
        ) ;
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
