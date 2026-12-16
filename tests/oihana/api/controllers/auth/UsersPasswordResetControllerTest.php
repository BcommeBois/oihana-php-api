<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\UsersPasswordResetController;
use oihana\api\mail\MailerService;
use oihana\arango\models\Documents;
use oihana\zitadel\ZitadelClient;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use ReflectionClass;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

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
}
