<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\auth\OwnedServicesAlerter;
use oihana\api\controllers\auth\UserStatusController;
use oihana\api\enums\ApiReason;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\controllers\enums\Skin;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;
use oihana\models\enums\ModelParam;
use oihana\zitadel\ZitadelClient;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\auth\Role;
use xyz\oihana\schema\constants\UserStatus;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LogLevel;

use ReflectionClass;
use RuntimeException;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\middlewares\RecordingLogger;

/**
 * A `user_has_roles` edges double counting a preset number of bonds, whose two
 * ends carry the collections the superadmin guard builds its ids from.
 */
class UserStatusUserHasRolesStub extends Edges
{
    /**
     * Sets the number every count answers.
     */
    public function __construct( private readonly int $countResult )
    {
        $this->from = new ReflectionClass( Documents::class )->newInstanceWithoutConstructor() ;
        $this->to   = new ReflectionClass( Documents::class )->newInstanceWithoutConstructor() ;

        $this->from->collection = 'users' ;
        $this->to->collection   = 'roles' ;
    }

    public function __destruct() { /* skip parent : its vertices never connected their signals */ }

    public function count( array $init = [] ) :int
    {
        return $this->countResult ;
    }
}

/**
 * Essays `PATCH /users/{id}/status` : the route id and the status value are
 * checked first, then the target must exist, the caller may not change their
 * own status, a superadmin is immutable, and the caller must stand strictly
 * above the target.
 *
 * The write itself is essayed on both transitions : `active → disabled` fires
 * the revocation of the sessions and of the tokens, the way back does not.
 * Every model, the edges and the logger are doubles — nothing reaches a base,
 * nor Zitadel.
 */
#[CoversClass( UserStatusController::class )]
class UserStatusControllerTest extends TestCase
{
    /**
     * What the last request wrote on the user.
     *
     * @var array<string, mixed>
     */
    private array $written = [] ;

    // =========================================================================
    // Constructor
    // =========================================================================

    public function testTheConstructorWiresTheDependenciesFromTheInit() :void
    {
        $model    = $this->documents() ;
        $roles    = $this->documents() ;
        $sessions = $this->documents() ;
        $edges    = new UserStatusUserHasRolesStub( 0 ) ;
        $zitadel  = $this->getMockBuilder( ZitadelClient::class )->disableOriginalConstructor()->onlyMethods([ 'deleteUser' ])->getMock() ;

        $zitadel->expects( $this->never() )->method( 'deleteUser' ) ;

        $controller = new UserStatusController
        (
            ControllerContainer::create
            ([
                'users'    => $model ,
                'roles'    => $roles ,
                'sessions' => $sessions ,
                'bonds'    => $edges ,
                'zitadel'  => $zitadel ,
            ]) ,
            [
                ModelParam::MODEL                    => 'users' ,
                UserStatusController::PROPERTY       => User::STATUS ,
                UserStatusController::ROLES_MODEL    => 'roles' ,
                UserStatusController::SESSIONS_MODEL => 'sessions' ,
                UserStatusController::USER_HAS_ROLES => 'bonds' ,
                UserStatusController::USERS_MODEL    => 'users' ,
                UserStatusController::ZITADEL_CLIENT => 'zitadel' ,
            ]
        ) ;

        $properties = new ReflectionClass( $controller ) ;

        $this->assertSame( $model        , $controller->model ) ;
        $this->assertSame( User::STATUS  , $properties->getProperty( 'property'      )->getValue( $controller ) ) ;
        $this->assertSame( $roles        , $properties->getProperty( 'rolesModel'    )->getValue( $controller ) ) ;
        $this->assertSame( $sessions     , $properties->getProperty( 'sessionsModel' )->getValue( $controller ) ) ;
        $this->assertSame( $edges        , $properties->getProperty( 'userHasRoles'  )->getValue( $controller ) ) ;
        $this->assertSame( $model        , $properties->getProperty( 'usersModel'    )->getValue( $controller ) ) ;
        $this->assertSame( $zitadel      , $properties->getProperty( 'zitadelClient' )->getValue( $controller ) ) ;
    }

