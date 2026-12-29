<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\UsersController;
use oihana\api\controllers\auth\UsersInviteController;
use oihana\api\enums\ApiReason;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\enums\Output;
use oihana\files\enums\FileMimeType;
use oihana\models\enums\ModelParam;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\business\UserProfile;
use xyz\oihana\schema\auth\Role;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

use Closure;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Stringable;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\http\RefusalAssertionTrait ;
use tests\oihana\api\medias\MediaHeldFixtureTrait;
use tests\oihana\api\middlewares\RecordingLogger;

/**
 * Tests for the UsersController: Zitadel sync, role assignment, and level enforcement.
 *
 * Uses reflection to bypass the heavy DI constructor and inject mocked dependencies ;
 * the constructor itself is essayed once, on a container holding the dependencies
 * its init names.
 *
 * Beyond the Zitadel and role steps, the essays walk every guard of the three
 * verbs in their order — the profile-based creation and the email collision of
 * POST, the self-edit exemption, the superadmin immutability and the level
 * hierarchy of PATCH, the self-delete and level guards of DELETE — and the
 * mapping of an unexpected failure to an error response instead of an uncaught
 * exception.
 */
#[CoversClass( UsersController::class )]
#[AllowMockObjectsWithoutExpectations]
class UsersControllerTest extends TestCase
{
    use RefusalAssertionTrait ;

    use MediaHeldFixtureTrait ;

    /**
     * Creates a UsersController bypassing the DI-heavy constructor.
     *
     * @param Documents|null     $model         The main users model.
     * @param ZitadelClient|null $zitadelClient The Zitadel client (optional).
     * @param Edges|null         $userHasRoles  The user-has-roles edge model.
     * @param Documents|null     $rolesModel    The roles model.
     * @param Documents|null     $usersModel    The users model (for level resolution).
     * @param string             $defaultRole   The default role name.
     */
    private function createController
    (
        ?Documents             $model                 = null ,
        ?ZitadelClient         $zitadelClient         = null ,
        ?Edges                 $userHasRoles          = null ,
        ?Documents             $rolesModel            = null ,
        ?Documents             $usersModel            = null ,
        string                 $defaultRole           = 'guest' ,
        ?UsersInviteController $usersInviteController = null ,
    )
    :UsersController
    {
        $ref        = new ReflectionClass( UsersController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        if( $model )
        {
            $ref->getProperty( 'model' )->setValue( $controller , $model ) ;
        }

        $ref->getProperty( 'validator' )->setValue( $controller , new Validator() ) ;
        $ref->getProperty( 'zitadelClient' )->setValue( $controller , $zitadelClient ) ;
        $ref->getProperty( 'userHasRoles' )->setValue( $controller , $userHasRoles ) ;
        $ref->getProperty( 'rolesModel' )->setValue( $controller , $rolesModel ) ;
        $ref->getProperty( 'usersModel' )->setValue( $controller , $usersModel ) ;
        $ref->getProperty( 'defaultRole' )->setValue( $controller , $defaultRole ) ;
        $ref->getProperty( 'usersInviteController' )->setValue( $controller , $usersInviteController ) ;

        return $controller ;
    }

    /**
     * Creates a Documents mock with preconfigured methods.
     *
     * `list` is stubbed by default to return an empty array, which lets the
     * email-uniqueness pre-check in UsersController::post() resolve to "no
     * existing user" without hitting the real Documents pipeline (BindTrait
     * requires an initialized $collection).
     */
    private function createDocumentsMock
    (
        ?object $getResult    = null ,
        bool    $existResult  = false ,
        ?object $insertResult = null ,
        ?object $deleteResult = null ,
        array   $listResult   = []
    )
    :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' , 'insert' , 'delete' , 'list' ])
            ->getMock() ;

        $mock->method( 'get' )->willReturn( $getResult ) ;
        $mock->method( 'exist' )->willReturn( $existResult ) ;
        $mock->method( 'insert' )->willReturn( $insertResult ) ;
        $mock->method( 'delete' )->willReturn( $deleteResult ) ;
        $mock->method( 'list' )->willReturn( $listResult ) ;

        return $mock ;
    }

    /**
     * Creates a usersModel mock that returns a user with the given max level.
     */
    private function createUsersModelWithLevel( int $maxLevel ) :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' ])
            ->getMock() ;

        $user = new stdClass() ;
        $user->roles = [ (object) [ Role::LEVEL => $maxLevel ] ] ;

        $mock->method( 'get' )->willReturn( $user ) ;

