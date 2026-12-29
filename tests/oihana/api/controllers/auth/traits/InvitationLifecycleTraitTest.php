<?php

namespace tests\oihana\api\controllers\auth\traits;

use oihana\api\controllers\auth\traits\InvitationLifecycleTrait;
use oihana\arango\models\Documents;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;

use ReflectionMethod;

use RuntimeException;

use stdClass;

/**
 * Named fixture exposing the trait. Trait constants must be referenced
 * via the consuming class (PHP 8.2+ forbids `TraitName::CONST`), so this
 * fixture also serves as the canonical entry point for any future
 * additions to the trait.
 */
class InvitationLifecycleTraitFixture
{
    use InvitationLifecycleTrait ;

    public ?Documents       $usersModel = null ;
    public ?LoggerInterface $logger     = null ;

    public function callSetUserInvitationStatus( string $userKey , string $status ) :void
    {
        // Public proxy because the trait method is protected.
        $method = new ReflectionMethod( $this , 'setUserInvitationStatus' ) ;
        $method->invoke( $this , $userKey , $status ) ;
    }

    public function callComputeMirrorTarget( ?int $loginsCount , ?string $latestActionStatus , ?string $current = null ) :?string
    {
        $method = new ReflectionMethod( $this , 'computeMirrorTarget' ) ;
        return $method->invoke( $this , $loginsCount , $latestActionStatus , $current ) ;
    }

    public function callWriteUserInvitationStatus( string $userKey , string $status ) :void
    {
        $method = new ReflectionMethod( $this , 'writeUserInvitationStatus' ) ;
        $method->invoke( $this , $userKey , $status ) ;
    }
}

/**
 * Tests for {@see InvitationLifecycleTrait}, the shared mirror writer
 * consumed by every controller that mutates an invitation row
 * (UsersInviteController, InvitationsController).
 *
 * Locks down the four contracts the rest of the auth stack relies on:
 *  - nominal write hits the users model with the expected payload shape
 *  - empty userKey is a silent no-op
 *  - null usersModel is a silent no-op
 *  - a thrown update is swallowed and logged, never re-thrown
 *  - `writeUserInvitationStatus()`, which the resync command calls, lets
 *    the thrown update through
 */
#[CoversTrait( InvitationLifecycleTrait::class )]
#[AllowMockObjectsWithoutExpectations]
class InvitationLifecycleTraitTest extends TestCase
{
    /**
     * An invitation is removed once it has ended long ago : the user keeps what he already says, except that he waits for
     * an invitation that is gone.
     */
    public function testAnInvitationThatIsGoneLeavesTheUserWhatItSaid() :void
    {
        $fixture = new InvitationLifecycleTraitFixture() ;

        $this->assertSame( 'expired'   , $fixture->callComputeMirrorTarget( 0 , null , 'pending'   ) ) ;
        $this->assertSame( 'expired'   , $fixture->callComputeMirrorTarget( 0 , null , 'expired'   ) ) ;
        $this->assertSame( 'cancelled' , $fixture->callComputeMirrorTarget( 0 , null , 'cancelled' ) ) ;
        $this->assertSame( 'none'      , $fixture->callComputeMirrorTarget( 0 , null , 'none'      ) ) ;
        $this->assertSame( 'none'      , $fixture->callComputeMirrorTarget( 0 , null , ''          ) ) ;
        $this->assertSame( 'none'      , $fixture->callComputeMirrorTarget( 0 , null               ) ) ;

        $this->assertSame( 'pending' , $fixture->callComputeMirrorTarget( 0 , 'pending' , 'expired' ) , 'an invitation still there decides' ) ;
        $this->assertNull( $fixture->callComputeMirrorTarget( 3 , null , 'pending' ) , 'an activated user is left alone' ) ;
    }

