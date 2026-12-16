<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\InvitationsController;
use oihana\arango\models\Documents;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use ReflectionClass;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use stdClass;

/**
 * Tests for {@see InvitationsController}, focused on the cancel-side
 * mirror that propagates `actionStatus = cancelled` from the invitation
 * document onto the target user's `invitationStatus` field.
 *
 * Historical context : this controller used to leave `user.invitationStatus`
 * stale after a soft-cancel issued from the admin invitations table,
 * causing the lifecycle badge to lie until the next manual refresh. The
 * mirror call lives in {@see \oihana\api\controllers\auth\traits\InvitationLifecycleTrait};
 * the assertions below verify that `delete()` and `deleteAll()` invoke
 * it on the correct user reference, and skip gracefully when no user
 * reference is available.
 */
#[CoversClass( InvitationsController::class )]
#[AllowMockObjectsWithoutExpectations]
class InvitationsControllerTest extends TestCase
{
    private function createController
    (
        ?Documents $invitationsModel = null ,
        ?Documents $usersModel       = null
    )
    :InvitationsController
    {
        $ref        = new ReflectionClass( InvitationsController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'model'      )->setValue( $controller , $invitationsModel ) ;
        $ref->getProperty( 'usersModel' )->setValue( $controller , $usersModel       ) ;

        return $controller ;
    }

    private function createDeleteRequest( string $invitationId = 'inv-1' ) :\Psr\Http\Message\ServerRequestInterface
    {
        return ( new ServerRequestFactory() )
            ->createServerRequest( 'DELETE' , '/invitations/' . $invitationId ) ;
    }

    private function pendingInvitation( string $key = 'inv-1' , string $userKey = 'user-42' ) :stdClass
    {
        $inv               = new stdClass() ;
        $inv->_key         = $key ;
        $inv->actionStatus = 'pending' ;
        $inv->object       = $userKey ;

        return $inv ;
    }

    // =========================================================================

    public function testDeletePropagatesCancelOntoUser() :void
    {
        $invitationsMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'update' ])
            ->getMock() ;

        $invitationsMock->method( 'get' )->willReturn( $this->pendingInvitation() ) ;

        // Invitation row update : actionStatus must flip to 'cancelled'.
        $invitationsMock->expects( $this->once() )
            ->method( 'update' )
            ->with
            (
                $this->callback( function( array $args ) :bool
                {
                    $doc = $args[ 'doc' ] ?? [] ;
                    return is_array( $doc )
                        && ( $doc[ 'actionStatus' ] ?? null ) === 'cancelled' ;
                })
            )
            ->willReturn( new stdClass() ) ;

        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'update' ])
            ->getMock() ;

        // The mirror : the user pointed by invitation.object must be
        // updated with invitationStatus = 'cancelled'. This is the
        // exact regression that motivated this test.
        $usersMock->expects( $this->once() )
            ->method( 'update' )
            ->with
            (
                $this->callback( function( array $args ) :bool
                {
                    $value = $args[ 'value' ] ?? null ;
                    $doc   = $args[ 'doc'   ] ?? [] ;

                    return $value === 'user-42'
                        && is_array( $doc )
                        && ( $doc[ 'invitationStatus' ] ?? null ) === 'cancelled' ;
                })
            )
            ->willReturn( new stdClass() ) ;

        $controller = $this->createController( $invitationsMock , $usersMock ) ;

        $result = $controller->delete( $this->createDeleteRequest() , new Response() , [ 'id' => 'inv-1' ] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testDeleteWithMissingUserReferenceSkipsMirror() :void
    {
        $invitation         = $this->pendingInvitation() ;
        $invitation->object = '' ; // legacy / corrupted row

        $invitationsMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'update' ])
            ->getMock() ;

        $invitationsMock->method( 'get'    )->willReturn( $invitation ) ;
        $invitationsMock->method( 'update' )->willReturn( new stdClass() ) ;

        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'update' ])
            ->getMock() ;

        // No user reference → the mirror writer must not be invoked at all.
        $usersMock->expects( $this->never() )->method( 'update' ) ;

        $controller = $this->createController( $invitationsMock , $usersMock ) ;

        $result = $controller->delete( $this->createDeleteRequest() , new Response() , [ 'id' => 'inv-1' ] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testDeleteUnknownInvitationReturns404AndDoesNotTouchUsers() :void
    {
        $invitationsMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'update' ])
            ->getMock() ;

        $invitationsMock->method( 'get' )->willReturn( null ) ;
        $invitationsMock->expects( $this->never() )->method( 'update' ) ;

        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'update' ])
            ->getMock() ;
        $usersMock->expects( $this->never() )->method( 'update' ) ;

        $controller = $this->createController( $invitationsMock , $usersMock ) ;

        $result = $controller->delete( $this->createDeleteRequest( 'unknown' ) , new Response() , [ 'id' => 'unknown' ] ) ;

        $this->assertSame( 404 , $result->getStatusCode() ) ;
    }

    public function testDeleteAllPropagatesCancelOntoEveryConcernedUser() :void
    {
        $invitationsMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $pending =
        [
            $this->pendingInvitation( 'inv-1' , 'user-1' ) ,
            $this->pendingInvitation( 'inv-2' , 'user-2' ) ,
        ] ;

        $invitationsMock->method( 'list' )->willReturn( $pending ) ;

        // One invitation row update per pending row.
        $invitationsMock->expects( $this->exactly( 2 ) )
            ->method( 'update' )
            ->willReturn( new stdClass() ) ;

        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'update' ])
            ->getMock() ;

        // One mirror per concerned user — bulk cancel must fan out the
        // user-side propagation, not just touch the invitations.
        $touched = [] ;

        $usersMock->expects( $this->exactly( 2 ) )
            ->method( 'update' )
            ->willReturnCallback( function( array $args ) use ( &$touched ) :stdClass
            {
                $touched[] = $args[ 'value' ] ?? null ;
                return new stdClass() ;
            }) ;

        $controller = $this->createController( $invitationsMock , $usersMock ) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'DELETE' , '/invitations' ) ;
        $result  = $controller->deleteAll( $request , new Response() , [] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
        $this->assertSame( [ 'user-1' , 'user-2' ] , $touched ) ;
    }
}
