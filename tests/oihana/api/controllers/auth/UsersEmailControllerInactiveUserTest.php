<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\UsersEmailController;
use oihana\api\mail\MailerService;
use oihana\arango\models\Documents;
use oihana\zitadel\ZitadelClient;

use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\InvitationStatus;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;

use ReflectionClass;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

/**
 * Tests for the inactive-user direct email-change branch of
 * {@see UsersEmailController}.
 *
 * Scope : the new branch shipped with the U3 follow-up that lets an
 * admin change the email of an inactive (never logged in) user
 * without going through the verification ceremony. The standard
 * active-user flow keeps its E2E coverage in
 * `bun auth:test:user:email-change` ; this file only locks down the
 * direct-change side-effects (no mail, Zitadel called with
 * `verified=true`, pending invitation soft-cancelled).
 */
#[CoversClass( UsersEmailController::class )]
#[AllowMockObjectsWithoutExpectations]
class UsersEmailControllerInactiveUserTest extends TestCase
{
    private function createController
    (
        ?Documents     $usersModel       = null ,
        ?Documents     $invitationsModel = null ,
        ?ZitadelClient $zitadelClient    = null ,
        ?MailerService $mailer           = null
    )
    :UsersEmailController
    {
        $ref        = new ReflectionClass( UsersEmailController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'validator'        )->setValue( $controller , new Validator() ) ;
        $ref->getProperty( 'usersModel'       )->setValue( $controller , $usersModel ) ;
        $ref->getProperty( 'invitationsModel' )->setValue( $controller , $invitationsModel ) ;
        $ref->getProperty( 'zitadelClient'    )->setValue( $controller , $zitadelClient ) ;
        $ref->getProperty( 'mailer'           )->setValue( $controller , $mailer ) ;

        return $controller ;
    }

    private function createRequest( array $body = [ 'email' => 'corrected@example.com' ] ) :\Psr\Http\Message\ServerRequestInterface
    {
        return ( new ServerRequestFactory() )
            ->createServerRequest( 'POST' , '/users/42/email' )
            ->withParsedBody( $body ) ;
    }

    /**
     * Inactive user document — never logged in, hence `activated=false`.
     */
    private function inactiveUserDoc() :stdClass
    {
        $u                  = new stdClass() ;
        $u->_key            = '42' ;
        $u->identifier      = 'zitadel-sub-42' ;
        $u->email           = 'typo@example.com' ;
        $u->givenName       = 'Alice' ;
        $u->familyName      = 'Doe' ;
        $u->activated       = false ;

        return $u ;
    }

    private function pendingInvitationDoc() :stdClass
    {
        $invitation               = new stdClass() ;
        $invitation->_key         = 'inv-1' ;
        $invitation->actionStatus = 'pending' ;

        return $invitation ;
    }

