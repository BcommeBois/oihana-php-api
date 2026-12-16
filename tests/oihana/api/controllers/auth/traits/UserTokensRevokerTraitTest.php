<?php

namespace tests\oihana\api\controllers\auth\traits;

use RuntimeException;
use stdClass;

use oihana\api\controllers\auth\traits\UserTokensRevokerTrait;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;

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