        return $mock ;
    }

    /**
     * Creates a rolesModel mock that returns different roles by _key.
     *
     * @param array<string,stdClass> $roles Map of _key => role object.
     */
    private function createRolesModel( array $roles ) :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' ])
            ->getMock() ;

        $mock->method( 'get' )->willReturnCallback
        (
            function( array $init ) use ( $roles )
            {
                $key = $init[ Arango::VALUE ] ?? null ;
                return $roles[ $key ] ?? null ;
            }
        ) ;

        return $mock ;
    }

    /**
     * Creates an authenticated request with the userId attribute set.
     */
    private function createAuthRequest( string $method , string $uri , ?array $body = null ) :ServerRequestInterface
    {
        $request = ( new ServerRequestFactory() )->createServerRequest( $method , $uri ) ;
        $request = $request->withAttribute( RequestAttribute::USER_ID , 'test-user-id' ) ;

        if( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        return $request ;
    }

    // =========================================================================
    // DELETE : Zitadel sync
    // =========================================================================

    public function testDeleteUserWithZitadelSyncsRemoval() :void
    {
        $user = new stdClass() ;
        $user->_key       = '1' ;
        $user->identifier = 'zitadel-123' ;

        $deleted = new stdClass() ;
        $deleted->_key = '1' ;

        $model = $this->createDocumentsMock( getResult: $user , existResult: true , deleteResult: $deleted ) ;

        $zitadel = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'deleteUser' ])
            ->getMock() ;

        $zitadel->expects( $this->once() )->method( 'deleteUser' )->with( 'zitadel-123' )->willReturn( (object) [] ) ;

        $controller = $this->createController( model: $model , zitadelClient: $zitadel ) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'DELETE' , '/users/1' ) ;
        $result  = $controller->delete( $request , new Response() , [ Arango::ID => '1' ] ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
    }

    /**
     * A user linked to Zitadel is not deleted without the Zitadel client : its
     * account would stay on Zitadel with no row left to find it by.
     */
    public function testDeleteLinkedUserWithoutZitadelAnswers503AndDeletesNothing() :void
    {
        $user = new stdClass() ;
        $user->_key       = '2' ;
        $user->identifier = 'zitadel-456' ;

        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' , 'insert' , 'delete' , 'list' ])
            ->getMock() ;

        $model->method( 'get' )->willReturn( $user ) ;
        $model->method( 'exist' )->willReturn( true ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $controller = $this->createController( model: $model ) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'DELETE' , '/users/2' ) ;
        $result  = $controller->delete( $request , new Response() , [ Arango::ID => '2' ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( HttpStatusCode::SERVICE_UNAVAILABLE , $result->getStatusCode() ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertSame( 'zitadel_not_configured' , $body[ 'reason' ] ?? null ) ;
    }

    /**
     * When Zitadel refuses — or the account is already gone — the deletion goes
     * on and says the account may stay on Zitadel.
     */
    public function testDeleteWhenZitadelRefusesStillDeletesAndWarns() :void
    {
        $user = new stdClass() ;
        $user->_key       = '4' ;
        $user->identifier = 'zitadel-789' ;

        $model = $this->createDocumentsMock( getResult: $user , existResult: true , deleteResult: (object) [ '_key' => '4' ] ) ;

        $zitadel = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'deleteUser' ])
            ->getMock() ;

        $zitadel->expects( $this->once() )->method( 'deleteUser' )->willReturn( null ) ;

        $warnings   = [] ;
        $controller = $this->createController( model: $model , zitadelClient: $zitadel ) ;

        $controller->setLogger( new class( function( string $message ) use ( &$warnings ) :void { $warnings[] = $message ; } ) extends AbstractLogger
        {
            public function __construct( private readonly Closure $record ) {}

            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                if( $level === LogLevel::WARNING )
                {
                    ( $this->record )( (string) $message ) ;
                }
            }
        }) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'DELETE' , '/users/4' ) ;
        $result  = $controller->delete( $request , new Response() , [ Arango::ID => '4' ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( HttpStatusCode::OK , $result->getStatusCode() ) ;
        $this->assertCount( 1 , $warnings ) ;
        $this->assertStringContainsString( 'may stay on Zitadel' , $warnings[ 0 ] ) ;
    }

    public function testDeleteUserWithoutIdentifierSkipsZitadel() :void
    {
        $user = new stdClass() ;
        $user->_key = '3' ;

        $deleted = new stdClass() ;
        $deleted->_key = '3' ;

        $model = $this->createDocumentsMock( getResult: $user , existResult: true , deleteResult: $deleted ) ;

        $zitadel = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'deleteUser' ])
            ->getMock() ;

        $zitadel->expects( $this->never() )->method( 'deleteUser' ) ;

        $controller = $this->createController( model: $model , zitadelClient: $zitadel ) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'DELETE' , '/users/3' ) ;
        $result  = $controller->delete( $request , new Response() , [ Arango::ID => '3' ] ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
    }

    // =========================================================================
    // DELETE : protected user + superadmin immutability guards
    // =========================================================================

    /**
     * Builds a rolesModel that resolves the bootstrap `superadmin` role
     * by name — matches the lookup signature of `findSuperadminRole`.
     */
    private function createSuperadminRolesModel() :Documents
    {
        return $this->createRolesModel
        ([
            // No `_id` : the roles model does not project it.
            'superadmin' => (object) [ '_key' => 'sa' , 'name' => 'superadmin' , Role::LEVEL => 1000 ] ,
        ]) ;
    }

    /**
     * Builds a `user_has_roles` Edges double whose `count()` returns a
     * preconfigured value. Used to drive the superadmin membership
     * guard. Its two ends carry the collections the guard builds the
     * user and role ids from.
     */
    private function createUserHasRolesEdgesWithCount( int $count = 0 ) :Edges
    {
        $users = $this->createDocumentsMock() ;
        $roles = $this->createDocumentsMock() ;

        $users->collection = 'users' ;
        $roles->collection = 'roles' ;

        return new class( $count , $users , $roles ) extends Edges
        {
            public function __construct( private readonly int $countResult , Documents $from , Documents $to )
            {
                $this->from = $from ;
                $this->to   = $to   ;
            }

            public function __destruct() { /* skip parent : its vertices never connected their signals */ }

            public function count( array $init = [] ) :int
            {
                return $this->countResult ;
            }
        } ;
    }

    public function testDeleteRefusesProtectedUser() :void
    {
        $user = new stdClass() ;
        $user->_key       = '99' ;
        $user->identifier = 'zid-protected' ;
        $user->protected  = true ;

        $model      = $this->createDocumentsMock( getResult: $user , existResult: true ) ;
        $controller = $this->createController( model: $model ) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'DELETE' , '/users/99' ) ;
        $result  = $controller->delete( $request , new Response() , [ Arango::ID => '99' ] ) ;

        $this->assertEquals( 403 , $result->getStatusCode() ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;
        $this->assertEquals( 'protected_user' , $body[ 'reason' ] ?? null ) ;
    }

    public function testDeleteRefusesSuperadminUser() :void
    {
        $user = new stdClass() ;
        $user->_key       = '50' ;
        $user->identifier = 'zid-sa-target' ;

        $model        = $this->createDocumentsMock( getResult: $user , existResult: true ) ;
        $rolesModel   = $this->createSuperadminRolesModel() ;
        $userHasRoles = $this->createUserHasRolesEdgesWithCount( 1 ) ;

        $controller = $this->createController
        (
            model:        $model ,
            userHasRoles: $userHasRoles ,
            rolesModel:   $rolesModel
        ) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'DELETE' , '/users/50' ) ;
        $result  = $controller->delete( $request , new Response() , [ Arango::ID => '50' ] ) ;

        $this->assertEquals( 403 , $result->getStatusCode() ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;
        $this->assertEquals( 'superadmin_immutable_via_api' , $body[ 'reason' ] ?? null ) ;
    }

    public function testDeleteAllowsRegularUserWhenSuperadminGuardsArmed() :void
    {
        // Confirms that the new guards do not regress the happy path :
        // the rolesModel + userHasRoles are wired (so the SA guard runs)
        // but the membership count is 0 — DELETE proceeds normally.
        $user = new stdClass() ;
        $user->_key       = '60' ;
        $user->identifier = 'zid-regular' ;

        $deleted       = (object) [ '_key' => '60' ] ;
        $model         = $this->createDocumentsMock( getResult: $user , existResult: true , deleteResult: $deleted ) ;
        $rolesModel    = $this->createSuperadminRolesModel() ;
        $userHasRoles  = $this->createUserHasRolesEdgesWithCount( 0 ) ;

        $zitadel = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'deleteUser' ])
            ->getMock() ;

        $zitadel->method( 'deleteUser' )->willReturn( (object) [] ) ;

        $controller = $this->createController
        (
            model:         $model ,
            zitadelClient: $zitadel ,
            userHasRoles:  $userHasRoles ,
            rolesModel:    $rolesModel
        ) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'DELETE' , '/users/60' ) ;
        $result  = $controller->delete( $request , new Response() , [ Arango::ID => '60' ] ) ;

        $this->assertEquals( 200 , $result->getStatusCode() ) ;
    }

    // =========================================================================
    // POST : Role assignment with level enforcement
    // =========================================================================

    public function testPostWithHigherLevelRoleReturnsForbidden() :void
    {
        $adminRole = (object) [ '_key' => 'r1' , 'name' => 'admin' , Role::LEVEL => 100 ] ;

        $rolesModel = $this->createRolesModel([ 'r1' => $adminRole ]) ;
        $usersModel = $this->createUsersModelWithLevel( 50 ) ;

        $controller = $this->createController( rolesModel: $rolesModel , usersModel: $usersModel ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' ,
        [
            'givenName'  => 'John' ,
            'familyName' => 'Doe' ,
            'email'      => 'john@example.com' ,
            'roles'      => [ 'r1' ] ,
        ]) ;

        $result = $controller->post( $request , new Response() ) ;

        $this->assertEquals( 403 , $result->getStatusCode() ) ;
    }

    public function testPostWithNonExistentRoleReturnsForbidden() :void
    {
        $rolesModel = $this->createRolesModel([]) ;
        $usersModel = $this->createUsersModelWithLevel( 1000 ) ;

        $controller = $this->createController( rolesModel: $rolesModel , usersModel: $usersModel ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' ,
        [
            'givenName'  => 'John' ,
            'familyName' => 'Doe' ,
            'email'      => 'john@example.com' ,
            'roles'      => [ 'nonexistent' ] ,
        ]) ;

        $result = $controller->post( $request , new Response() ) ;

        $this->assertEquals( 403 , $result->getStatusCode() ) ;
    }

    public function testPostWithEqualLevelRoleDoesNotReturnForbidden() :void
    {
        $editorRole = (object) [ '_key' => 'r2' , 'name' => 'editor' , Role::LEVEL => 50 ] ;

        $model      = $this->createDocumentsMock( insertResult: (object) [ '_key' => '10' ] ) ;
        $rolesModel = $this->createRolesModel([ 'r2' => $editorRole ]) ;
        $usersModel = $this->createUsersModelWithLevel( 50 ) ;

        $edges = $this->getMockBuilder( Edges::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'insertEdge' ])
            ->getMock() ;

        $edges->method( 'insertEdge' ) ;

        $controller = $this->createController
        (
            model:         $model ,
            zitadelClient: $this->createZitadelClient( found: (object) [ 'id' => 'zid-10' ] ) ,
            userHasRoles:  $edges ,
            rolesModel:    $rolesModel ,
            usersModel:    $usersModel
        ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' ,
        [
            'givenName'  => 'Jane' ,
            'familyName' => 'Doe' ,
            'email'      => 'jane@example.com' ,
            'roles'      => [ 'r2' ] ,
        ]) ;

        $result = $controller->post( $request , new Response() ) ;

        $this->assertNotEquals( 403 , $result->getStatusCode() ) ;
    }

    // =========================================================================
    // POST : sendInvitation flag
    // =========================================================================

    /**
     * Builds a UsersInviteController mock that exposes a counter on its post() calls.
     */
    private function createInviteSpy() :UsersInviteController
    {
        return $this->getMockBuilder( UsersInviteController::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'post' ])
            ->getMock() ;
    }

    public function testPostWithoutSendInvitationFlagTriggersAutoInvite() :void
    {
        $created     = (object) [ '_key' => '20' , 'identifier' => 'zid-20' ] ;
        $model       = $this->createDocumentsMock( getResult: $created , insertResult: $created ) ;
        $rolesModel  = $this->createRolesModel([]) ;
        $usersModel  = $this->createUsersModelWithLevel( 1000 ) ;
        $inviteSpy   = $this->createInviteSpy() ;

        $inviteSpy->expects( $this->once() )
            ->method( 'post' )
            ->with
            (
                $this->anything() ,
                $this->anything() ,
                [ Arango::ID => '20' ]
            )
            ->willReturn( new Response() ) ;

        $controller = $this->createController
        (
            model:                 $model ,
            zitadelClient:         $this->createZitadelClient( found: (object) [ 'id' => $created->identifier ] ) ,
            rolesModel:            $rolesModel ,
            usersModel:            $usersModel ,
            usersInviteController: $inviteSpy
        ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' ,
        [
            'givenName'  => 'Iris' ,
            'familyName' => 'Doe' ,
            'email'      => 'iris@example.com' ,
        ]) ;

        $controller->post( $request , new Response() ) ;
    }

    public function testPostWithSendInvitationTrueTriggersAutoInvite() :void
    {
        $created     = (object) [ '_key' => '21' , 'identifier' => 'zid-21' ] ;
        $model       = $this->createDocumentsMock( getResult: $created , insertResult: $created ) ;
        $rolesModel  = $this->createRolesModel([]) ;
        $usersModel  = $this->createUsersModelWithLevel( 1000 ) ;
        $inviteSpy   = $this->createInviteSpy() ;

        $inviteSpy->expects( $this->once() )
            ->method( 'post' )
            ->willReturn( new Response() ) ;

        $controller = $this->createController
        (
            model:                 $model ,
            zitadelClient:         $this->createZitadelClient( found: (object) [ 'id' => $created->identifier ] ) ,
            rolesModel:            $rolesModel ,
            usersModel:            $usersModel ,
            usersInviteController: $inviteSpy
        ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' ,
        [
            'givenName'      => 'Jack' ,
            'familyName'     => 'Doe' ,
            'email'          => 'jack@example.com' ,
            'sendInvitation' => true ,
        ]) ;

        $controller->post( $request , new Response() ) ;
    }

    public function testPostWithSendInvitationFalseSkipsAutoInvite() :void
    {
        $created     = (object) [ '_key' => '22' , 'identifier' => 'zid-22' ] ;
        $model       = $this->createDocumentsMock( getResult: $created , insertResult: $created ) ;
        $rolesModel  = $this->createRolesModel([]) ;
        $usersModel  = $this->createUsersModelWithLevel( 1000 ) ;
        $inviteSpy   = $this->createInviteSpy() ;

        $inviteSpy->expects( $this->never() )->method( 'post' ) ;

        $controller = $this->createController
        (
            model:                 $model ,
            zitadelClient:         $this->createZitadelClient( found: (object) [ 'id' => $created->identifier ] ) ,
            rolesModel:            $rolesModel ,
            usersModel:            $usersModel ,
            usersInviteController: $inviteSpy
        ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' ,
        [
            'givenName'      => 'Karl' ,
            'familyName'     => 'Doe' ,
            'email'          => 'karl@example.com' ,
            'sendInvitation' => false ,
        ]) ;

        $controller->post( $request , new Response() ) ;
    }

    public function testPostWithNonBooleanSendInvitationReturns422() :void
    {
        $rolesModel = $this->createRolesModel([]) ;
        $usersModel = $this->createUsersModelWithLevel( 1000 ) ;

        $controller = $this->createController
        (
            rolesModel: $rolesModel ,
            usersModel: $usersModel
        ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' ,
        [
            'givenName'      => 'Lina' ,
            'familyName'     => 'Doe' ,
            'email'          => 'lina@example.com' ,
            'sendInvitation' => 'yes' ,
        ]) ;

        $result = $controller->post( $request , new Response() ) ;

        $this->assertEquals( 422 , $result->getStatusCode() ) ;
    }

    public function testPostStripsSendInvitationKeyFromInsertedBody() :void
    {
        $insertedDoc = null ;

        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' , 'insert' , 'delete' , 'list' ])
            ->getMock() ;

        $model->method( 'get' )->willReturn( null ) ;
        $model->method( 'exist' )->willReturn( false ) ;
        $model->method( 'list' )->willReturn( [] ) ;
        $model->method( 'insert' )
            ->willReturnCallback( function( array $init ) use ( &$insertedDoc )
            {
                $insertedDoc = $init[ Arango::DOC ] ?? null ;
                return (object) [ '_key' => '23' ] ;
            }) ;

        $rolesModel = $this->createRolesModel([]) ;
        $usersModel = $this->createUsersModelWithLevel( 1000 ) ;

        $controller = $this->createController
        (
            model:         $model ,
            zitadelClient: $this->createZitadelClient( found: (object) [ 'id' => 'zid-23' ] ) ,
            rolesModel:    $rolesModel ,
            usersModel:    $usersModel
        ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' ,
        [
            'givenName'      => 'Maya' ,
            'familyName'     => 'Doe' ,
            'email'          => 'maya@example.com' ,
            'sendInvitation' => false ,
        ]) ;

        $controller->post( $request , new Response() ) ;

        $this->assertIsArray( $insertedDoc , 'insert() should have been called with a document array' ) ;
        $this->assertArrayNotHasKey( 'sendInvitation' , $insertedDoc ) ;
        $this->assertArrayNotHasKey( 'roles'          , $insertedDoc ) ;
    }

    // =========================================================================
    // POST : Zitadel resolution (identifier link + active-account invite skip)
    // =========================================================================

    /**
     * Builds a ZitadelClient mock for the POST /users enrichment step.
     *
     * @param object|null $found   Returned by findUserByEmail() (null = not found).
     * @param object|null $created Returned by createUser() (the not-found branch).
     */
    private function createZitadelClient( ?object $found = null , ?object $created = null ) :ZitadelClient
    {
        $mock = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'findUserByEmail' , 'createUser' ])
            ->getMock() ;

        $mock->method( 'findUserByEmail' )->willReturn( $found ) ;
        $mock->method( 'createUser' )->willReturn( $created ) ;

        return $mock ;
    }

    /**
     * Builds a users model mock that captures the inserted document so a test
     * can assert on the enriched payload (e.g. the resolved `identifier`).
     */
    private function createInsertCapturingModel( ?array &$insertedDoc , string $newKey = '30' ) :Documents
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' , 'insert' , 'delete' , 'list' ])
            ->getMock() ;

        $created = (object) [ '_key' => $newKey ] ;

        // `get` returns the created doc so parent::post() can build a result
        // envelope carrying `result._key` (the value the invite step keys on).
        // The email-uniqueness pre-check keys on `list`, kept empty here.
        $model->method( 'get' )->willReturn( $created ) ;
        $model->method( 'exist' )->willReturn( false ) ;
        $model->method( 'list' )->willReturn( [] ) ;
        $model->method( 'insert' )
            ->willReturnCallback( function( array $init ) use ( &$insertedDoc , $created )
            {
                $insertedDoc = $init[ Arango::DOC ] ?? null ;
                return $created ;
            }) ;

        return $model ;
    }

    /**
     * The found-existing branch must read the Management v1 `id` field. The
     * previous `->userId` read was always null on a search result, leaving the
     * new Arango user unlinked (cannot log in). This guards that regression.
     */
    public function testPostLinksIdentifierFromExistingZitadelAccountById() :void
    {
        $insertedDoc = null ;

        $controller = $this->createController
        (
            model:         $this->createInsertCapturingModel( $insertedDoc ) ,
            zitadelClient: $this->createZitadelClient( found: (object) [ 'id' => 'zid-erin' , 'state' => 'USER_STATE_ACTIVE' ] ) ,
            rolesModel:    $this->createRolesModel([]) ,
            usersModel:    $this->createUsersModelWithLevel( 1000 ) ,
        ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' ,
        [
            'givenName'  => 'Erin' ,
            'familyName' => 'Doe' ,
            'email'      => 'erin@example.com' ,
        ]) ;

        $controller->post( $request , new Response() ) ;

        $this->assertIsArray( $insertedDoc ) ;
        $this->assertSame( 'zid-erin' , $insertedDoc[ 'identifier' ] ?? null ) ;
    }

    /**
     * An already-ACTIVE Zitadel account can log in immediately, so the
     * auto-invitation must be skipped even when sendInvitation is true.
     */
    public function testPostSkipsInvitationWhenExistingZitadelAccountIsActive() :void
    {
        $insertedDoc = null ;
        $inviteSpy   = $this->createInviteSpy() ;

        $inviteSpy->expects( $this->never() )->method( 'post' ) ;

        $controller = $this->createController
        (
            model:                 $this->createInsertCapturingModel( $insertedDoc ) ,
            zitadelClient:         $this->createZitadelClient( found: (object) [ 'id' => 'zid-erin' , 'state' => 'USER_STATE_ACTIVE' ] ) ,
            rolesModel:            $this->createRolesModel([]) ,
            usersModel:            $this->createUsersModelWithLevel( 1000 ) ,
            usersInviteController: $inviteSpy ,
        ) ;

        $logger = new RecordingLogger() ;
        $controller->setLogger( $logger ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' ,
        [
            'givenName'      => 'Erin' ,
            'familyName'     => 'Doe' ,
            'email'          => 'erin@example.com' ,
            'sendInvitation' => true ,
        ]) ;

        $controller->post( $request , new Response() ) ;

        $lines = implode( "\n" , array_column( $logger->lines , 'message' ) ) ;

        $this->assertStringContainsString( '"e•••@example.com" is already ACTIVE' , $lines ) ;
        $this->assertStringNotContainsString( 'erin@example.com' , $lines , 'the log never tells the whole address' ) ;
    }

    /**
     * A not-yet-activated (INITIAL) account still needs the invitation to set
     * its first password, so the auto-invitation must fire as usual.
     */
    public function testPostSendsInvitationWhenExistingZitadelAccountIsInitial() :void
    {
        $insertedDoc = null ;
        $inviteSpy   = $this->createInviteSpy() ;

        $inviteSpy->expects( $this->once() )->method( 'post' )->willReturn( new Response() ) ;

        $controller = $this->createController
        (
            model:                 $this->createInsertCapturingModel( $insertedDoc ) ,
            zitadelClient:         $this->createZitadelClient( found: (object) [ 'id' => 'zid-bob' , 'state' => 'USER_STATE_INITIAL' ] ) ,
            rolesModel:            $this->createRolesModel([]) ,
            usersModel:            $this->createUsersModelWithLevel( 1000 ) ,
            usersInviteController: $inviteSpy ,
        ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' ,
        [
            'givenName'      => 'Bob' ,
            'familyName'     => 'Doe' ,
            'email'          => 'bob@example.com' ,
            'sendInvitation' => true ,
        ]) ;

        $controller->post( $request , new Response() ) ;
    }

    // =========================================================================
    // POST : never a user without a Zitadel account, never a CBOR creation
    // =========================================================================

    /**
     * A user without a Zitadel id could never log in, nor be invited, nor be
     * created again under the same email : nothing is written.
     */
    public function testPostWithoutZitadelClientAnswers503AndWritesNothing() :void
    {
        $controller = $this->createController
        (
            model:      $this->createModelThatNeverInserts() ,
            rolesModel: $this->createRolesModel([]) ,
            usersModel: $this->createUsersModelWithLevel( 1000 )
        ) ;

        $result = $controller->post( $this->createAuthRequest( 'POST' , '/users' , $this->newUserBody() ) , new Response() ) ;

        $this->assertFailure( $result , HttpStatusCode::SERVICE_UNAVAILABLE , 'Zitadel client is not configured' ) ;
        $this->assertRefusal( $result , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::ZITADEL_NOT_CONFIGURED ) ;
    }

    /**
     * The checks the caller must fix anyway come before the Zitadel check.
     */
    public function testPostAboveTheCallerLevelAnswers403BeforeTheZitadelCheck() :void
    {
        $controller = $this->createController
        (
            model:      $this->createModelThatNeverInserts() ,
            rolesModel: $this->createRolesModel([ 'r1' => (object) [ '_key' => 'r1' , 'name' => 'admin' , Role::LEVEL => 100 ] ]) ,
            usersModel: $this->createUsersModelWithLevel( 50 )
        ) ;

        $result = $controller->post( $this->createAuthRequest( 'POST' , '/users' , [ ...$this->newUserBody() , 'roles' => [ 'r1' ] ] ) , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( HttpStatusCode::FORBIDDEN , $result->getStatusCode() ) ;
    }

    public function testPostWhenZitadelRefusesTheAccountAnswers502AndWritesNothing() :void
    {
        $controller = $this->createController
        (
            model:         $this->createModelThatNeverInserts() ,
            zitadelClient: $this->createZitadelClient( found: null , created: null ) ,
            rolesModel:    $this->createRolesModel([]) ,
            usersModel:    $this->createUsersModelWithLevel( 1000 )
        ) ;

        $result = $controller->post( $this->createAuthRequest( 'POST' , '/users' , $this->newUserBody() ) , new Response() ) ;

        $this->assertFailure( $result , HttpStatusCode::BAD_GATEWAY , 'Zitadel refused the user creation' ) ;
        $this->assertRefusal( $result , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
    }

    public function testPostWhenTheMatchedAccountHasNoIdAnswers502AndWritesNothing() :void
    {
        $controller = $this->createController
        (
            model:         $this->createModelThatNeverInserts() ,
            zitadelClient: $this->createZitadelClient( found: (object) [ 'state' => 'USER_STATE_ACTIVE' ] ) ,
            rolesModel:    $this->createRolesModel([]) ,
            usersModel:    $this->createUsersModelWithLevel( 1000 )
        ) ;

        $result = $controller->post( $this->createAuthRequest( 'POST' , '/users' , $this->newUserBody() ) , new Response() ) ;

        $this->assertFailure( $result , HttpStatusCode::BAD_GATEWAY , 'Zitadel refused the user creation' ) ;
        $this->assertRefusal( $result , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
    }

    /**
     * A body without email asks Zitadel nothing : it is left to the model
     * validation, never turned into a 502.
     */
    public function testPostWithoutEmailDoesNotAskZitadel() :void
    {
        $zitadel = $this->createMock( ZitadelClient::class ) ;
        $zitadel->expects( $this->never() )->method( 'findUserByEmail' ) ;
        $zitadel->expects( $this->never() )->method( 'createUser' ) ;

        $insertedDoc = null ;

        $controller = $this->createController
        (
            model:         $this->createInsertCapturingModel( $insertedDoc ) ,
            zitadelClient: $zitadel ,
            rolesModel:    $this->createRolesModel([]) ,
            usersModel:    $this->createUsersModelWithLevel( 1000 )
        ) ;

        $body = $this->newUserBody() ;
        unset( $body[ 'email' ] ) ;

        $result = $controller->post( $this->createAuthRequest( 'POST' , '/users' , $body ) , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertNotSame( HttpStatusCode::BAD_GATEWAY , $result->getStatusCode() ) ;
    }

    /**
     * The roles, the identity and the invitation read the new `_key` back from
     * the JSON response : a request asking for CBOR is refused before Zitadel
     * is asked and before anything is written.
     */
    public function testPostAskingForCborAnswers406AndWritesNothing() :void
    {
        $zitadel = $this->createMock( ZitadelClient::class ) ;
        $zitadel->expects( $this->never() )->method( 'findUserByEmail' ) ;
        $zitadel->expects( $this->never() )->method( 'createUser' ) ;

        $controller = $this->createController
        (
            model:         $this->createModelThatNeverInserts() ,
            zitadelClient: $zitadel ,
            rolesModel:    $this->createRolesModel([]) ,
            usersModel:    $this->createUsersModelWithLevel( 1000 )
        ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' , $this->newUserBody() )->withHeader( HttpHeader::ACCEPT , FileMimeType::CBOR ) ;

        $this->assertFailure( $controller->post( $request , new Response() ) , HttpStatusCode::NOT_ACCEPTABLE , 'This route answers in JSON only' ) ;
    }

    /**
     * A failure : its status and its `details`, written as JSON.
     */
    private function assertFailure( mixed $result , int $status , string $details ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( $status , $result->getStatusCode() ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertSame( $details , $body[ 'details' ] ?? null ) ;
    }

    /**
     * A users model on which the email-uniqueness pre-check finds no one, and
     * which must never insert.
     */
    private function createModelThatNeverInserts() :Documents
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' , 'insert' , 'delete' , 'list' ])
            ->getMock() ;

        $model->method( 'list' )->willReturn( [] ) ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        return $model ;
    }

    /**
     * The body of a fictional new user.
     *
     * @return array<string, string>
     */
    private function newUserBody() :array
    {
        return
        [
            'givenName'  => 'Jeanne' ,
            'familyName' => 'Martin' ,
            'email'      => 'jeanne.martin@example.com' ,
        ] ;
    }

    // =========================================================================
    // PATCH : names of a user linked to Zitadel
    // =========================================================================

    /**
     * A name change on a user linked to Zitadel needs the client : without it,
     * Arango would drift from the Zitadel profile.
     */
    public function testNamesOfALinkedUserWithoutZitadelAnswer503() :void
    {
        $result = $this->syncIdentity( (object) [ 'givenName' => 'Jeanne' , 'familyName' => 'Martin' , 'identifier' => 'zitadel-321' ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( HttpStatusCode::SERVICE_UNAVAILABLE , $result->getStatusCode() ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertSame( 'zitadel_not_configured' , $body[ 'reason' ] ?? null ) ;
    }

    /**
     * A user never linked to Zitadel keeps its Arango-only update.
     */
    public function testNamesOfAnUnlinkedUserProceedWithoutZitadel() :void
    {
        $this->assertNull( $this->syncIdentity( (object) [ 'givenName' => 'Jeanne' , 'familyName' => 'Martin' ] ) ) ;
    }

    /**
     * Runs the name sync of a PATCH renaming the given user, without a Zitadel client.
     */
    private function syncIdentity( object $current ) :mixed
    {
        $controller = $this->createController() ;
        $request    = $this->createAuthRequest( 'PATCH' , '/users/5' , [ 'givenName' => 'Jeanne-Marie' ] ) ;

        return new ReflectionMethod( $controller , 'syncIdentityToZitadel' )->invoke
        (
            $controller ,
            $request ,
            new Response() ,
            [ 'givenName' => 'Jeanne-Marie' ] ,
            $current
        ) ;
    }

    // =========================================================================
    // Constructor
    // =========================================================================

    /**
     * Every dependency is read from the container by the id its init key names.
     */
    public function testTheConstructorWiresTheDependenciesFromTheInit() :void
    {
        $model      = $this->createDocumentsMock() ;
        $rolesModel = $this->createRolesModel([]) ;
        $usersModel = $this->createUsersModelWithLevel( 100 ) ;
        $profiles   = $this->createRolesModel([]) ;
        $zitadel    = $this->createZitadelClient() ;

        $controller = new UsersController
        (
            ControllerContainer::create
            ([
                'users'    => $model ,
                'roles'    => $rolesModel ,
                'lookup'   => $usersModel ,
                'profiles' => $profiles ,
                'zitadel'  => $zitadel ,
            ]) ,
            [
                ModelParam::MODEL                    => 'users' ,
                UsersController::ROLES_MODEL         => 'roles' ,
                UsersController::USERS_MODEL         => 'lookup' ,
                UsersController::USER_PROFILES_MODEL => 'profiles' ,
                UsersController::ZITADEL_CLIENT      => 'zitadel' ,
                UsersController::DEFAULT_ROLE        => 'member' ,
            ]
        ) ;

        $properties = new ReflectionClass( $controller ) ;

        $this->assertSame( $model      , $controller->model ) ;
        $this->assertSame( $rolesModel , $properties->getProperty( 'rolesModel'        )->getValue( $controller ) ) ;
        $this->assertSame( $usersModel , $properties->getProperty( 'usersModel'        )->getValue( $controller ) ) ;
        $this->assertSame( $profiles   , $properties->getProperty( 'userProfilesModel' )->getValue( $controller ) ) ;
        $this->assertSame( $zitadel    , $properties->getProperty( 'zitadelClient'     )->getValue( $controller ) ) ;
        $this->assertSame( 'member'    , $properties->getProperty( 'defaultRole'       )->getValue( $controller ) ) ;
        $this->assertNull( $properties->getProperty( 'userHasIdentity' )->getValue( $controller ) ) ;
    }

    /**
     * Without the authorization stack, no field-level authorizer is built.
     */
    public function testNoAuthorizerIsBuiltWithoutTheAuthorizationStack() :void
    {
        $this->assertNull( $this->createController()->authorizerForRequest( $this->createAuthRequest( 'GET' , '/me' ) ) ) ;
    }

    // =========================================================================
    // POST : profile-based creation
    // =========================================================================

    public function testPostWithAProfileButNoOwnerAnswers422() :void
    {
        $controller = $this->createController( model: $this->createModelThatNeverInserts() ) ;

        $result = $controller->post( $this->createAuthRequest( 'POST' , '/users' , [ ...$this->newUserBody() , UsersController::PROFILE_KEY => 'seller' ] ) , new Response() ) ;

        $this->assertFailure( $result , HttpStatusCode::UNPROCESSABLE_ENTITY , '"profile" and "owner" must be provided together.' ) ;
        $this->assertRefusal( $result , HttpStatusCode::UNPROCESSABLE_ENTITY , ApiReason::PROFILE_OWNER_REQUIRED ) ;
    }

    public function testPostWithAProfileAndRolesAnswers422() :void
    {
        $controller = $this->createProfileController( model: $this->createModelThatNeverInserts() ) ;

        $result = $controller->post( $this->createAuthRequest( 'POST' , '/users' , [ ...$this->profileUserBody() , UsersController::ROLES_KEY => [ 'role-admin' ] ] ) , new Response() ) ;

        $this->assertFailure( $result , HttpStatusCode::UNPROCESSABLE_ENTITY , '"profile" and "roles" are mutually exclusive — the profile already sets the role.' ) ;
        $this->assertRefusal( $result , HttpStatusCode::UNPROCESSABLE_ENTITY , ApiReason::PROFILE_SETS_THE_ROLE ) ;
    }

    /**
     * The profile sets the role of the new user, and its owner becomes the
     * account's business identity ; neither key reaches the stored document.
     */
    public function testPostWithAProfileAssignsItsRoleAndLinksItsOwner() :void
    {
        $insertedDoc = null ;

        $userHasRoles = $this->getMockBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'insertEdge' ])->getMock() ;
        $userHasRoles->expects( $this->once() )->method( 'insertEdge' )->with( '40' , 'role-seller' ) ;

        $userHasIdentity = $this->getMockBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'existEdgeTo' , 'insertEdge' ])->getMock() ;
        $userHasIdentity->expects( $this->once() )->method( 'existEdgeTo' )->with( 'person-alice' )->willReturn( false ) ;
        $userHasIdentity->expects( $this->once() )->method( 'insertEdge' )->with( '40' , 'person-alice' ) ;

        $controller = $this->createProfileController
        (
            model:           $this->createInsertCapturingModel( $insertedDoc , '40' ) ,
            userHasRoles:    $userHasRoles ,
            userHasIdentity: $userHasIdentity ,
        ) ;

        $result = $controller->post( $this->createAuthRequest( 'POST' , '/users' , $this->profileUserBody() ) , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( HttpStatusCode::OK , $result->getStatusCode() ) ;
        $this->assertIsArray( $insertedDoc ) ;
        $this->assertArrayNotHasKey( UsersController::PROFILE_KEY , $insertedDoc ) ;
        $this->assertArrayNotHasKey( UsersController::OWNER_KEY   , $insertedDoc ) ;
        $this->assertSame( 'zid-alice' , $insertedDoc[ Schema::IDENTIFIER ] ?? null ) ;
    }

    /**
     * A person has one account : nothing is created for the one who already has theirs, in Zitadel or here.
     */
    public function testPostWithAnOwnerWhoHasAnAccountCreatesNothing() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'insert' , 'list' ])->getMock() ;

        $model->method( 'list' )->willReturn( [] ) ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $userHasIdentity = $this->getMockBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'existEdgeTo' , 'insertEdge' ])->getMock() ;
        $userHasIdentity->method( 'existEdgeTo' )->willReturn( true ) ;
        $userHasIdentity->expects( $this->never() )->method( 'insertEdge' ) ;

        $zitadel = $this->getMockBuilder( ZitadelClient::class )->disableOriginalConstructor()->onlyMethods([ 'createUser' , 'findUserByEmail' ])->getMock() ;
        $zitadel->expects( $this->never() )->method( $this->anything() ) ;

        $controller = $this->createProfileController( model: $model , userHasIdentity: $userHasIdentity ) ;

        new ReflectionClass( UsersController::class )->getProperty( 'zitadelClient' )->setValue( $controller , $zitadel ) ;

        $result = $controller->post( $this->createAuthRequest( 'POST' , '/users' , $this->profileUserBody() ) , new Response() ) ;

        $this->assertRefusal( $result , HttpStatusCode::CONFLICT , ApiReason::IDENTITY_ALREADY_TAKEN ) ;
    }

    /**
     * The roles are given once the document is written : the answer reads the user again, and their icon comes with it.
     */
    public function testPostAnswersTheRolesWithTheirIcon() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'insert' , 'list' ])->getMock() ;

        $model->method( 'list'   )->willReturn( [] ) ;
        $model->method( 'insert' )->willReturn( (object) [ Schema::_KEY => '40' ] ) ;
        $model->method( 'get'    )->willReturnCallback( static fn( array $init ) :object => (object)
        [
            Schema::_KEY => '40' ,
            User::ROLES  => array_key_exists( Arango::KEY , $init ) ? [ (object) [ Schema::_KEY => '7' ] ] : [] ,
        ]) ;

        $edges = $this->getMockBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'existEdgeTo' , 'insertEdge' ])->getMock() ;

        $controller = $this->createProfileController( model: $model , userHasRoles: $edges , userHasIdentity: $edges ) ;
        $properties = new ReflectionClass( UsersController::class ) ;

        $properties->getProperty( 'mediaHeld'       )->setValue( $controller , [ 'icon' => [ User::ROLES => $this->heldRoles() ] ] ) ;
        $properties->getProperty( 'mediaHeldReader' )->setValue( $controller , $this->heldReader() ) ;

        $request = $this->createAuthRequest( 'POST' , '/users' , $this->profileUserBody() )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
        $result  = $controller->post( $request , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertEquals
        (
            [ [ Schema::_KEY => '7' , 'icon' => self::heldShown( '42' ) ] ] ,
            json_decode( (string) $result->getBody() , true )[ 'result' ][ User::ROLES ] ?? null
        ) ;
    }

    // =========================================================================
    // POST : email collision, failures, missing model
    // =========================================================================

    public function testPostWithAnEmailAlreadyTakenAnswers409() :void
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'insert' ])
            ->getMock() ;

        $model->expects( $this->once() )->method( 'list' )->willReturn( [ (object) [ Schema::_KEY => '7' ] ] ) ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $result = $this->createController( model: $model , zitadelClient: $this->createZitadelClient() )->post( $this->createAuthRequest( 'POST' , '/users' , $this->newUserBody() ) , new Response() ) ;

        $this->assertFailure
        (
            $result ,
            HttpStatusCode::CONFLICT ,
            'A user already exists with email "jeanne.martin@example.com". Use POST /users/{id}/invite to re-send an invitation to that account instead of creating a new one.'
        ) ;
        $this->assertRefusal( $result , HttpStatusCode::CONFLICT , ApiReason::EMAIL_ALREADY_USED ) ;
    }

    /**
     * An unexpected failure is answered, never thrown out of the controller.
     */
    public function testPostWhenTheBaseFailsAnswers500() :void
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'insert' ])
            ->getMock() ;

        $model->expects( $this->once() )->method( 'list' )->willThrowException( new RuntimeException( 'the base is down' ) ) ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $result = $this->createController( model: $model , zitadelClient: $this->createZitadelClient() )->post( $this->createAuthRequest( 'POST' , '/users' , $this->newUserBody() ) , new Response() ) ;

        $this->assertFailure( $result , HttpStatusCode::INTERNAL_SERVER_ERROR , 'the base is down' ) ;
    }

    /**
     * Without a users model, no collision can be found : the creation goes on to
     * the next check.
     */
    public function testPostWithoutAModelFindsNoCollision() :void
    {
        $result = $this->createController()->post( $this->createAuthRequest( 'POST' , '/users' , $this->newUserBody() ) , new Response() ) ;

        $this->assertFailure( $result , HttpStatusCode::SERVICE_UNAVAILABLE , 'Zitadel client is not configured' ) ;
        $this->assertRefusal( $result , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::ZITADEL_NOT_CONFIGURED ) ;
    }

    /**
     * When the full re-read of the new user fails, the lean insert answer is kept
     * and the failure is warned.
     */
    public function testPostKeepsTheInsertAnswerWhenTheFullReadFails() :void
    {
        $created = (object) [ Schema::_KEY => '41' ] ;

        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'insert' , 'list' ])
            ->getMock() ;

        $model->method( 'list' )->willReturn( [] ) ;
        $model->method( 'insert' )->willReturn( $created ) ;
        $model->method( 'get' )->willReturnCallback( function( array $init ) use ( $created ) :object
        {
            if( array_key_exists( Arango::KEY , $init ) )
            {
                throw new RuntimeException( 'the base is down' ) ;
            }

            return $created ;
        }) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->createController
        (
            model:         $model ,
            zitadelClient: $this->createZitadelClient( found: (object) [ 'id' => 'zid-41' ] ) ,
            rolesModel:    $this->createRolesModel([]) ,
            usersModel:    $this->createUsersModelWithLevel( 1000 ) ,
        ) ;

        $controller->setLogger( $logger ) ;

        $result = $controller->post( $this->createAuthRequest( 'POST' , '/users' , [ ...$this->newUserBody() , UsersController::SEND_INVITATION_KEY => false ] ) , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( HttpStatusCode::OK , $result->getStatusCode() ) ;
        $this->assertSame( '41' , json_decode( (string) $result->getBody() , true )[ 'result' ][ Schema::_KEY ] ?? null ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertSame( 'refetchHydratedUser(41) failed: the base is down' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    // =========================================================================
    // PATCH : guards
    // =========================================================================

    /**
     * A user editing their own record is exempt from the superadmin and level
     * guards : the request reaches the generic update, which answers here that
     * the document does not exist.
     */
    public function testPatchOfOneselfSkipsTheGuards() :void
    {
        $self = (object) [ Schema::_KEY => '5' , Schema::IDENTIFIER => 'test-user-id' , User::MAX_LEVEL => 1000 ] ;

        $controller = $this->createController
        (
            model:        $this->createDocumentsMock( existResult: false ) ,
            userHasRoles: $this->createUserHasRolesEdgesWithCount( 1 ) ,
            rolesModel:   $this->createSuperadminRolesModel() ,
            usersModel:   $this->createUsersModelServing( $self , callerLevel: 1 ) ,
        ) ;

        $result = $controller->patch( $this->createAuthRequest( 'PATCH' , '/users/5' , [ Schema::DESCRIPTION => 'Editor' ] ) , new Response() , [ Arango::ID => '5' ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( HttpStatusCode::NOT_FOUND , $result->getStatusCode() ) ;
    }

    public function testPatchOfASuperadminAnswers403() :void
    {
        $target = (object) [ Schema::_KEY => '6' , Schema::IDENTIFIER => 'zid-bob' ] ;

        $controller = $this->createController
        (
            model:        $this->createModelThatNeverUpdates() ,
            userHasRoles: $this->createUserHasRolesEdgesWithCount( 1 ) ,
            rolesModel:   $this->createSuperadminRolesModel() ,
            usersModel:   $this->createUsersModelServing( $target , callerLevel: 1000 ) ,
        ) ;

        $result = $controller->patch( $this->createAuthRequest( 'PATCH' , '/users/6' , [ Schema::DESCRIPTION => 'Editor' ] ) , new Response() , [ Arango::ID => '6' ] ) ;

        $this->assertReason( $result , HttpStatusCode::FORBIDDEN , ApiReason::SUPERADMIN_IMMUTABLE_VIA_API ) ;
    }

    public function testPatchOfAUserAtOrAboveTheCallerAnswers403() :void
    {
        $target = (object) [ Schema::_KEY => '6' , Schema::IDENTIFIER => 'zid-bob' , User::MAX_LEVEL => 100 ] ;

        $controller = $this->createController
        (
            model:      $this->createModelThatNeverUpdates() ,
            usersModel: $this->createUsersModelServing( $target , callerLevel: 50 ) ,
        ) ;

        $result = $controller->patch( $this->createAuthRequest( 'PATCH' , '/users/6' , [ Schema::DESCRIPTION => 'Editor' ] ) , new Response() , [ Arango::ID => '6' ] ) ;

        $body = $this->assertReason( $result , HttpStatusCode::FORBIDDEN , ApiReason::LEVEL_HIERARCHY_VIOLATION ) ;

        $this->assertSame( 50  , $body[ UsersController::ACTOR_LEVEL  ] ?? null ) ;
        $this->assertSame( 100 , $body[ UsersController::TARGET_LEVEL ] ?? null ) ;
    }

    /**
     * A name change of a linked user without the Zitadel client stops before the
     * generic update.
     */
    public function testPatchOfANameWithoutZitadelAnswers503() :void
    {
        $self = (object) [ Schema::_KEY => '5' , Schema::IDENTIFIER => 'test-user-id' , Schema::GIVEN_NAME => 'Alice' ] ;

        $controller = $this->createController
        (
            model:      $this->createModelThatNeverUpdates() ,
            usersModel: $this->createUsersModelServing( $self , callerLevel: 1 ) ,
        ) ;

        $result = $controller->patch( $this->createAuthRequest( 'PATCH' , '/users/5' , [ Schema::GIVEN_NAME => 'Alicia' ] ) , new Response() , [ Arango::ID => '5' ] ) ;

        $this->assertReason( $result , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::ZITADEL_NOT_CONFIGURED ) ;
    }

    /**
     * Without an id there is no target to guard : the generic update answers.
     */
    public function testPatchWithoutIdIsLeftToTheGenericUpdate() :void
    {
        $usersModel = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;
        $usersModel->expects( $this->never() )->method( 'get' ) ;

        $controller = $this->createController
        (
            model:      $this->createDocumentsMock( existResult: false ) ,
            usersModel: $usersModel ,
        ) ;

        $result = $controller->patch( $this->createAuthRequest( 'PATCH' , '/users' , [ Schema::DESCRIPTION => 'Editor' ] ) , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( HttpStatusCode::NOT_FOUND , $result->getStatusCode() ) ;
    }

    public function testPatchWhenTheBaseFailsAnswers500() :void
    {
        $usersModel = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;
        $usersModel->expects( $this->once() )->method( 'get' )->willThrowException( new RuntimeException( 'the base is down' ) ) ;

        $controller = $this->createController( model: $this->createModelThatNeverUpdates() , usersModel: $usersModel ) ;

        $result = $controller->patch( $this->createAuthRequest( 'PATCH' , '/users/6' , [ Schema::DESCRIPTION => 'Editor' ] ) , new Response() , [ Arango::ID => '6' ] ) ;

        $this->assertFailure( $result , HttpStatusCode::INTERNAL_SERVER_ERROR , 'the base is down' ) ;
    }

    // =========================================================================
    // DELETE : guards
    // =========================================================================

    public function testDeleteWithoutIdAnswers400() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'delete' ])->getMock() ;
        $model->expects( $this->never() )->method( 'get' ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $result = $this->createController( model: $model )->delete( $this->createAuthRequest( 'DELETE' , '/users' ) , new Response() ) ;

        $this->assertFailure( $result , HttpStatusCode::BAD_REQUEST , 'No document ID provided.' ) ;
    }

    public function testDeleteOfOneselfAnswers403() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'delete' ])->getMock() ;
        $model->method( 'get' )->willReturn( (object) [ Schema::_KEY => '5' , Schema::IDENTIFIER => 'test-user-id' ] ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $result = $this->createController( model: $model )->delete( $this->createAuthRequest( 'DELETE' , '/users/5' ) , new Response() , [ Arango::ID => '5' ] ) ;

        $this->assertReason( $result , HttpStatusCode::FORBIDDEN , ApiReason::CANNOT_DELETE_SELF ) ;
    }

    public function testDeleteOfAUserAtOrAboveTheCallerAnswers403() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'delete' ])->getMock() ;
        $model->method( 'get' )->willReturn( (object) [ Schema::_KEY => '6' , Schema::IDENTIFIER => 'zid-bob' , User::MAX_LEVEL => 100 ] ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $controller = $this->createController( model: $model , usersModel: $this->createUsersModelWithLevel( 50 ) ) ;

        $result = $controller->delete( $this->createAuthRequest( 'DELETE' , '/users/6' ) , new Response() , [ Arango::ID => '6' ] ) ;

        $this->assertReason( $result , HttpStatusCode::FORBIDDEN , ApiReason::LEVEL_HIERARCHY_VIOLATION ) ;
    }

    public function testDeleteWhenTheBaseFailsAnswers500() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'delete' ])->getMock() ;
        $model->expects( $this->once() )->method( 'get' )->willThrowException( new RuntimeException( 'the base is down' ) ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $result = $this->createController( model: $model )->delete( $this->createAuthRequest( 'DELETE' , '/users/6' ) , new Response() , [ Arango::ID => '6' ] ) ;

        $this->assertFailure( $result , HttpStatusCode::INTERNAL_SERVER_ERROR , 'the base is down' ) ;
    }

    // =========================================================================
    // Helpers of the guards
    // =========================================================================

    /**
     * A refusal : its status and its `reason`, written as JSON. Returns the decoded body.
     *
     * @return array<string, mixed>
     */
    private function assertReason( mixed $result , int $status , string $reason ) :array
    {
        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( $status , $result->getStatusCode() ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertSame( $reason , $body[ Output::REASON ] ?? null ) ;

        return $body ;
    }

    /**
     * A users model on which neither the existence probe nor the write may run.
     */
    private function createModelThatNeverUpdates() :Documents
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'exist' , 'update' ])
            ->getMock() ;

        $model->expects( $this->never() )->method( 'exist' ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        return $model ;
    }

    /**
     * A controller set up for a creation from the `seller` profile, owned by Alice :
     * the profile, the person, the role it sets, a caller above it, and Zitadel.
     */
    private function createProfileController
    (
        Documents $model ,
        ?Edges    $userHasRoles    = null ,
        ?Edges    $userHasIdentity = null ,
    )
    :UsersController
    {
        $controller = $this->createController
        (
            model:         $model ,
            zitadelClient: $this->createZitadelClient( found: (object) [ 'id' => 'zid-alice' , 'state' => 'USER_STATE_INITIAL' ] ) ,
            userHasRoles:  $userHasRoles ,
            rolesModel:    $this->createRolesModel([ 'role-seller' => (object) [ Schema::_KEY => 'role-seller' , Schema::NAME => 'seller' , Role::LEVEL => 10 ] ]) ,
            usersModel:    $this->createUsersModelWithLevel( 100 ) ,
        ) ;

        $properties = new ReflectionClass( UsersController::class ) ;

        $properties->getProperty( 'userProfilesModel' )->setValue( $controller , $this->createRolesModel([ 'seller' => (object) [ 'role' => 'role-seller' , UserProfile::EXPECTED_TYPE => 'Employee' ] ]) ) ;
        $properties->getProperty( 'peopleModel'       )->setValue( $controller , $this->createRolesModel([ 'person-alice' => (object) [ 'additionalType' => 'Employee' ] ]) ) ;
        $properties->getProperty( 'userHasIdentity'   )->setValue( $controller , $userHasIdentity ) ;

        return $controller ;
    }

    /**
     * A users model serving the caller (read by identifier) with a single role of
     * the given level, and the given target otherwise.
     */
    private function createUsersModelServing( object $target , int $callerLevel ) :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' ])
            ->getMock() ;

        $mock->method( 'get' )->willReturnCallback( fn( array $init ) :object =>
            ( $init[ Arango::KEY ] ?? null ) === Schema::IDENTIFIER
                ? (object) [ User::ROLES => [ (object) [ Role::LEVEL => $callerLevel ] ] ]
                : $target
        ) ;

        return $mock ;
    }

    /**
     * The body of Alice Martin, created from the `seller` profile, without invitation.
     *
     * @return array<string, mixed>
     */
    private function profileUserBody() :array
    {
        return
        [
            Schema::GIVEN_NAME                   => 'Alice' ,
            Schema::FAMILY_NAME                  => 'Martin' ,
            Schema::EMAIL                        => 'alice.martin@example.com' ,
            UsersController::PROFILE_KEY         => 'seller' ,
            UsersController::OWNER_KEY           => 'person-alice' ,
            UsersController::SEND_INVITATION_KEY => false ,
        ] ;
    }
}