    // =========================================================================
    // Request checks
    // =========================================================================

    public function testARouteWithoutIdAnswers400() :void
    {
        $result = $this->controller( $this->modelThatNeverWrites() )->patch( $this->request( UserStatus::DISABLED ) , new Response() ) ;

        $this->assertDetails( $result , HttpStatusCode::BAD_REQUEST , 'Missing user id in route' ) ;
    }

    public function testAnUnknownStatusAnswers422() :void
    {
        $result = $this->controller( $this->modelThatNeverWrites() )->patch( $this->request( 'archived' ) , new Response() , [ Arango::ID => 'bob-key' ] ) ;

        $body = $this->assertDetails( $result , HttpStatusCode::UNPROCESSABLE_ENTITY , 'status must be one of: active, disabled' ) ;

        $this->assertSame( [ UserStatusController::STATUS_KEY => 'invalid status value' ] , $body[ Output::ERRORS ] ?? null ) ;
    }

    public function testABodyThatIsNotAnArrayAnswers422() :void
    {
        $request = new ServerRequestFactory()->createServerRequest( 'PATCH' , '/users/bob-key/status' )->withAttribute( RequestAttribute::USER_ID , 'zid-alice' ) ;

        $result = $this->controller( $this->modelThatNeverWrites() )->patch( $request , new Response() , [ Arango::ID => 'bob-key' ] ) ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $result?->getStatusCode() ) ;
    }

    // =========================================================================
    // Guards
    // =========================================================================

    public function testAnUnknownUserAnswers404() :void
    {
        $result = $this->controller( $this->usersModel( null , writes: false ) )->patch( $this->request( UserStatus::DISABLED ) , new Response() , [ Arango::ID => 'bob-key' ] ) ;

        $this->assertDetails( $result , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
    }

    public function testOnesOwnStatusCannotBeChanged() :void
    {
        $alice = (object) [ Schema::_KEY => 'alice-key' , Schema::IDENTIFIER => 'zid-alice' , User::STATUS => UserStatus::ACTIVE ] ;

        $result = $this->controller( $this->usersModel( $alice , writes: false ) )->patch( $this->request( UserStatus::DISABLED ) , new Response() , [ Arango::ID => 'alice-key' ] ) ;

        $this->assertReason( $result , HttpStatusCode::FORBIDDEN , ApiReason::CANNOT_DISABLE_SELF ) ;
    }

    public function testASuperadminStatusCannotBeChanged() :void
    {
        $controller = $this->controller
        (
            $this->usersModel( $this->bob() , writes: false ) ,
            $this->superadminRolesModel() ,
            new UserStatusUserHasRolesStub( 1 )
        ) ;

        $result = $controller->patch( $this->request( UserStatus::DISABLED ) , new Response() , [ Arango::ID => 'bob-key' ] ) ;

        $this->assertReason( $result , HttpStatusCode::FORBIDDEN , ApiReason::SUPERADMIN_IMMUTABLE_VIA_API ) ;
    }

    public function testTheStatusOfAUserAtOrAboveTheCallerCannotBeChanged() :void
    {
        $controller = $this->controller
        (
            $this->usersModel( $this->bob() , callerLevel: 10 , writes: false ) ,
            $this->superadminRolesModel() ,
            new UserStatusUserHasRolesStub( 0 )
        ) ;

        $result = $controller->patch( $this->request( UserStatus::DISABLED ) , new Response() , [ Arango::ID => 'bob-key' ] ) ;

        $this->assertReason( $result , HttpStatusCode::FORBIDDEN , ApiReason::LEVEL_HIERARCHY_VIOLATION ) ;
    }

    // =========================================================================
    // Writes
    // =========================================================================

    /**
     * `active → disabled` writes the status, then revokes the active sessions
     * and the tokens of the user.
     */
    public function testDisablingAnActiveUserRevokesItsSessionsAndTokens() :void
    {
        $sessions = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' ])->getMock() ;
        $sessions->expects( $this->once() )->method( 'list' )->willReturn( [] ) ;

        $model  = $this->usersModel( $this->bob() , served: UserStatus::DISABLED ) ;
        $logger = new RecordingLogger() ;

        $controller = $this->controller( $model , sessionsModel: $sessions ) ;
        $controller->setLogger( $logger ) ;

        $result = $controller->patch( $this->request( UserStatus::DISABLED ) , new Response() , [ Arango::ID => 'bob-key' ] ) ;

        $this->assertResult( $result , UserStatus::DISABLED ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertStringStartsWith( 'revokeAllUserTokens:' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    public function testEnablingADisabledUserRevokesNothing() :void
    {
        $sessions = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' ])->getMock() ;
        $sessions->expects( $this->never() )->method( 'list' ) ;

        $bob = $this->bob() ;

        $bob->{ User::STATUS } = UserStatus::DISABLED ;

        $model = $this->usersModel( $bob , served: UserStatus::ACTIVE , written: UserStatus::ACTIVE ) ;

        $result = $this->controller( $model , sessionsModel: $sessions )->patch( $this->request( UserStatus::ACTIVE ) , new Response() , [ Arango::ID => 'bob-key' ] ) ;

        $this->assertResult( $result , UserStatus::ACTIVE ) ;
    }

    /**
     * The date of the disable is written once : disabled again, a user keeps the first one. Enabled, it has none.
     */
    public function testTheDateOfTheDisableIsKeptUntilTheUserIsEnabled() :void
    {
        $write = function( ?string $current , string $asked ) :array
        {
            $bob = $this->bob() ;

            $bob->{ User::STATUS } = $current ;

            $this->controller( $this->usersModel( $bob , served: $asked , written: $asked ) )
                 ->patch( $this->request( $asked ) , new Response() , [ Arango::ID => 'bob-key' ] ) ;

            return $this->written ;
        } ;

        foreach( [ UserStatus::ACTIVE , null ] as $current )
        {
            $before = gmdate( Iso8601Format::DATE_TIME_ZULU ) ;
            $date   = $write( $current , UserStatus::DISABLED )[ User::DISABLED_AT ] ;

            $this->assertGreaterThanOrEqual ( $before                                 , $date ) ;
            $this->assertLessThanOrEqual    ( gmdate( Iso8601Format::DATE_TIME_ZULU ) , $date ) ;
        }

        $this->assertSame( [ User::STATUS => UserStatus::DISABLED ] , $write( UserStatus::DISABLED , UserStatus::DISABLED ) ) ;
        $this->assertSame( [ User::STATUS => UserStatus::ACTIVE , User::DISABLED_AT => null ] , $write( UserStatus::DISABLED , UserStatus::ACTIVE ) ) ;
    }

    /**
     * The team is told once, when the account stops working : not when it is enabled, nor when it was disabled already.
     */
    public function testOnlyTheDisablingOfAnActiveUserIsToldToTheAlerterOfTheServices() :void
    {
        foreach
        (
            [
                [ UserStatus::ACTIVE   , UserStatus::DISABLED , [ 'bob-key' ] ] ,
                [ UserStatus::DISABLED , UserStatus::DISABLED , [] ] ,
                [ UserStatus::DISABLED , UserStatus::ACTIVE   , [] ] ,
            ]
            as [ $current , $asked , $expected ]
        )
        {
            $told    = [] ;
            $alerter = static::getStubBuilder( OwnedServicesAlerter::class )->disableOriginalConstructor()->onlyMethods([ 'onAccountDisabled' ])->getStub() ;

            $alerter->method( 'onAccountDisabled' )->willReturnCallback( static function( string $userKey ) use ( &$told ) :void { $told[] = $userKey ; } ) ;

            $bob = $this->bob() ;

            $bob->{ User::STATUS } = $current ;

            $result = $this->controller( $this->usersModel( $bob , served: $asked , written: $asked ) , servicesAlerter: $alerter )
                           ->patch( $this->request( $asked ) , new Response() , [ Arango::ID => 'bob-key' ] ) ;

            $this->assertResult( $result , $asked ) ;
            $this->assertSame( $expected , $told , "$current -> $asked" ) ;
        }
    }

    /**
     * The daily purge removed the user between the reading and the writing : nothing was enabled, and nothing is revoked nor told.
     */
    public function testAUserRemovedSinceItWasReadAnswers404() :void
    {
        $sessions = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' ])->getMock() ;
        $sessions->expects( $this->never() )->method( 'list' ) ;

        $alerter = $this->getMockBuilder( OwnedServicesAlerter::class )->disableOriginalConstructor()->onlyMethods([ 'onAccountDisabled' ])->getMock() ;
        $alerter->expects( $this->never() )->method( 'onAccountDisabled' ) ;

        foreach( [ UserStatus::ACTIVE , UserStatus::DISABLED ] as $asked )
        {
            $model  = $this->usersModel( $this->bob() , served: $asked , written: $asked , removed: true ) ;
            $result = $this->controller( $model , sessionsModel: $sessions , servicesAlerter: $alerter )
                           ->patch( $this->request( $asked ) , new Response() , [ Arango::ID => 'bob-key' ] ) ;

            $this->assertDetails( $result , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
        }
    }

    /**
     * An unexpected failure is answered, never thrown out of the controller.
     */
    public function testAFailingWriteAnswers500() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'update' ])->getMock() ;

        $model->method( 'get' )->willReturnCallback( $this->served( $this->bob() , 100 , UserStatus::DISABLED ) ) ;
        $model->expects( $this->once() )->method( 'update' )->willThrowException( new RuntimeException( 'the base is down' ) ) ;

        $result = $this->controller( $model )->patch( $this->request( UserStatus::DISABLED ) , new Response() , [ Arango::ID => 'bob-key' ] ) ;

        $this->assertDetails( $result , HttpStatusCode::INTERNAL_SERVER_ERROR , 'the base is down' ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * A failure : its status and its `details`. Returns the decoded body.
     *
     * @return array<string, mixed>
     */
    private function assertDetails( mixed $result , int $status , string $details ) :array
    {
        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( $status , $result->getStatusCode() ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertSame( $details , $body[ 'details' ] ?? null ) ;

        return $body ;
    }

    /**
     * A refusal : its status and its `reason`.
     */
    private function assertReason( mixed $result , int $status , string $reason ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( $status , $result->getStatusCode() ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertSame( $reason , $body[ Output::REASON ] ?? null ) ;
    }

    /**
     * A success carrying the given status as its result.
     */
    private function assertResult( mixed $result , string $status ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( HttpStatusCode::OK , $result->getStatusCode() ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertSame( $status , $body[ 'result' ] ?? null ) ;
    }

    /**
     * The user Bob, active, with a single role of level 50.
     */
    private function bob() :object
    {
        return (object)
        [
            Schema::_KEY       => 'bob-key' ,
            Schema::IDENTIFIER => 'zid-bob' ,
            User::STATUS       => UserStatus::ACTIVE ,
            User::MAX_LEVEL    => 50 ,
        ] ;
    }

    /**
     * A controller built through its constructor on the given doubles.
     */
    private function controller
    (
        Documents             $model ,
        ?Documents            $rolesModel      = null ,
        ?Edges                $userHasRoles    = null ,
        ?Documents            $sessionsModel   = null ,
        ?OwnedServicesAlerter $servicesAlerter = null ,
    )
    :UserStatusController
    {
        $entries = [ 'users' => $model ] ;
        $init    = [ ModelParam::MODEL => 'users' , UserStatusController::PROPERTY => User::STATUS ] ;

        foreach
        (
            [
                UserStatusController::ROLES_MODEL      => $rolesModel ,
                UserStatusController::SERVICES_ALERTER => $servicesAlerter ,
                UserStatusController::SESSIONS_MODEL   => $sessionsModel ,
                UserStatusController::USER_HAS_ROLES   => $userHasRoles ,
            ]
            as $key => $dependency
        )
        {
            if( $dependency !== null )
            {
                $entries[ $key ] = $dependency ;
                $init   [ $key ] = $key ;
            }
        }

        return new UserStatusController( ControllerContainer::create( $entries ) , $init ) ;
    }

    /**
     * A documents model nothing is asked of.
     */
    private function documents() :Documents
    {
        return static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;
    }

    /**
     * A users model on which no write may run.
     */
    private function modelThatNeverWrites() :Documents
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'update' ])->getMock() ;

        $model->expects( $this->never() )->method( 'get' ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        return $model ;
    }

    /**
     * A request of the caller Alice (`zid-alice`) asking for the given status.
     */
    private function request( string $status ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'PATCH' , '/users/bob-key/status' )
                                         ->withAttribute( RequestAttribute::USER_ID , 'zid-alice' )
                                         ->withParsedBody( [ UserStatusController::STATUS_KEY => $status ] ) ;
    }

    /**
     * What the users model serves : the caller with a role of the given level
     * when read by identifier, the given status when the property is read, and
     * the target in full skin otherwise.
     */
    private function served( ?object $target , int $callerLevel , string $status ) :callable
    {
        return function( array $init ) use ( $target , $callerLevel , $status ) :?object
        {
            if( array_key_exists( Arango::IN , $init ) )
            {
                return (object) [ User::STATUS => $status ] ;
            }

            if( ( $init[ Arango::KEY ] ?? null ) === Schema::IDENTIFIER )
            {
                return (object) [ User::ROLES => [ (object) [ Role::LEVEL => $callerLevel ] ] ] ;
            }

            $this->assertSame( Skin::FULL , $init[ Arango::SKIN ] ?? null ) ;

            return $target ;
        } ;
    }

    /**
     * A roles model serving the `superadmin` role.
     */
    private function superadminRolesModel() :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturn( (object) [ Schema::_KEY => 'sa' , Schema::NAME => 'superadmin' ] ) ;

        return $model ;
    }

    /**
     * A users model serving the given target, the caller and the property read,
     * which writes the given status once — or never. `$removed` : the target is
     * gone when it is written.
     */
    private function usersModel
    (
        ?object $target ,
        int     $callerLevel = 100 ,
        string  $served      = UserStatus::DISABLED ,
        ?string $written     = UserStatus::DISABLED ,
        bool    $writes      = true ,
        bool    $removed     = false ,
    )
    :Documents
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'update' ])->getMock() ;

        $model->method( 'get' )->willReturnCallback( $this->served( $target , $callerLevel , $served ) ) ;

        if( $writes && $target !== null )
        {
            $model->expects( $this->once() )
                  ->method( 'update' )
                  ->willReturnCallback( function( array $init ) use ( $target , $written , $removed ) :?object
                  {
                      $this->written = $init[ Arango::DOC ] ;

                      $this->assertSame( Schema::_KEY              , $init[ Arango::KEY   ]        ) ;
                      $this->assertSame( $target->{ Schema::_KEY } , $init[ Arango::VALUE ]        ) ;
                      $this->assertSame( $written                  , $this->written[ User::STATUS ] ) ;

                      return $removed ? null : $target ;
                  }) ;
        }
        else
        {
            $model->expects( $this->never() )->method( 'update' ) ;
        }

        return $model ;
    }
}
