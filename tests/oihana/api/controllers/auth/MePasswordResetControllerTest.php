<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\MePasswordResetController;
use oihana\api\enums\ApiReason;
use oihana\api\mail\MailerService;
use oihana\enums\http\RequestAttribute;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpStatusCode;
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
use tests\oihana\api\http\RefusalAssertionTrait;
use tests\oihana\api\middlewares\RecordingLogger;

/**
 * Tests for {@see MePasswordResetController}.
 *
 * Mocks the users / sessions / password_resets models, the Zitadel client
 * and the mailer so the test exercises the orchestration logic inside the
 * controller and its shared {@see \oihana\api\controllers\auth\traits\PasswordResetTrait}
 * without touching the network. The trait now uses the custom flow:
 * `requestPasswordResetCode` (no Zitadel email) + persistence into
 * `password_resets` + MJML email with the reset link.
 */
#[CoversClass( MePasswordResetController::class )]
#[AllowMockObjectsWithoutExpectations]
class MePasswordResetControllerTest extends TestCase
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
    :MePasswordResetController
    {
        $ref        = new ReflectionClass( MePasswordResetController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'validator'           )->setValue( $controller , new Validator() ) ;
        $ref->getProperty( 'usersModel'          )->setValue( $controller , $usersModel ) ;
        $ref->getProperty( 'sessionsModel'       )->setValue( $controller , $sessionsModel ) ;
        $ref->getProperty( 'passwordResetsModel' )->setValue( $controller , $passwordResetsModel ) ;
        $ref->getProperty( 'zitadelClient'       )->setValue( $controller , $zitadelClient ) ;
        $ref->getProperty( 'mailer'              )->setValue( $controller , $mailer ) ;

        return $controller ;
    }

    private function createRequest( ?string $identifier = null ) :\Psr\Http\Message\ServerRequestInterface
    {
        $request = ( new ServerRequestFactory() )->createServerRequest( 'POST' , '/me/password-reset' ) ;

        if( $identifier !== null )
        {
            $request = $request->withAttribute( RequestAttribute::USER_ID , $identifier ) ;
        }

        return $request ;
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
        $mock = $this->getMockBuilder( MailerService::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'sendTemplate' ])
            ->getMock() ;

        return $mock ;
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

    public function testReturns401WhenUnauthenticated() :void
    {
        $controller = $this->createController() ;
        $result     = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 401 , $result->getStatusCode() ) ;
    }

    public function testReturns404WhenUserNotFound() :void
    {
        $controller = $this->createController( usersModel: $this->createUsersMock() ) ;
        $result     = $controller->post( $this->createRequest( 'zitadel-sub-42' ) , new Response() ) ;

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

        $result = $controller->post( $this->createRequest( 'zitadel-sub-42' ) , new Response() ) ;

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

        $result = $controller->post( $this->createRequest( 'zitadel-sub-42' ) , new Response() ) ;

        $this->assertSame( 204 , $result->getStatusCode() ) ;
    }

    /**
     * Pins the deferred-revocation contract: a successful reset request
     * must NOT revoke any session inline. Revocation is delegated to the
     * confirmation controller (commit A4), which revokes sessions at the
     * moment of the actual password change.
     */
    public function testDoesNotRevokeSessionsOnSuccess() :void
    {
        $session           = new stdClass() ;
        $session->_key     = 's1' ;
        $session->userId   = '42' ;
        $session->active   = true ;

        $sessionsModel = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $sessionsModel->method( 'list' )->willReturn([ $session ]) ;

        $sessionsModel->expects( $this->never() )
            ->method( 'update' ) ;

        $controller = $this->createController
        (
            usersModel          : $this->createUsersMock( $this->userDoc() ) ,
            sessionsModel       : $sessionsModel ,
            passwordResetsModel : $this->createPasswordResetsMock() ,
            zitadelClient       : $this->createZitadelMock() ,
            mailer              : $this->createMailerMock()
        ) ;

        $result = $controller->post( $this->createRequest( 'zitadel-sub-42' ) , new Response() ) ;

        $this->assertSame( 204 , $result->getStatusCode() ) ;
    }

    /**
     * Pins the persistence contract: a successful reset request MUST insert
     * exactly one row into the `password_resets` collection so the matching
     * `GET /password-reset/accept` route can later resolve the token.
     */
    public function testPersistsPasswordResetOnSuccess() :void
    {
        $passwordResetsModel = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'insert' , 'update' , 'list' ])
            ->getMock() ;

        $passwordResetsModel->expects( $this->once() )
            ->method( 'insert' )
            ->willReturn( new stdClass() ) ;

        $controller = $this->createController
        (
            usersModel          : $this->createUsersMock( $this->userDoc() ) ,
            sessionsModel       : $this->createSessionsMock() ,
            passwordResetsModel : $passwordResetsModel ,
            zitadelClient       : $this->createZitadelMock() ,
            mailer              : $this->createMailerMock()
        ) ;

        $result = $controller->post( $this->createRequest( 'zitadel-sub-42' ) , new Response() ) ;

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
                MePasswordResetController::USERS_MODEL           => $users ,
                MePasswordResetController::PASSWORD_RESETS_MODEL => $resets ,
                MePasswordResetController::ZITADEL_CLIENT        => $zitadel ,
                MePasswordResetController::MAILER                => $mailer ,
            ] ,
            new RecordingLogger()
        ) ;

        $this->assertSame( $users   , new ReflectionProperty( $controller , 'usersModel'          )->getValue( $controller ) ) ;
        $this->assertSame( $resets  , new ReflectionProperty( $controller , 'passwordResetsModel' )->getValue( $controller ) ) ;
        $this->assertSame( $zitadel , new ReflectionProperty( $controller , 'zitadelClient'       )->getValue( $controller ) ) ;
        $this->assertSame( $mailer  , new ReflectionProperty( $controller , 'mailer'              )->getValue( $controller ) ) ;
    }

    /**
     * A user that cannot be read answers 500 and is logged.
     */
    public function testAnUnexpectedFailureAnswers500() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController( [ MePasswordResetController::USERS_MODEL => $this->failingUsersModel() ] , $logger ) ;

        $result = $controller->post( $this->createRequest( 'zitadel-sub-42' ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $result->getStatusCode() ) ;
        $this->assertSame( 'Me password-reset failed: read refused' , $logger->lines[ 0 ][ 'message' ] ) ;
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
    private function wiredController( array $init , RecordingLogger $logger ) :MePasswordResetController
    {
        return new MePasswordResetController( ControllerContainer::create([ LoggerInterface::class => $logger ]) , $init ) ;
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
