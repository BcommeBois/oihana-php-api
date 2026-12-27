<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\UsersPasswordResetController;
use oihana\api\enums\ApiReason;
use oihana\api\mail\MailerService;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\controllers\enums\Skin;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;
use oihana\enums\Param;
use oihana\zitadel\ZitadelClient;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\http\RefusalAssertionTrait;
use tests\oihana\api\middlewares\RecordingLogger;

/**
 * Tests for {@see UsersPasswordResetController}.
 *
 * Admin-side counterpart of {@see MePasswordResetControllerTest}: the
 * target user is resolved via the route placeholder `id` rather than
 * from the JWT. Custom flow (P1) — `requestPasswordResetCode` +
 * persistence + MJML email.
 */
#[CoversClass( UsersPasswordResetController::class )]
#[AllowMockObjectsWithoutExpectations]
class UsersPasswordResetControllerTest extends TestCase
{
    use RefusalAssertionTrait ;

    private function createController
    (
        ?Documents     $usersModel          = null ,
        ?Documents     $sessionsModel       = null ,
        ?Documents     $passwordResetsModel = null ,
        ?ZitadelClient $zitadelClient       = null ,
        ?MailerService $mailer              = null
    )
    :UsersPasswordResetController
    {
        $ref        = new ReflectionClass( UsersPasswordResetController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'validator'           )->setValue( $controller , new Validator() ) ;
        $ref->getProperty( 'usersModel'          )->setValue( $controller , $usersModel ) ;
        $ref->getProperty( 'sessionsModel'       )->setValue( $controller , $sessionsModel ) ;
        $ref->getProperty( 'passwordResetsModel' )->setValue( $controller , $passwordResetsModel ) ;
        $ref->getProperty( 'zitadelClient'       )->setValue( $controller , $zitadelClient ) ;
        $ref->getProperty( 'mailer'              )->setValue( $controller , $mailer ) ;

        return $controller ;
    }

    private function createRequest() :\Psr\Http\Message\ServerRequestInterface
    {
        return ( new ServerRequestFactory() )->createServerRequest( 'POST' , '/users/42/password-reset' ) ;
    }

