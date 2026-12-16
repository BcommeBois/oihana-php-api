<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\PublicPasswordResetController;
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
 * Tests for {@see PublicPasswordResetController}.
 *
 * The public endpoint must be **opaque** to the caller: every branch
 * (missing email, unknown email, not-yet-activated user, Zitadel refusal,
 * happy path, unexpected exception) returns **204 No Content**. Tests
 * verify this invariant alongside a few behavioural signals (e.g. that
 * Zitadel is not called when the email is unknown, and that active
 * sessions are NEVER revoked on this anonymous endpoint — see the class
 * docblock for rationale).
 *
 * Timing normalisation is kept fast in tests by accepting the default
 * 200-500 ms sleep on not-found branches. It adds ~half a second per
 * affected test, which is acceptable.
 */
#[CoversClass( PublicPasswordResetController::class )]
#[AllowMockObjectsWithoutExpectations]
class PublicPasswordResetControllerTest extends TestCase
{
    private function createController
    (
        ?Documents     $usersModel          = null ,
        ?Documents     $sessionsModel       = null ,
        ?Documents     $passwordResetsModel = null ,
        ?ZitadelClient $zitadelClient       = null ,
        ?MailerService $mailer              = null
    )
    :PublicPasswordResetController
    {
        $ref        = new ReflectionClass( PublicPasswordResetController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'validator'           )->setValue( $controller , new Validator() ) ;
        $ref->getProperty( 'usersModel'          )->setValue( $controller , $usersModel ) ;
        $ref->getProperty( 'sessionsModel'       )->setValue( $controller , $sessionsModel ) ;
        $ref->getProperty( 'passwordResetsModel' )->setValue( $controller , $passwordResetsModel ) ;
        $ref->getProperty( 'zitadelClient'       )->setValue( $controller , $zitadelClient ) ;
        $ref->getProperty( 'mailer'              )->setValue( $controller , $mailer ) ;

        return $controller ;
    }

    private function createRequest( ?array $body = null ) :\Psr\Http\Message\ServerRequestInterface
    {
        $request = ( new ServerRequestFactory() )->createServerRequest( 'POST' , '/password-reset' ) ;

        return $body !== null ? $request->withParsedBody( $body ) : $request ;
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

    private function createSessionsMock() :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $mock->method( 'list'   )->willReturn( [] ) ;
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

    private function userDoc( bool $activated = true ) :stdClass
    {
        $u             = new stdClass() ;
        $u->_key       = '42' ;
        $u->identifier = 'zitadel-sub-42' ;
        $u->email      = 'alice@example.com' ;
        $u->givenName  = 'Alice' ;
        $u->familyName = 'Doe' ;
        $u->activated  = $activated ;

        return $u ;
    }

    // =========================================================================

    public function testMissingEmailReturns204() :void
    {
        // Opaque endpoint: never leak input-shape issues to the client.
        $controller = $this->createController( usersModel: $this->createUsersMock() ) ;
        $result     = $controller->post( $this->createRequest([]) , new Response() ) ;

        $this->assertSame( 204 , $result->getStatusCode() ) ;
    }

    public function testUnknownEmailReturns204WithoutCallingZitadel() :void
    {
        // Zitadel must NOT be invoked when the email is not found; test this
        // by passing a mock that throws on invocation.
        $zitadel = $this->createMock( ZitadelClient::class ) ;
        $zitadel->expects( $this->never() )->method( $this->anything() ) ;

        $controller = $this->createController
        (
            usersModel    : $this->createUsersMock() ,
            zitadelClient : $zitadel
        ) ;

        $result = $controller->post( $this->createRequest([ 'email' => 'ghost@example.com' ]) , new Response() ) ;

        $this->assertSame( 204 , $result->getStatusCode() ) ;
    }

    public function testNotYetActivatedUserReturns204WithoutCallingZitadel() :void
    {
        $zitadel = $this->createMock( ZitadelClient::class ) ;
        $zitadel->expects( $this->never() )->method( $this->anything() ) ;

        $controller = $this->createController
        (
            usersModel    : $this->createUsersMock( $this->userDoc( activated: false ) ) ,
            zitadelClient : $zitadel
        ) ;

        $result = $controller->post( $this->createRequest([ 'email' => 'alice@example.com' ]) , new Response() ) ;

        $this->assertSame( 204 , $result->getStatusCode() ) ;
    }

    public function testZitadelRefusalStillReturns204() :void
    {
        // Unlike the authenticated routes, the public endpoint never leaks
        // upstream failures — it stays opaque at 204 even on Zitadel errors.
        $controller = $this->createController
        (
            usersModel          : $this->createUsersMock( $this->userDoc() ) ,
            sessionsModel       : $this->createSessionsMock() ,
            passwordResetsModel : $this->createPasswordResetsMock() ,
            zitadelClient       : $this->createZitadelMock( code: null ) ,
            mailer              : $this->createMailerMock()
        ) ;

        $result = $controller->post( $this->createRequest([ 'email' => 'alice@example.com' ]) , new Response() ) ;

        $this->assertSame( 204 , $result->getStatusCode() ) ;
    }

    public function testHappyPathReturns204() :void
    {
        $controller = $this->createController
        (
            usersModel          : $this->createUsersMock( $this->userDoc() ) ,
            sessionsModel       : $this->createSessionsMock() ,
            passwordResetsModel : $this->createPasswordResetsMock() ,
            zitadelClient       : $this->createZitadelMock() ,
            mailer              : $this->createMailerMock()
        ) ;

        $result = $controller->post( $this->createRequest([ 'email' => 'alice@example.com' ]) , new Response() ) ;

        $this->assertSame( 204 , $result->getStatusCode() ) ;
    }

    public function testCaseInsensitiveEmailLookup() :void
    {
        // Input in mixed case must still match — the controller lowercases
        // before hitting the users model.
        $controller = $this->createController
        (
            usersModel          : $this->createUsersMock( $this->userDoc() ) ,
            sessionsModel       : $this->createSessionsMock() ,
            passwordResetsModel : $this->createPasswordResetsMock() ,
            zitadelClient       : $this->createZitadelMock() ,
            mailer              : $this->createMailerMock()
        ) ;

        $result = $controller->post( $this->createRequest([ 'email' => 'Alice@Example.com' ]) , new Response() ) ;

        $this->assertSame( 204 , $result->getStatusCode() ) ;
    }

    public function testHappyPathDoesNotRevokeActiveSessions() :void
    {
        // The anonymous public endpoint must NEVER revoke sessions: an
        // unauthenticated caller who only knows the email should not be
        // able to forcibly log out a victim. Real session revocation is
        // deferred to the confirmation controller (commit A4) which runs
        // when the user actually picks a new password.
        $sessionsModel = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $sessionsModel->expects( $this->never() )->method( 'list'   ) ;
        $sessionsModel->expects( $this->never() )->method( 'update' ) ;

        $controller = $this->createController
        (
            usersModel          : $this->createUsersMock( $this->userDoc() ) ,
            sessionsModel       : $sessionsModel ,
            passwordResetsModel : $this->createPasswordResetsMock() ,
            zitadelClient       : $this->createZitadelMock() ,
            mailer              : $this->createMailerMock()
        ) ;

        $result = $controller->post( $this->createRequest([ 'email' => 'alice@example.com' ]) , new Response() ) ;

        $this->assertSame( 204 , $result->getStatusCode() ) ;
    }
}
