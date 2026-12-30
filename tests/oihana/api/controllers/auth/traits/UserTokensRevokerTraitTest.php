<?php

namespace tests\oihana\api\controllers\auth\traits;

use ReflectionMethod;
use RuntimeException;
use stdClass;

use oihana\api\auth\ExpectedAccountLocks;
use oihana\api\controllers\auth\traits\UserTokensRevokerTrait;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelErrorId;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use tests\oihana\api\auth\casbin\mocks\InMemoryMemcached;
use tests\oihana\api\middlewares\RecordingLogger;

use xyz\oihana\schema\auth\User;

/**
 * Bare consumer of UserTokensRevokerTrait used by the test class.
 *
 * Exposes the otherwise-protected method as a public hook so the
 * tests can exercise it directly, and provides setters that bypass
 * the DI `initialize*()` flows the trait expects in production. The
 * retry delays are zeroed at construction time so the loop runs
 * deterministically without ever sleeping for real.
 */
class UserTokensRevokerFixture
{
    use UserTokensRevokerTrait ;

    public ?LoggerInterface $logger = null ;

    public function __construct()
    {
        $this->unlockRetryDelaysMs = [ 0 , 0 , 0 ] ;
    }

    public function callRevoke( string $userKey ) :bool
    {
        return $this->revokeAllUserTokens( $userKey ) ;
    }

    /**
     * Sets where the locks are announced, as a controller does.
     *
     * @param ExpectedAccountLocks|null $locks Where.
     */
    public function setExpectedLocks( ?ExpectedAccountLocks $locks ) :void
    {
        $this->initializeExpectedLocks( [ self::EXPECTED_LOCKS => $locks ] , null ) ;
    }

    /**
     * Replaces the delays, in milliseconds, slept between two unlock attempts.
     *
     * @param array<int, int> $delays The delays.
     */
    public function setUnlockRetryDelays( array $delays ) :void
    {
        $this->unlockRetryDelaysMs = $delays ;
    }

    public function setUsersModel( ?Documents $model ) :void
    {
        $this->usersModel = $model ;
    }

    public function setZitadelClient( ?ZitadelClient $client ) :void
    {
        $this->zitadelClient = $client ;
    }
}