    private function createUsersMock( ?object $getResult = null ) :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'update' ])
            ->getMock() ;

        $mock->method( 'get'    )->willReturn( $getResult ) ;
        $mock->method( 'update' )->willReturn( new stdClass() ) ;

        return $mock ;
    }

    private function createSessionsMock( array $listResult = [] ) :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $mock->method( 'list'   )->willReturn( $listResult ) ;
        $mock->method( 'update' )->willReturn( new stdClass() ) ;

        return $mock ;
    }

    private function createPasswordResetsMock() :Documents&MockObject
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'insert' , 'update' , 'list' ])
            ->getMock() ;

        $mock->method( 'insert' )->willReturn( new stdClass() ) ;
        $mock->method( 'update' )->willReturn( new stdClass() ) ;
        $mock->method( 'list'   )->willReturn( [] ) ;

        return $mock ;
    }

    private function createZitadelMock( ?string $code = 'verif-code-xyz' ) :ZitadelClient&MockObject
    {
        $mock = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'requestPasswordResetCode' ])
            ->getMock() ;

        $mock->method( 'requestPasswordResetCode' )->willReturn( $code ) ;

        return $mock ;
    }

    private function createMailerMock() :MailerService&MockObject
    {
        return $this->getMockBuilder( MailerService::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'sendTemplate' ])
            ->getMock() ;
    }

    private function userDoc() :stdClass
    {
        $u             = new stdClass() ;
        $u->_key       = '42' ;
        $u->identifier = 'zitadel-sub-42' ;
        $u->email      = 'alice@example.com' ;
        $u->givenName  = 'Alice' ;
        $u->familyName = 'Doe' ;

        return $u ;
    }

    // =========================================================================

    public function testReturns400WhenMissingUserId() :void
    {
        $controller = $this->createController() ;
        $result     = $controller->post( $this->createRequest() , new Response() , [] ) ;

        $this->assertSame( 400 , $result->getStatusCode() ) ;
    }

    public function testReturns404WhenUserNotFound() :void
    {
        $controller = $this->createController( usersModel: $this->createUsersMock() ) ;
        $result     = $controller->post( $this->createRequest() , new Response() , [ 'id' => '99' ] ) ;

        $this->assertSame( 404 , $result->getStatusCode() ) ;
    }

    public function testReturns502WhenZitadelRefusesReset() :void
    {
        $controller = $this->createController
        (
            usersModel          : $this->createUsersMock( $this->userDoc() ) ,
            sessionsModel       : $this->createSessionsMock() ,
            passwordResetsModel : $this->createPasswordResetsMock() ,
            zitadelClient       : $this->createZitadelMock( code: null ) ,
            mailer              : $this->createMailerMock()
        ) ;

        $result = $controller->post( $this->createRequest() , new Response() , [ 'id' => '42' ] ) ;

        $this->assertRefusal( $result , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
    }

    public function testReturns204OnSuccessfulReset() :void
    {
        $controller = $this->createController
        (
            usersModel          : $this->createUsersMock( $this->userDoc() ) ,
            sessionsModel       : $this->createSessionsMock() ,
            passwordResetsModel : $this->createPasswordResetsMock() ,
            zitadelClient       : $this->createZitadelMock() ,
            mailer              : $this->createMailerMock()
        ) ;

        $result = $controller->post( $this->createRequest() , new Response() , [ 'id' => '42' ] ) ;

        $this->assertSame( 204 , $result->getStatusCode() ) ;
    }

    /**
     * The levels of a caller and of another user, and whether the reset is refused.
     *
     * @return array<string, array{ int , int , bool }>
     */
    public static function levels() :array
    {
        return
        [
            'a lower level'                => [ 100  , 60   , false ] ,
            'a user without role'          => [ 100  , 0    , false ] ,
            'the same level'               => [ 100  , 100  , true  ] ,
            'a higher level'               => [ 100  , 1000 , true  ] ,
            'two superadmins'              => [ 1000 , 1000 , true  ] ,
            'a caller and a user roleless' => [ 0    , 0    , true  ] ,
        ] ;
    }

    /**
     * The reset of another user asks for a strictly higher level. Refused, nothing leaves : no code is asked to the
     * identity provider, none is kept, no mail is sent.
     */
    #[DataProvider( 'levels' )]
    public function testTheResetOfAnotherUserAsksForAHigherLevel( int $actor , int $target , bool $refused ) :void
    {
        $resets  = $this->createPasswordResetsMock() ;
        $zitadel = $this->createZitadelMock() ;
        $mailer  = $this->createMailerMock() ;

        $zitadel->expects( $refused ? $this->never() : $this->once() )->method( 'requestPasswordResetCode' ) ;
        $resets->expects( $refused ? $this->never() : $this->once() )->method( 'insert' ) ;
        $mailer->expects( $refused ? $this->never() : $this->once() )->method( 'sendTemplate' ) ;

        $result = $this->createController( $this->usersOfLevels( $actor , $target ) , $this->createSessionsMock() , $resets , $zitadel , $mailer )
            ->post( $this->callerRequest() , new Response() , [ Param::ID => '42' ] ) ;

        $this->assertInstanceOf( Response::class , $result ) ;
        $this->assertSame( $refused ? HttpStatusCode::FORBIDDEN : HttpStatusCode::NO_CONTENT , $result->getStatusCode() ) ;

        if ( $refused )
        {
            $body = json_decode( (string) $result->getBody() , true ) ;

            $this->assertIsArray( $body ) ;
            $this->assertSame( ApiReason::LEVEL_HIERARCHY_VIOLATION , $body[ Output::REASON ] ?? null ) ;
            $this->assertSame( $actor  , $body[ UsersPasswordResetController::ACTOR_LEVEL  ] ?? null ) ;
            $this->assertSame( $target , $body[ UsersPasswordResetController::TARGET_LEVEL ] ?? null ) ;
        }
    }

    /**
     * A caller resets their own password by their own page, whatever their level.
     */
    public function testACallerResetsTheirOwnPassword() :void
    {
        $zitadel = $this->createZitadelMock() ;

        $zitadel->expects( $this->once() )->method( 'requestPasswordResetCode' )->with( 'zitadel-sub-7' ) ;

        $result = $this->createController( $this->usersOfLevels( 1000 , 60 ) , $this->createSessionsMock() , $this->createPasswordResetsMock() , $zitadel , $this->createMailerMock() )
            ->post( $this->callerRequest() , new Response() , [ Param::ID => '7' ] ) ;

        $this->assertInstanceOf( Response::class , $result ) ;
        $this->assertSame( HttpStatusCode::NO_CONTENT , $result->getStatusCode() ) ;
    }

    /**
     * A user nobody knows is not found, for a caller too.
     */
    public function testAnUnknownUserIsNotFoundForACaller() :void
    {
        $result = $this->createController( $this->usersOfLevels( 1000 , 60 ) )->post( $this->callerRequest() , new Response() , [ Param::ID => '99' ] ) ;

        $this->assertInstanceOf( Response::class , $result ) ;
        $this->assertSame( HttpStatusCode::NOT_FOUND , $result->getStatusCode() ) ;
    }

    /**
     * The constructor wires the users model and every dependency of the reset flow.
     */
    public function testTheConstructorWiresTheFlow() :void
    {
        $users   = $this->createUsersMock() ;
        $resets  = $this->createPasswordResetsMock() ;
        $zitadel = $this->createZitadelMock() ;
        $mailer  = $this->createMailerMock() ;

        $controller = $this->wiredController
        (
            [
                UsersPasswordResetController::USERS_MODEL           => $users ,
                UsersPasswordResetController::PASSWORD_RESETS_MODEL => $resets ,
                UsersPasswordResetController::ZITADEL_CLIENT        => $zitadel ,
                UsersPasswordResetController::MAILER                => $mailer ,
            ] ,
            new RecordingLogger()
        ) ;

        $this->assertSame( $users   , new ReflectionProperty( $controller , 'usersModel'          )->getValue( $controller ) ) ;
        $this->assertSame( $resets  , new ReflectionProperty( $controller , 'passwordResetsModel' )->getValue( $controller ) ) ;
        $this->assertSame( $zitadel , new ReflectionProperty( $controller , 'zitadelClient'       )->getValue( $controller ) ) ;
        $this->assertSame( $mailer  , new ReflectionProperty( $controller , 'mailer'              )->getValue( $controller ) ) ;
    }

    /**
     * A user that cannot be read answers 500 and is logged with the key of the target.
     */
    public function testAnUnexpectedFailureAnswers500() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController( [ UsersPasswordResetController::USERS_MODEL => $this->failingUsersModel() ] , $logger ) ;

        $result = $controller->post( $this->createRequest() , new Response() , [ Param::ID => '42' ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $result->getStatusCode() ) ;
        $this->assertSame( 'Admin password-reset failed for user 42: read refused' , $logger->lines[ 0 ][ 'message' ] ) ;
        $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ) ;
    }

    // =========================================================================
    // Helpers of the levels
    // =========================================================================

    /**
     * A request of the user of key 7.
     */
    private function callerRequest() :\Psr\Http\Message\ServerRequestInterface
    {
        return $this->createRequest()->withAttribute( RequestAttribute::USER_ID , 'zitadel-sub-7' ) ;
    }

    /**
     * A users model with the caller, of key 7, and another user, of key 42. The roles of the caller are served in the
     * default skin, the one their level is read with ; those of the other in the full skin, the one the target is read with.
     */
    private function usersOfLevels( int $actor , int $target ) :Documents
    {
        $user = static fn( string $key , int $level , bool $roles ) :object => (object)
        [
            '_key'       => $key ,
            'email'      => 'user' . $key . '@example.com' ,
            'identifier' => 'zitadel-sub-' . $key ,
            ...( $roles && $level > 0 ? [ 'roles' => [ (object) [ 'level' => $level ] ] ] : [] ) ,
        ] ;

        $users = $this->createStub( Documents::class ) ;

        $users->method( 'get' )->willReturnCallback
        (
            static fn( array $init = [] ) :?object => match ( $init[ Arango::VALUE ] ?? null )
            {
                '7' , 'zitadel-sub-7' => $user( '7'  , $actor  , ( $init[ Arango::SKIN ] ?? null ) === Skin::DEFAULT ) ,
                '42'                  => $user( '42' , $target , ( $init[ Arango::SKIN ] ?? null ) === Skin::FULL    ) ,
                default               => null ,
            }
        ) ;

        return $users ;
    }

    // =========================================================================
    // Helpers of the real constructor
    // =========================================================================

    /**
     * A controller built through its real constructor, its logger handed over by the
     * container.
     *
     * @param array<string, mixed> $init   The initialization keys.
     * @param RecordingLogger      $logger The logger.
     */
    private function wiredController( array $init , RecordingLogger $logger ) :UsersPasswordResetController
    {
        return new UsersPasswordResetController( ControllerContainer::create([ LoggerInterface::class => $logger ]) , $init ) ;
    }

    /**
     * A users model whose read fails.
     */
    private function failingUsersModel() :Documents
    {
        $users = $this->createStub( Documents::class ) ;
        $users->method( 'get' )->willThrowException( new RuntimeException( 'read refused' ) ) ;

        return $users ;
    }
}
