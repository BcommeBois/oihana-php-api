<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\MeController;
use oihana\api\controllers\auth\UsersController;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\controllers\enums\ControllerParam;
use oihana\controllers\enums\Skin;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;
use oihana\exceptions\http\Error400;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\Permission;
use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\Oihana;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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
    private const string BASE_ROLE  = 'member' ;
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
     * The definition may name a lighter skin, and list those the request may ask for : a skin out of the list falls
     * back on the one of the definition, and the case does not matter.
     */
    #[DataProvider( 'skins' )]
    public function testTheSkinIsTheOneOfTheDefinitionUnlessAListedOneIsAskedFor( array $options , ?string $asked , string $expected ) :void
    {
        $users = [] ;
        $roles = [] ;

        $this->readWithSkins( $options , $asked , $users , $roles ) ;

        $this->assertSame( [ $expected ] , array_column( $users , Arango::SKIN ) ) ;
        $this->assertSame( [ $expected ] , array_column( $roles , Arango::SKIN ) , 'the inherited permissions have the fields of the others' ) ;
    }

    /**
     * @return array<string, array{ array<string, mixed> , ?string , string }>
     */
    public static function skins() :array
    {
        $light  = [ ControllerParam::SKIN_DEFAULT => Skin::COMPACT ] ;
        $listed = [ ...$light , ControllerParam::SKINS => [ Skin::COMPACT , Skin::FULL ] ] ;

        return
        [
            'nothing named'                         => [ []      , null           , Skin::FULL    ] ,
            'nothing named, the request asks'       => [ []      , Skin::INTERNAL , Skin::FULL    ] ,
            'a lighter one'                         => [ $light  , null           , Skin::COMPACT ] ,
            'a lighter one, the request asks'       => [ $light  , Skin::INTERNAL , Skin::COMPACT ] ,
            'a list, nothing asked'                 => [ $listed , null           , Skin::COMPACT ] ,
            'a list, one of it asked'               => [ $listed , 'FULL'         , Skin::FULL    ] ,
            'a list, one kept for the server asked' => [ $listed , Skin::INTERNAL , Skin::COMPACT ] ,
            'a list without a skin of its own'      => [ [ ControllerParam::SKINS => [ Skin::FULL ] ] , null , Skin::FULL ] ,
        ] ;
    }

    /**
     * Several skins at once are refused, as on the other routes, and nothing is read.
     */
    public function testSeveralSkinsAreRefused() :void
    {
        $this->expectException( Error400::class ) ;

        $this->readWithSkins( [ ControllerParam::SKINS => [ Skin::FULL ] ] , [ Skin::FULL ] ) ;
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
    // GET : the inherited permissions
    // =========================================================================

    /**
     * What the base role gives, without what the caller or one of his roles holds on its own — a permission read
     * as an object or as an array.
     */
    public function testTheInheritedPermissionsAreThoseNobodyHoldsOnTheirOwn() :void
    {
        $user = (object)
        [
            User::ROLES       => [ (object) [ User::PERMISSIONS => [ [ Oihana::SUBJECT => 'articles:list' ] ] ] , [ User::PERMISSIONS => null ] ] ,
            User::PERMISSIONS => [ new Permission([ Oihana::SUBJECT => 'articles:get' ]) ] ,
        ] ;

        $result = $this->readWithBaseRole( $user , [ 'articles:list' , 'articles:get' , 'articles:create' , 'comments:list' ] ) ;

        $this->assertSame( [ 'articles:create' , 'comments:list' ] , array_column( $result[ User::INHERITED_PERMISSIONS ] ?? [] , Oihana::SUBJECT ) ) ;
        $this->assertSame( [ 'articles:get' ] , array_column( $result[ User::PERMISSIONS ] , Oihana::SUBJECT ) , 'the own permissions do not change' ) ;
    }

    /**
     * The base role is read by its name with the full skin, and without the authorizer of the caller, who may
     * not be allowed to look at a role.
     */
    public function testTheBaseRoleIsReadWithoutTheAuthorizerOfTheCaller() :void
    {
        $read = null ;

        $this->readWithBaseRole( (object) [ User::ROLES => [ (object) [] ] ] , [ 'articles:list' ] , $read ) ;

        $this->assertSame( [ Arango::KEY => Schema::NAME , Arango::VALUE => self::BASE_ROLE , Arango::SKIN => Skin::FULL ] , $read ) ;
    }

    /**
     * The inheritance goes through a role : an account without any inherits nothing, and the base role is not read.
     */
    public function testAnAccountWithoutRoleInheritsNothing() :void
    {
        $read   = null ;
        $result = $this->readWithBaseRole( (object) [ User::ROLES => [] ] , [ 'articles:list' ] , $read ) ;

        $this->assertSame( [] , $result[ User::INHERITED_PERMISSIONS ] ?? null ) ;
        $this->assertNull( $read ) ;
    }

    /**
     * Everything held already : the list is empty, and stays a list.
     */
    public function testNothingMoreThanTheOwnOnesIsAnEmptyList() :void
    {
        $user = (object) [ User::ROLES => [ (object) [ User::PERMISSIONS => [ [ Oihana::SUBJECT => 'articles:list' ] ] ] ] ] ;

        $this->assertSame( [] , $this->readWithBaseRole( $user , [ 'articles:list' ] )[ User::INHERITED_PERMISSIONS ] ?? null ) ;
    }

    /**
     * 🚨 The roles the caller may not read are absent : what they inherit is not told either.
     */
    public function testTheInheritanceOfHiddenRolesIsNotTold() :void
    {
        $read   = null ;
        $result = $this->readWithBaseRole( (object) [ Schema::NAME => 'Alice' ] , [ 'articles:list' ] , $read ) ;

        $this->assertArrayNotHasKey( User::INHERITED_PERMISSIONS , $result ) ;
        $this->assertNull( $read ) ;
    }

    public function testABaseRoleNotFoundIsNotTold() :void
    {
        $this->assertArrayNotHasKey( User::INHERITED_PERMISSIONS , $this->readWithBaseRole( (object) [ User::ROLES => [ (object) [] ] ] , null ) ) ;
    }

    /**
     * Without a base role, the answer is the one of before.
     */
    public function testWithoutBaseRoleNothingIsTold() :void
    {
        $response = $this->controller( $this->usersModel( (object) [ User::ROLES => [ (object) [] ] ] ) )->get( $this->callerRequest( 'GET' ) , new Response() ) ;

        $this->assertArrayNotHasKey( User::INHERITED_PERMISSIONS , $this->body( $response )[ Output::RESULT ] ) ;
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
     * Reads `GET /me` with a base role, and returns the served user.
     *
     * @param object            $user     The caller, as the users model reads him.
     * @param list<string>|null $subjects The permissions of the base role ; null, the role is not found.
     * @param array|null        $read     Receives the options the base role is read with ; null when it is not read.
     *
     * @return array<string, mixed>
     */
    private function readWithBaseRole( object $user , ?array $subjects , ?array &$read = null ) :array
    {
        $rolesModel = $this->usersModel( null ) ;

        $rolesModel->method( 'get' )->willReturnCallback
        (
            function( array $init ) use ( &$read , $subjects ) :?object
            {
                $read = $init ;

                return $subjects === null ? null : (object)
                [
                    User::PERMISSIONS => array_map( fn( string $subject ) :Permission => new Permission([ Oihana::SUBJECT => $subject ]) , $subjects ) ,
                ] ;
            }
        ) ;

        $controller = new MeController
        (
            ControllerContainer::create() ,
            [
                MeController::BASE_ROLE   => self::BASE_ROLE ,
                MeController::ROLES_MODEL => $rolesModel ,
                MeController::USERS_MODEL => $this->usersModel( $user ) ,
            ]
        ) ;

        $response = $controller->get( $this->callerRequest( 'GET' ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

        return $this->body( $response )[ Output::RESULT ] ;
    }

    /**
     * Reads `GET /me` with a base role and the given skins, and keeps how the two models are read.
     *
     * @param array<string, mixed>       $options The skins of the definition.
     * @param string|list<string>|null   $asked   The skin the request asks for.
     * @param list<array<string, mixed>> $users   Receives the reads of the users model.
     * @param list<array<string, mixed>> $roles   Receives the reads of the roles model.
     */
    private function readWithSkins( array $options , string|array|null $asked , array &$users = [] , array &$roles = [] ) :void
    {
        $usersModel = $this->usersModel( null ) ;
        $rolesModel = $this->usersModel( null ) ;

        $usersModel->method( 'get' )->willReturnCallback( function( array $init ) use ( &$users ) :object
        {
            $users[] = $init ;
            return (object) [ User::ROLES => [ (object) [] ] ] ;
        }) ;

        $rolesModel->method( 'get' )->willReturnCallback( function( array $init ) use ( &$roles ) :object
        {
            $roles[] = $init ;
            return (object) [ User::PERMISSIONS => [] ] ;
        }) ;

        $controller = new MeController
        (
            ControllerContainer::create() ,
            [
                MeController::BASE_ROLE   => self::BASE_ROLE ,
                MeController::ROLES_MODEL => $rolesModel ,
                MeController::USERS_MODEL => $usersModel ,
                ...$options ,
            ]
        ) ;

        $request = $this->callerRequest( 'GET' )->withQueryParams( $asked === null ? [] : [ ControllerParam::SKIN => $asked ] ) ;

        $controller->get( $request , new Response() ) ;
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
