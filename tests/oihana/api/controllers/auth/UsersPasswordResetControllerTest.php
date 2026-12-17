<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\UsersPasswordResetController;
use oihana\api\mail\MailerService;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Param;
use oihana\zitadel\ZitadelClient;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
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

    private function createPasswordResetsMock() :Documents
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

    private function createZitadelMock( ?string $code = 'verif-code-xyz' ) :ZitadelClient
    {
        $mock = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'requestPasswordResetCode' ])
            ->getMock() ;

        $mock->method( 'requestPasswordResetCode' )->willReturn( $code ) ;

        return $mock ;
    }

    private function createMailerMock() :MailerService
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

        $this->assertSame( 502 , $result->getStatusCode() ) ;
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