#[CoversTrait( UserTokensRevokerTrait::class )]
#[AllowMockObjectsWithoutExpectations]
class UserTokensRevokerTraitTest extends TestCase
{
    private function createUsersModelMock() :Documents&MockObject
    {
        return $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'update' ])
            ->getMock() ;
    }

    private function createZitadelClientMock() :ZitadelClient&MockObject
    {
        return $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'lockUser' , 'unlockUser' ])
            ->getMock() ;
    }

    private function rawSuccess( int $status = 200 ) :array
    {
        return ZitadelOutput::success( $status ) ;
    }

    private function rawFailure( int $status , string $error = ZitadelError::HTTP_ERROR ) :array
    {
        return ZitadelOutput::failure( $error , $status ) ;
    }

    /**
     * What Zitadel answers when the state of the user is the reason of its refusal : a `400`, and an identifier.
     *
     * @param string $errorId The identifier of the error.
     *
     * @return array<string, mixed>
     */
    private function rawRefusal( string $errorId ) :array
    {
        $rawBody = json_encode( [ 'code' => 9 , 'message' => "Refused ($errorId)" ] ) ;

        return ZitadelOutput::failure( ZitadelError::HTTP_ERROR , 400 , json_decode( $rawBody ) , $rawBody ) ;
    }

    private function userObject( string $identifier ) :stdClass
    {
        $u             = new stdClass() ;
        $u->_key       = 'u-1' ;
        $u->identifier = $identifier ;
        return $u ;
    }

    public function testReturnsFalseOnEmptyKey() :void
    {
        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setUsersModel( $this->createUsersModelMock() ) ;

        $this->assertFalse( $fixture->callRevoke( '' ) ) ;
    }

    public function testReturnsFalseWhenUsersModelMissing() :void
    {
        $fixture = new UserTokensRevokerFixture() ;
        // No setUsersModel — wire intentionally absent

        $this->assertFalse( $fixture->callRevoke( 'u-1' ) ) ;
    }

    public function testSetsTokensInvalidBeforeOnArango() :void
    {
        $usersModel = $this->createUsersModelMock() ;
        $usersModel->method( 'get' )->willReturn( $this->userObject( 'zid-1' ) ) ;

        $captured = null ;
        $usersModel->expects( $this->once() )
            ->method( 'update' )
            ->willReturnCallback
            (
                function( array $args ) use ( &$captured )
                {
                    $captured = $args ;
                    return null ;
                }
            ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->method( 'lockUser'   )->willReturn( $this->rawSuccess() ) ;
        $zitadel->method( 'unlockUser' )->willReturn( $this->rawSuccess() ) ;

        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setUsersModel   ( $usersModel ) ;
        $fixture->setZitadelClient( $zitadel    ) ;

        $before = time() ;
        $result = $fixture->callRevoke( 'u-1' ) ;
        $after  = time() ;

        $this->assertTrue( $result ) ;
        $this->assertSame( Schema::_KEY , $captured[ Arango::KEY   ] ) ;
        $this->assertSame( 'u-1'        , $captured[ Arango::VALUE ] ) ;
        $this->assertArrayHasKey( User::TOKENS_INVALID_BEFORE , $captured[ Arango::DOC ] ) ;

        $stamped = $captured[ Arango::DOC ][ User::TOKENS_INVALID_BEFORE ] ;

        $this->assertGreaterThanOrEqual( $before , $stamped ) ;
        $this->assertLessThanOrEqual   ( $after  , $stamped ) ;
    }

    public function testSkipsZitadelWhenClientUnwired() :void
    {
        $usersModel = $this->createUsersModelMock() ;
        $usersModel->method( 'get'    )->willReturn( $this->userObject( 'zid-1' ) ) ;
        $usersModel->expects( $this->once() )->method( 'update' ) ;

        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setUsersModel( $usersModel ) ;
        // No setZitadelClient — wire intentionally absent

        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;
    }

    public function testSkipsZitadelWhenUserHasNoIdentifier() :void
    {
        $usersModel = $this->createUsersModelMock() ;

        // User row exists but carries no `identifier` (legacy / orphan row)
        $u = new stdClass() ;
        $u->_key = 'u-1' ;

        $usersModel->method( 'get'    )->willReturn( $u ) ;
        $usersModel->expects( $this->once() )->method( 'update' ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->never() )->method( 'lockUser'   ) ;
        $zitadel->expects( $this->never() )->method( 'unlockUser' ) ;

        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setUsersModel   ( $usersModel ) ;
        $fixture->setZitadelClient( $zitadel    ) ;

        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;
    }

    public function testCallsLockThenUnlockHappyPath() :void
    {
        $usersModel = $this->createUsersModelMock() ;
        $usersModel->method( 'get'    )->willReturn( $this->userObject( 'zid-1' ) ) ;
        $usersModel->method( 'update' )->willReturn( null ) ;

        $zitadel = $this->createZitadelClientMock() ;

        $zitadel->expects( $this->once() )
            ->method( 'lockUser' )
            ->with   ( 'zid-1'   )
            ->willReturn( $this->rawSuccess() ) ;

        $zitadel->expects( $this->once() )
            ->method( 'unlockUser' )
            ->with   ( 'zid-1'     )
            ->willReturn( $this->rawSuccess() ) ;

        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setUsersModel   ( $usersModel ) ;
        $fixture->setZitadelClient( $zitadel    ) ;

        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;
    }

    public function testAbstainsFromUnlockOnLock409() :void
    {
        $usersModel = $this->createUsersModelMock() ;
        $usersModel->method( 'get'    )->willReturn( $this->userObject( 'zid-1' ) ) ;
        $usersModel->method( 'update' )->willReturn( null ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->once()  )->method( 'lockUser'   )->willReturn( $this->rawFailure( 409 ) ) ;
        $zitadel->expects( $this->never() )->method( 'unlockUser' ) ;

        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->atLeastOnce() )->method( 'warning' ) ;

        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setUsersModel   ( $usersModel ) ;
        $fixture->setZitadelClient( $zitadel    ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;
    }

    /**
     * Zitadel answers a `400` to the lock of a user that is locked already, or deactivated : it is told in a warning, never as
     * a failure, and the user is not unlocked.
     */
    public function testAUserThatCannotBeLockedIsLeftAsItIs() :void
    {
        $locks   = new ExpectedAccountLocks( new InMemoryMemcached() ) ;
        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->once()  )->method( 'lockUser'   )->willReturn( $this->rawRefusal( ZitadelErrorId::USER_NOT_LOCKABLE ) ) ;
        $zitadel->expects( $this->never() )->method( 'unlockUser' ) ;

        $fixture = $this->announcing( $locks , $zitadel ) ;
        $fixture->logger = $logger = new RecordingLogger() ;

        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;
        $this->assertSame( [ LogLevel::WARNING ] , array_column( $logger->lines , 'level' ) ) ;
        $this->assertStringContainsString( 'zid-1 was already locked or deactivated on Zitadel' , $logger->lines[ 0 ][ 'message' ] ) ;
        $this->assertFalse( $locks->take( 'zid-1' ) , 'No lock was set : the next one is a true one.' ) ;
    }

    /**
     * Any other `400` stays a failure, the refusal of an unlock included.
     */
    #[TestWith([ 'COMMAND-other1' ])]
    #[TestWith([ ZitadelErrorId::USER_NOT_LOCKED ])]
    public function testAnotherRefusalOfTheLockIsAnError( string $errorId ) :void
    {
        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->once()  )->method( 'lockUser'   )->willReturn( $this->rawRefusal( $errorId ) ) ;
        $zitadel->expects( $this->never() )->method( 'unlockUser' ) ;

        $fixture = $this->announcing( new ExpectedAccountLocks( new InMemoryMemcached() ) , $zitadel ) ;
        $fixture->logger = $logger = new RecordingLogger() ;

        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;
        $this->assertSame( [ LogLevel::ERROR ] , array_column( $logger->lines , 'level' ) ) ;
    }

    /**
     * The first unlock was done but its answer was lost : the second one is told that the user is not locked. Nothing is wrong.
     */
    public function testAnUnlockWhoseAnswerWasLostIsNotAnAlert() :void
    {
        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->method( 'lockUser' )->willReturn( $this->rawSuccess() ) ;
        $zitadel->expects( $this->exactly( 2 ) )->method( 'unlockUser' )->willReturnOnConsecutiveCalls
        (
            $this->rawFailure( 0 , ZitadelError::TRANSPORT_ERROR ) ,
            $this->rawRefusal( ZitadelErrorId::USER_NOT_LOCKED )
        ) ;

        $fixture = $this->announcing( new ExpectedAccountLocks( new InMemoryMemcached() ) , $zitadel ) ;
        $fixture->logger = $logger = new RecordingLogger() ;

        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;
        $this->assertSame( [] , $logger->lines ) ;
    }

    /**
     * Any other refusal of the unlock leaves the user locked, and is told as such.
     */
    #[TestWith([ 'COMMAND-other1' ])]
    #[TestWith([ ZitadelErrorId::USER_NOT_LOCKABLE ])]
    public function testAnotherRefusalOfTheUnlockIsAnAlert( string $errorId ) :void
    {
        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->method( 'lockUser' )->willReturn( $this->rawSuccess() ) ;
        $zitadel->expects( $this->exactly( 3 ) )->method( 'unlockUser' )->willReturn( $this->rawRefusal( $errorId ) ) ;

        $fixture = $this->announcing( new ExpectedAccountLocks( new InMemoryMemcached() ) , $zitadel ) ;
        $fixture->logger = $logger = new RecordingLogger() ;

        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;
        $this->assertSame( [ LogLevel::CRITICAL ] , array_column( $logger->lines , 'level' ) ) ;
    }

    public function testLogsErrorOnLockFailure() :void
    {
        $usersModel = $this->createUsersModelMock() ;
        $usersModel->method( 'get'    )->willReturn( $this->userObject( 'zid-1' ) ) ;
        $usersModel->method( 'update' )->willReturn( null ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->once()  )->method( 'lockUser'   )->willReturn( $this->rawFailure( 503 ) ) ;
        $zitadel->expects( $this->never() )->method( 'unlockUser' ) ;

        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->atLeastOnce() )->method( 'error' ) ;

        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setUsersModel   ( $usersModel ) ;
        $fixture->setZitadelClient( $zitadel    ) ;
        $fixture->logger = $logger ;

        // Arango cutoff still applied → returns true
        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;
    }

    public function testRetriesUnlockOnFailureThenLogsCritical() :void
    {
        $usersModel = $this->createUsersModelMock() ;
        $usersModel->method( 'get'    )->willReturn( $this->userObject( 'zid-1' ) ) ;
        $usersModel->method( 'update' )->willReturn( null ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->method( 'lockUser' )->willReturn( $this->rawSuccess() ) ;

        // Three unlock failures in a row → critical log + give up
        $zitadel->expects( $this->exactly( 3 ) )
            ->method( 'unlockUser' )
            ->willReturn( $this->rawFailure( 503 ) ) ;

        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->atLeastOnce() )->method( 'critical' ) ;

        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setUsersModel   ( $usersModel ) ;
        $fixture->setZitadelClient( $zitadel    ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;
    }

    public function testUnlockSucceedsOnSecondAttempt() :void
    {
        $usersModel = $this->createUsersModelMock() ;
        $usersModel->method( 'get'    )->willReturn( $this->userObject( 'zid-1' ) ) ;
        $usersModel->method( 'update' )->willReturn( null ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->method( 'lockUser' )->willReturn( $this->rawSuccess() ) ;

        $unlockCalls = 0 ;
        $zitadel->expects( $this->exactly( 2 ) )
            ->method( 'unlockUser' )
            ->willReturnCallback
            (
                function() use ( &$unlockCalls )
                {
                    $unlockCalls++ ;
                    return $unlockCalls === 1
                        ? $this->rawFailureLocal( 503 )
                        : $this->rawSuccessLocal( 200 ) ;
                }
            ) ;

        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->never() )->method( 'critical' ) ;

        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setUsersModel   ( $usersModel ) ;
        $fixture->setZitadelClient( $zitadel    ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;
    }

    public function testReturnsFalseWhenArangoUpdateFails() :void
    {
        $usersModel = $this->createUsersModelMock() ;
        $usersModel->method( 'get'    )->willReturn( $this->userObject( 'zid-1' ) ) ;
        $usersModel->method( 'update' )->willThrowException( new RuntimeException( 'arango boom' ) ) ;

        $zitadel = $this->createZitadelClientMock() ;
        // The Zitadel cut still attempts to run — the Arango failure is internal
        $zitadel->method( 'lockUser'   )->willReturn( $this->rawSuccess() ) ;
        $zitadel->method( 'unlockUser' )->willReturn( $this->rawSuccess() ) ;

        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setUsersModel   ( $usersModel ) ;
        $fixture->setZitadelClient( $zitadel    ) ;

        $this->assertFalse( $fixture->callRevoke( 'u-1' ) ) ;
    }

    /**
     * Between two failed unlock attempts the trait waits the configured delay — never after
     * the last one.
     */
    public function testWaitsBetweenTwoUnlockAttempts() :void
    {
        $usersModel = $this->createUsersModelMock() ;
        $usersModel->method( 'get'    )->willReturn( $this->userObject( 'zid-1' ) ) ;
        $usersModel->method( 'update' )->willReturn( null ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->method( 'lockUser' )->willReturn( $this->rawSuccess() ) ;
        $zitadel->expects( $this->exactly( 2 ) )->method( 'unlockUser' )->willReturn( $this->rawFailure( 503 ) ) ;

        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setUsersModel        ( $usersModel ) ;
        $fixture->setZitadelClient     ( $zitadel    ) ;
        $fixture->setUnlockRetryDelays ( [ 1 , 1 ]   ) ;

        $start = hrtime( true ) ;

        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;

        $this->assertGreaterThanOrEqual( 1_000_000 , hrtime( true ) - $start , 'One delay of 1 ms must have been slept.' ) ;
    }

    /**
     * A user that cannot be read is logged, and the Zitadel cut is skipped for want of an
     * identifier : the local cutoff is still stamped.
     */
    public function testAnUnreadableUserIsLoggedAndTheLocalCutoffStillApplies() :void
    {
        $usersModel = $this->createUsersModelMock() ;
        $usersModel->method( 'get' )->willThrowException( new RuntimeException( 'read refused' ) ) ;
        $usersModel->expects( $this->once() )->method( 'update' ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->never() )->method( 'lockUser' ) ;

        $logger = new RecordingLogger() ;

        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setUsersModel   ( $usersModel ) ;
        $fixture->setZitadelClient( $zitadel    ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->callRevoke( 'u-1' ) ) ;

        $this->assertSame
        (
            'revokeAllUserTokens: failed to load user u-1 to resolve Zitadel identifier: read refused' ,
            $logger->lines[ 0 ][ 'message' ]
        ) ;

        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ) ;
    }

    /**
     * The lock the API sets is announced before Zitadel is called : the alert of the locks must not take it for a true one.
     */
    public function testTheLockIsAnnouncedBeforeItIsSet() :void
    {
        $locks   = new ExpectedAccountLocks( new InMemoryMemcached() ) ;
        $zitadel = $this->createZitadelClientMock() ;

        $zitadel->expects( $this->once() )->method( 'lockUser' )->willReturnCallback( function() use ( $locks ) :array
        {
            $this->assertTrue( $locks->take( 'zid-1' ) , 'Announced before the call.' ) ;
            $locks->expect( 'zid-1' ) ;

            return $this->rawSuccess() ;
        } ) ;
        $zitadel->method( 'unlockUser' )->willReturn( $this->rawSuccess() ) ;

        $this->assertTrue( $this->announcing( $locks , $zitadel )->callRevoke( 'u-1' ) ) ;
        $this->assertTrue( $locks->take( 'zid-1' ) , 'Still announced : Zitadel tells the lock a little after it.' ) ;
    }

    /**
     * An account already locked, or a call that failed, sets no lock : the announcement would hide a true one.
     */
    #[TestWith([ 409 ])]
    #[TestWith([ 500 ])]
    public function testTheAnnouncementIsTakenBackWhenNoLockWasSet( int $status ) :void
    {
        $locks   = new ExpectedAccountLocks( new InMemoryMemcached() ) ;
        $zitadel = $this->createZitadelClientMock() ;

        $zitadel->method( 'lockUser'   )->willReturn( $this->rawFailure( $status ) ) ;
        $zitadel->method( 'unlockUser' )->willReturn( $this->rawSuccess() ) ;

        $this->announcing( $locks , $zitadel )->callRevoke( 'u-1' ) ;

        $this->assertFalse( $locks->take( 'zid-1' ) ) ;
    }

    /**
     * The three private steps guard themselves against what `revokeAllUserTokens()` already
     * checks — a missing client or a missing model. No public path reaches these guards, so
     * they are called directly.
     */
    public function testThePrivateStepsGuardThemselvesWithoutTheirDependencies() :void
    {
        $fixture = new UserTokensRevokerFixture() ;

        $this->assertFalse( new ReflectionMethod( $fixture , 'attemptUnlockWithRetry'   )->invoke( $fixture , 'zid-1' ) ) ;
        $this->assertNull ( new ReflectionMethod( $fixture , 'resolveUserIdentifier'    )->invoke( $fixture , 'u-1'   ) ) ;
        $this->assertFalse( new ReflectionMethod( $fixture , 'stampTokensInvalidBefore' )->invoke( $fixture , 'u-1'   ) ) ;
    }

    /**
     * A fixture that announces its locks, for the account `zid-1`.
     *
     * @param ExpectedAccountLocks $locks   Where they are announced.
     * @param ZitadelClient        $zitadel The client of Zitadel.
     *
     * @return UserTokensRevokerFixture
     */
    private function announcing( ExpectedAccountLocks $locks , ZitadelClient $zitadel ) :UserTokensRevokerFixture
    {
        $users = $this->createUsersModelMock() ;
        $users->method( 'get'    )->willReturn( $this->userObject( 'zid-1' ) ) ;
        $users->method( 'update' )->willReturn( null ) ;

        $fixture = new UserTokensRevokerFixture() ;
        $fixture->setExpectedLocks( $locks   ) ;
        $fixture->setUsersModel   ( $users   ) ;
        $fixture->setZitadelClient( $zitadel ) ;

        return $fixture ;
    }

    // -----------------------------------------------------------
    // Local helpers reused by closure-based callbacks where the
    // private $this binding is needed.
    // -----------------------------------------------------------

    private function rawSuccessLocal( int $status ) :array
    {
        return $this->rawSuccess( $status ) ;
    }

    private function rawFailureLocal( int $status ) :array
    {
        return $this->rawFailure( $status ) ;
    }
}