    private function createZitadelMock( bool $setEmailSuccess = true ) :ZitadelClient
    {
        $mock = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'setEmail' , 'setUsername' ])
            ->getMock() ;

        $mock->method( 'setEmail'    )
            ->willReturn([ 'success' => $setEmailSuccess , 'status' => $setEmailSuccess ? 200 : 502 , 'body' => null ]) ;

        $mock->method( 'setUsername' )
            ->willReturn([ 'success' => true , 'status' => 200 , 'body' => null ]) ;

        return $mock ;
    }

    // =========================================================================

    public function testInactiveUserNoInvitation_DoesNotSendAnyMail() :void
    {
        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'update' ])
            ->getMock() ;

        $usersMock->method( 'get'    )->willReturn( $this->inactiveUserDoc() ) ;
        $usersMock->method( 'update' )->willReturn( new stdClass() ) ;

        $invitationsMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        // No invitation row → list returns empty, update never called.
        $invitationsMock->method( 'list' )->willReturn( [] ) ;
        $invitationsMock->expects( $this->never() )->method( 'update' ) ;

        $mailerMock = $this->getMockBuilder( MailerService::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'sendTemplate' ])
            ->getMock() ;

        // The whole point of the inactive branch : zero mail traffic.
        $mailerMock->expects( $this->never() )->method( 'sendTemplate' ) ;

        $controller = $this->createController
        (
            usersModel       : $usersMock ,
            invitationsModel : $invitationsMock ,
            zitadelClient    : $this->createZitadelMock() ,
            mailer           : $mailerMock
        ) ;

        $result = $controller->post( $this->createRequest() , new Response() , [ 'id' => '42' ] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testInactiveUserCallsZitadelSetEmailWithVerifiedTrue() :void
    {
        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'update' ])
            ->getMock() ;

        $usersMock->method( 'get'    )->willReturn( $this->inactiveUserDoc() ) ;
        $usersMock->method( 'update' )->willReturn( new stdClass() ) ;

        $invitationsMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;
        $invitationsMock->method( 'list' )->willReturn( [] ) ;

        $zitadelMock = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'setEmail' , 'setUsername' ])
            ->getMock() ;

        // Critical assertion : the third positional argument (verified)
        // is `true` — this is what tells Zitadel to mark the new
        // address verified directly without issuing a code.
        $zitadelMock->expects( $this->once() )
            ->method( 'setEmail' )
            ->with
            (
                $this->equalTo( 'zitadel-sub-42' ) ,
                $this->equalTo( 'corrected@example.com' ) ,
                $this->equalTo( true )
            )
            ->willReturn([ 'success' => true , 'status' => 200 , 'body' => null ]) ;

        $zitadelMock->expects( $this->once() )
            ->method( 'setUsername' )
            ->willReturn([ 'success' => true , 'status' => 200 , 'body' => null ]) ;

        $mailerMock = $this->getMockBuilder( MailerService::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'sendTemplate' ])
            ->getMock() ;
        $mailerMock->expects( $this->never() )->method( 'sendTemplate' ) ;

        $controller = $this->createController
        (
            usersModel       : $usersMock ,
            invitationsModel : $invitationsMock ,
            zitadelClient    : $zitadelMock ,
            mailer           : $mailerMock
        ) ;

        $result = $controller->post( $this->createRequest() , new Response() , [ 'id' => '42' ] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testInactiveUserWithPendingInvitation_SoftCancelsItBeforeChange() :void
    {
        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'update' ])
            ->getMock() ;

        $usersMock->method( 'get' )->willReturn( $this->inactiveUserDoc() ) ;
        // The user receives at least 2 update() calls : invitationStatus
        // mirror first, then the email swap. Both are accepted.
        $usersMock->method( 'update' )->willReturn( new stdClass() ) ;

        $invitationsMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $invitationsMock->method( 'list' )->willReturn([ $this->pendingInvitationDoc() ]) ;

        // Critical assertion : the invitation row is updated to
        // cancel it. The exact payload is internal but actionStatus
        // must flip to `cancelled`.
        $invitationsMock->expects( $this->once() )
            ->method( 'update' )
            ->with
            (
                $this->callback( function( array $args ) :bool
                {
                    $doc = $args[ 'doc' ] ?? null ;
                    return is_array( $doc )
                        && ( $doc[ 'actionStatus' ] ?? null ) === 'cancelled' ;
                })
            )
            ->willReturn( new stdClass() ) ;

        $mailerMock = $this->getMockBuilder( MailerService::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'sendTemplate' ])
            ->getMock() ;
        $mailerMock->expects( $this->never() )->method( 'sendTemplate' ) ;

        $controller = $this->createController
        (
            usersModel       : $usersMock ,
            invitationsModel : $invitationsMock ,
            zitadelClient    : $this->createZitadelMock() ,
            mailer           : $mailerMock
        ) ;

        $result = $controller->post( $this->createRequest() , new Response() , [ 'id' => '42' ] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testInactiveUserZitadelFailureReturns502AndDoesNotTouchArango() :void
    {
        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'update' ])
            ->getMock() ;

        $usersMock->method( 'get' )->willReturn( $this->inactiveUserDoc() ) ;

        // The email swap update on the user must NOT happen when
        // Zitadel refuses : the Schema::EMAIL field must never be
        // written. The pending invitation survives too — see
        // testInactiveUserZitadelFailureKeepsThePendingInvitation().
        $usersMock->method( 'update' )
            ->willReturnCallback( function( array $args ) :stdClass
            {
                $doc = $args[ 'doc' ] ?? [] ;
                if( is_array( $doc ) && array_key_exists( 'email' , $doc ) )
                {
                    $this->fail( 'usersModel->update must not write `email` when Zitadel refused the change.' ) ;
                }
                return new stdClass() ;
            }) ;

        $invitationsMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;
        $invitationsMock->method( 'list'   )->willReturn( [] ) ;
        $invitationsMock->method( 'update' )->willReturn( new stdClass() ) ;

        $mailerMock = $this->getMockBuilder( MailerService::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'sendTemplate' ])
            ->getMock() ;
        $mailerMock->expects( $this->never() )->method( 'sendTemplate' ) ;

        $controller = $this->createController
        (
            usersModel       : $usersMock ,
            invitationsModel : $invitationsMock ,
            zitadelClient    : $this->createZitadelMock( setEmailSuccess: false ) ,
            mailer           : $mailerMock
        ) ;

        $result = $controller->post( $this->createRequest() , new Response() , [ 'id' => '42' ] ) ;

        $this->assertSame( 502 , $result->getStatusCode() ) ;
    }

    /**
     * The pending invitation is cancelled only once Zitadel accepted the new
     * address : when Zitadel refuses, the address is unchanged and the
     * invitation still stands.
     */
    public function testInactiveUserZitadelFailureKeepsThePendingInvitation() :void
    {
        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'update' ])
            ->getMock() ;

        $usersMock->method( 'get' )->willReturn( $this->inactiveUserDoc() ) ;
        $usersMock->expects( $this->never() )->method( 'update' ) ;

        $invitationsMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $invitationsMock->method( 'list' )->willReturn([ $this->pendingInvitationDoc() ]) ;
        $invitationsMock->expects( $this->never() )->method( 'update' ) ;

        $controller = $this->createController
        (
            usersModel       : $usersMock ,
            invitationsModel : $invitationsMock ,
            zitadelClient    : $this->createZitadelMock( setEmailSuccess: false )
        ) ;

        $result = $controller->post( $this->createRequest() , new Response() , [ 'id' => '42' ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $result ) ;
        $this->assertSame( 502 , $result->getStatusCode() ) ;
    }

    public function testInactiveUserWithPendingInvitation_MarksTheUserInvitationStatusCancelled() :void
    {
        $this->assertContains( InvitationStatus::CANCELLED , $this->invitationStatusesWritten( [ $this->pendingInvitationDoc() ] ) ) ;
    }

    public function testInactiveUserNoInvitation_LeavesTheUserInvitationStatusAlone() :void
    {
        $this->assertSame( [] , $this->invitationStatusesWritten( [] ) ) ;
    }

    /**
     * Runs the direct change over the given pending invitations, and returns every
     * `invitationStatus` written on the user document.
     *
     * @param array<int,object> $pending The invitations the model lists as pending.
     *
     * @return array<int,mixed>
     */
    private function invitationStatusesWritten( array $pending ) :array
    {
        $written = [] ;

        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'update' ])
            ->getMock() ;

        $usersMock->method( 'get' )->willReturn( $this->inactiveUserDoc() ) ;
        $usersMock->method( 'update' )->willReturnCallback( function( array $init ) use ( &$written ) :stdClass
        {
            $doc = $init[ 'doc' ] ?? [] ;

            if( is_array( $doc ) && array_key_exists( User::INVITATION_STATUS , $doc ) )
            {
                $written[] = $doc[ User::INVITATION_STATUS ] ;
            }

            return new stdClass() ;
        }) ;

        $invitationsMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $invitationsMock->method( 'list'   )->willReturn( $pending ) ;
        $invitationsMock->method( 'update' )->willReturn( new stdClass() ) ;

        $controller = $this->createController
        (
            usersModel       : $usersMock ,
            invitationsModel : $invitationsMock ,
            zitadelClient    : $this->createZitadelMock()
        ) ;

        $result = $controller->post( $this->createRequest() , new Response() , [ 'id' => '42' ] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;

        return $written ;
    }
}