    public function testNominalCallWritesExpectedPayload() :void
    {
        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'update' ])
            ->getMock() ;

        $usersMock->expects( $this->once() )
            ->method( 'update' )
            ->with
            (
                $this->callback( function( array $args ) :bool
                {
                    $key   = $args[ 'key'   ] ?? null ;
                    $value = $args[ 'value' ] ?? null ;
                    $doc   = $args[ 'doc'   ] ?? null ;

                    return $key   === '_key'
                        && $value === '42'
                        && is_array( $doc )
                        && ( $doc[ 'invitationStatus' ] ?? null ) === 'cancelled'
                        && isset( $doc[ 'modified' ] ) ;
                })
            )
            ->willReturn( new stdClass() ) ;

        $fixture = new InvitationLifecycleTraitFixture() ;
        $fixture->usersModel = $usersMock ;

        $fixture->callSetUserInvitationStatus( '42' , 'cancelled' ) ;
    }

    public function testEmptyUserKeyIsNoOp() :void
    {
        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'update' ])
            ->getMock() ;

        $usersMock->expects( $this->never() )->method( 'update' ) ;

        $fixture = new InvitationLifecycleTraitFixture() ;
        $fixture->usersModel = $usersMock ;

        $fixture->callSetUserInvitationStatus( '' , 'cancelled' ) ;
    }

    public function testNullUsersModelIsNoOp() :void
    {
        $fixture = new InvitationLifecycleTraitFixture() ;
        $fixture->usersModel = null ;

        // Must not throw despite the absent dependency.
        $fixture->callSetUserInvitationStatus( '42' , 'cancelled' ) ;

        $this->assertTrue( true ) ;
    }

    public function testComputeMirrorTargetReturnsNullWhenUserAlreadyActivated() :void
    {
        $fixture = new InvitationLifecycleTraitFixture() ;

        // loginsCount > 0 ⇒ user has logged in at least once.
        // The mirror is irrelevant; the resync command must skip.
        $this->assertNull( $fixture->callComputeMirrorTarget( 1    , 'pending'   ) ) ;
        $this->assertNull( $fixture->callComputeMirrorTarget( 1    , null        ) ) ;
        $this->assertNull( $fixture->callComputeMirrorTarget( 5    , 'cancelled' ) ) ;
        $this->assertNull( $fixture->callComputeMirrorTarget( 1000 , 'accepted'  ) ) ;
    }

    public function testComputeMirrorTargetReturnsNoneWhenNoInvitationExists() :void
    {
        $fixture = new InvitationLifecycleTraitFixture() ;

        // loginsCount 0 / null  + no latest invitation
        $this->assertSame( 'none' , $fixture->callComputeMirrorTarget( 0    , null ) ) ;
        $this->assertSame( 'none' , $fixture->callComputeMirrorTarget( null , null ) ) ;
        $this->assertSame( 'none' , $fixture->callComputeMirrorTarget( 0    , ''   ) ) ;
    }

    public function testComputeMirrorTargetMirrorsLatestInvitationActionStatus() :void
    {
        $fixture = new InvitationLifecycleTraitFixture() ;

        // loginsCount 0 + latest invitation present ⇒ mirror its actionStatus.
        $this->assertSame( 'pending'   , $fixture->callComputeMirrorTarget( 0    , 'pending'   ) ) ;
        $this->assertSame( 'cancelled' , $fixture->callComputeMirrorTarget( 0    , 'cancelled' ) ) ;
        $this->assertSame( 'expired'   , $fixture->callComputeMirrorTarget( 0    , 'expired'   ) ) ;
        $this->assertSame( 'accepted'  , $fixture->callComputeMirrorTarget( null , 'accepted'  ) ) ;
    }

    public function testUpdateFailureIsSwallowedAndLogged() :void
    {
        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'update' ])
            ->getMock() ;

        $usersMock->method( 'update' )
            ->willThrowException( new RuntimeException( 'arango down' ) ) ;

        $loggerMock = $this->createMock( LoggerInterface::class ) ;
        $loggerMock->expects( $this->once() )
            ->method( 'warning' )
            ->with( $this->stringContains( '42' ) ) ;

        $fixture = new InvitationLifecycleTraitFixture() ;
        $fixture->usersModel = $usersMock ;
        $fixture->logger     = $loggerMock ;

        // The invitation cancel must never crash because the user
        // mirror could not be written — guarantee enforced here.
        $fixture->callSetUserInvitationStatus( '42' , 'cancelled' ) ;
    }

    /**
     * The write the resync command calls lets a refused update through, so the command can count it.
     */
    public function testWriteLetsTheUpdateFailureThrough() :void
    {
        $usersMock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'update' ])
            ->getMock() ;

        $usersMock->method( 'update' )
            ->willThrowException( new RuntimeException( 'arango down' ) ) ;

        $fixture = new InvitationLifecycleTraitFixture() ;
        $fixture->usersModel = $usersMock ;

        $this->expectException( RuntimeException::class ) ;
        $this->expectExceptionMessage( 'arango down' ) ;

        $fixture->callWriteUserInvitationStatus( '42' , 'cancelled' ) ;
    }
}
