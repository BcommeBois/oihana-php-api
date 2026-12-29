<?php

namespace tests\oihana\api\controllers\auth\traits;

use oihana\api\controllers\auth\traits\SessionsRevokerTrait;
use oihana\arango\models\Documents;
use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\ZitadelClient;

use xyz\oihana\schema\auth\Session;
use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\constants\SessionRevocationReason;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use ReflectionMethod;
use RuntimeException;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use tests\oihana\api\middlewares\RecordingLogger;

use stdClass;

/**
 * Named fixture exposing the trait under test. Declared outside the test
 * class so the trait methods can be reached via a public wrapper — PHP 8.2+
 * forbids `TraitName::CONST` references and trait methods cannot be called
 * from outside without an exposing class.
 */
class SessionsRevokerFixture
{
    use SessionsRevokerTrait
    {
        initializeZitadelPropagationTimeout as public ;
        revokeActiveSessions                as public ;
        revokeOneSession                    as public ;
    }

    /**
     * Where the trait writes its warnings.
     */
    public ?LoggerInterface $logger = null ;

    /**
     * The time the propagation to the identity provider is given.
     *
     * @return int A number of seconds.
     */
    public function getZitadelPropagationTimeout() :int
    {
        return $this->zitadelPropagationTimeoutSeconds ;
    }

    /**
     * Gives the model of the sessions.
     *
     * @param Documents|null $model The model, or `null` for none.
     *
     * @return void
     */
    public function setSessionsModel( ?Documents $model ) :void
    {
        $this->sessionsModel = $model ;
    }

    /**
     * Gives the client of the identity provider.
     *
     * @param ZitadelClient|null $client The client, or `null` for none.
     *
     * @return void
     */
    public function setZitadelClient( ?ZitadelClient $client ) :void
    {
        $this->zitadelClient = $client ;
    }
}

/**
 * What the revocation of a session writes, for one session or for every session of an account.
 *
 * @package tests\oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( SessionsRevokerTrait::class )]
#[AllowMockObjectsWithoutExpectations]
class SessionsRevokerTraitTest extends TestCase
{
    // =========================================================================
    // Fixture helpers
    // =========================================================================

    /**
     * The trait, over the model and the client given.
     *
     * @param Documents|null     $sessionsModel The model of the sessions.
     * @param ZitadelClient|null $zitadelClient The client of the identity provider.
     *
     * @return SessionsRevokerFixture
     */
    private function createFixture
    (
        ?Documents     $sessionsModel = null ,
        ?ZitadelClient $zitadelClient = null
    )
    :SessionsRevokerFixture
    {
        $fixture = new SessionsRevokerFixture() ;
        $fixture->setSessionsModel ( $sessionsModel ) ;
        $fixture->setZitadelClient ( $zitadelClient ) ;

        return $fixture ;
    }

    /**
     * A model of the sessions that reads and writes nothing by itself.
     *
     * @return Documents&MockObject
     */
    private function createSessionsMock() :Documents&MockObject
    {
        return $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'get' , 'update' ])
            ->getMock() ;
    }

    /**
     * A client of the identity provider that calls nobody.
     *
     * @return ZitadelClient&MockObject
     */
    private function createZitadelClientMock() :ZitadelClient&MockObject
    {
        return $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'revokeSession' ])
            ->getMock() ;
    }

    /**
     * A session, as the model answers it.
     *
     * @param string      $key              The key of the session.
     * @param string|null $userId           The key of its account.
     * @param string|null $zitadelSessionId Its identifier at the identity provider.
     *
     * @return stdClass
     */
    private function buildSessionRow( string $key , ?string $userId = null , ?string $zitadelSessionId = null ) :stdClass
    {
        $row         = new stdClass() ;
        $row->_key   = $key ;
        $row->userId = $userId ;

        if( $zitadelSessionId !== null )
        {
            $row->id = $zitadelSessionId ;
        }

        return $row ;
    }

    // =========================================================================
    // revokeOneSession — guards
    // =========================================================================

    public function testRevokeOneSessionReturnsFalseWithoutSessionsModel() :void
    {
        $fixture = $this->createFixture() ;

        $this->assertFalse( $fixture->revokeOneSession( 's-1' ) ) ;
    }

    public function testRevokeOneSessionReturnsFalseWithEmptyKey() :void
    {
        $fixture = $this->createFixture( $this->createSessionsMock() ) ;

        $this->assertFalse( $fixture->revokeOneSession( '' ) ) ;
    }

    // =========================================================================
    // revokeOneSession — canonical revocation write
    // =========================================================================

    public function testRevokeOneSessionWritesRevocation() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'update' )->with( $this->callback
        (
            function( array $args ) :bool
            {
                $doc = is_array( $args[ 'doc' ] ?? null ) ? $args[ 'doc' ] : [] ;

                return ( $args[ 'value' ] ?? null )      === 's-1'
                    && ( $doc[ Schema::ACTIVE ] ?? null ) === false
                    && isset( $doc[ Session::REVOKED_AT ] ) ;
            }
        )) ;

        $fixture = $this->createFixture( $sessions ) ;

        $this->assertTrue( $fixture->revokeOneSession( 's-1' , SessionRevocationReason::LOGOUT ) ) ;
    }

    public function testRevokeOneSessionStampsRevocationReason() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'update' )->with( $this->callback
        (
            function( array $args ) :bool
            {
                $doc = is_array( $args[ 'doc' ] ?? null ) ? $args[ 'doc' ] : [] ;

                return ( $doc[ Session::REVOCATION_REASON ] ?? null ) === SessionRevocationReason::ADMIN_REVOKED ;
            }
        )) ;

        $fixture = $this->createFixture( $sessions ) ;

        $fixture->revokeOneSession( 's-1' , SessionRevocationReason::ADMIN_REVOKED ) ;
    }

    // =========================================================================
    // revokeActiveSessions — guards
    // =========================================================================

    public function testRevokeActiveSessionsReturnsZeroWithoutModel() :void
    {
        $fixture = $this->createFixture() ;

        $this->assertSame( 0 , $fixture->revokeActiveSessions( 'user-42' ) ) ;
    }

    public function testRevokeActiveSessionsReturnsZeroWhenNoActiveSessions() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'list' )->willReturn( [] ) ;
        $sessions->expects( $this->never() )->method( 'update' ) ;

        $fixture = $this->createFixture( $sessions ) ;

        $this->assertSame( 0 , $fixture->revokeActiveSessions( 'user-42' ) ) ;
    }

    // =========================================================================
    // revokeActiveSessions — bulk paths
    // =========================================================================

    public function testRevokeActiveSessionsRevokesEveryRow() :void
    {
        $rows =
        [
            $this->buildSessionRow( 's-1' ) ,
            $this->buildSessionRow( 's-2' ) ,
            $this->buildSessionRow( 's-3' ) ,
        ] ;

        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'list'   )->willReturn( $rows ) ;
        $sessions->expects( $this->exactly( 3 ) )->method( 'update' ) ;

        $fixture = $this->createFixture( $sessions ) ;

        $this->assertSame( 3 , $fixture->revokeActiveSessions( 'user-42' ) ) ;
    }

    public function testRevokeActiveSessionsExcludesGivenSessionKey() :void
    {
        $rows =
        [
            $this->buildSessionRow( 's-1' ) ,
            $this->buildSessionRow( 's-keep' ) , // must NOT be revoked
            $this->buildSessionRow( 's-3' ) ,
        ] ;

        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'list' )->willReturn( $rows ) ;

        $updatedKeys = [] ;
        $sessions->expects( $this->exactly( 2 ) )
            ->method( 'update' )
            ->willReturnCallback( function( array $args ) use ( &$updatedKeys ) :null
            {
                $updatedKeys[] = $args[ 'value' ] ?? null ;
                return null ;
            } ) ;

        $fixture = $this->createFixture( $sessions ) ;

        $this->assertSame( 2 , $fixture->revokeActiveSessions( 'user-42' , 's-keep' ) ) ;
        $this->assertSame( [ 's-1' , 's-3' ] , $updatedKeys ) ;
    }

    // =========================================================================
    // revokeActiveSessions — PII anonymisation (`$anonymize = true`)
    // =========================================================================

    public function testRevokeActiveSessionsAnonymisesPiiWhenRequested() :void
    {
        $row             = $this->buildSessionRow( 's-1' ) ;
        $row->ip         = '198.51.100.42' ;
        $row->userAgent  = 'Mozilla/5.0' ;
        $row->tokenHash  = 'aaaaaaaa' ;
        $row->identifier = 'zitadel-user-99' ;
        $row->metadata   = (object) [ 'foo' => 'bar' ] ;

        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'list' )->willReturn( [ $row ] ) ;

        $captured = null ;
        $sessions->expects( $this->once() )
            ->method( 'update' )
            ->willReturnCallback( function( array $args ) use ( &$captured ) :null
            {
                $captured = $args ;
                return null ;
            } ) ;

        $fixture = $this->createFixture( $sessions ) ;

        $count = $fixture->revokeActiveSessions
        (
            'user-42' ,
            reason    : SessionRevocationReason::USER_DELETED ,
            anonymize : true
        ) ;

        $this->assertSame( 1 , $count ) ;
        $this->assertIsArray( $captured ) ;

        // Compress null-stripping disabled so the explicit nulls hit Arango.
        $this->assertSame( [] , $captured[ 'conditions' ] ?? 'missing' ) ;

        $doc = $captured[ 'doc' ] ?? [] ;

        // Canonical soft-delete shape preserved.
        $this->assertSame( false , $doc[ Schema::ACTIVE ] ?? null ) ;
        $this->assertSame( SessionRevocationReason::USER_DELETED , $doc[ Session::REVOCATION_REASON ] ?? null ) ;

        // PII anonymisation : IP truncated to /24, fields nulled out
        // explicitly (the keys must be present even though their value
        // is null), the identifier and the key of the account included.
        $this->assertSame( '198.51.100.0' , $doc[ Oihana::IP ] ?? 'missing' ) ;

        $this->assertArrayHasKey( Oihana::USER_AGENT , $doc ) ;
        $this->assertNull( $doc[ Oihana::USER_AGENT ] ) ;

        $this->assertArrayHasKey( Oihana::TOKEN_HASH , $doc ) ;
        $this->assertNull( $doc[ Oihana::TOKEN_HASH ] ) ;

        $this->assertArrayHasKey( Schema::IDENTIFIER , $doc ) ;
        $this->assertNull( $doc[ Schema::IDENTIFIER ] ) ;

        $this->assertArrayHasKey( Oihana::USER_ID , $doc ) ;
        $this->assertNull( $doc[ Oihana::USER_ID ] ) ;

        $this->assertEquals( (object) [] , $doc[ Oihana::METADATA ] ?? null ) ;
    }

    public function testRevokeActiveSessionsKeepsPiiWhenAnonymizeFalse() :void
    {
        $row             = $this->buildSessionRow( 's-1' ) ;
        $row->ip         = '198.51.100.42' ;
        $row->identifier = 'zitadel-user-99' ;

        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'list' )->willReturn( [ $row ] ) ;

        $captured = null ;
        $sessions->expects( $this->once() )
            ->method( 'update' )
            ->willReturnCallback( function( array $args ) use ( &$captured ) :null
            {
                $captured = $args ;
                return null ;
            } ) ;

        $fixture = $this->createFixture( $sessions ) ;

        $count = $fixture->revokeActiveSessions
        (
            'user-42' ,
            reason : SessionRevocationReason::USER_DISABLED
            // anonymize defaults to false
        ) ;

        $this->assertSame( 1 , $count ) ;
        $this->assertIsArray( $captured ) ;

        // No anonymisation delta : the model layer's default
        // compress() must stay enabled, so `conditions` key is NOT set.
        $this->assertArrayNotHasKey( 'conditions' , $captured ) ;

        $doc = $captured[ 'doc' ] ?? [] ;

        $this->assertSame( false , $doc[ Schema::ACTIVE ] ?? null ) ;
        $this->assertSame( SessionRevocationReason::USER_DISABLED , $doc[ Session::REVOCATION_REASON ] ?? null ) ;

        // PII fields untouched : keys must not appear in the update payload.
        $this->assertArrayNotHasKey( Oihana::IP         , $doc ) ;
        $this->assertArrayNotHasKey( Oihana::USER_AGENT , $doc ) ;
        $this->assertArrayNotHasKey( Oihana::TOKEN_HASH , $doc ) ;
        $this->assertArrayNotHasKey( Schema::IDENTIFIER , $doc ) ;
        $this->assertArrayNotHasKey( Oihana::METADATA   , $doc ) ;
    }

    public function testRevokeActiveSessionsAnonymisationTruncatesIpv6ToSlash48() :void
    {
        $row             = $this->buildSessionRow( 's-1' ) ;
        $row->ip         = '2001:db8::1' ; // IPv6 — must be truncated to /48
        $row->identifier = 'zitadel-user-99' ;

        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'list' )->willReturn( [ $row ] ) ;

        $captured = null ;
        $sessions->expects( $this->once() )
            ->method( 'update' )
            ->willReturnCallback( function( array $args ) use ( &$captured ) :null
            {
                $captured = $args ;
                return null ;
            } ) ;

        $fixture = $this->createFixture( $sessions ) ;

        $fixture->revokeActiveSessions
        (
            'user-42' ,
            reason    : SessionRevocationReason::USER_DELETED ,
            anonymize : true
        ) ;

        $doc = $captured[ 'doc' ] ?? [] ;

        // anonymizeIp() routes valid IPv6 to truncateIpToSlash48 — first
        // 48 bits preserved, last 80 bits zeroed.
        $this->assertSame( '2001:db8::' , $doc[ Oihana::IP ] ?? null ) ;
    }

    public function testRevokeActiveSessionsAnonymisationLeavesNonIpUntouched() :void
    {
        $row             = $this->buildSessionRow( 's-1' ) ;
        $row->ip         = 'not-an-ip' ; // Malformed IP — must be passed through.
        $row->identifier = 'zitadel-user-99' ;

        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'list' )->willReturn( [ $row ] ) ;

        $captured = null ;
        $sessions->expects( $this->once() )
            ->method( 'update' )
            ->willReturnCallback( function( array $args ) use ( &$captured ) :null
            {
                $captured = $args ;
                return null ;
            } ) ;

        $fixture = $this->createFixture( $sessions ) ;

        $fixture->revokeActiveSessions
        (
            'user-42' ,
            reason    : SessionRevocationReason::USER_DELETED ,
            anonymize : true
        ) ;

        $doc = $captured[ 'doc' ] ?? [] ;

        $this->assertSame( 'not-an-ip' , $doc[ Oihana::IP ] ?? null ) ;
    }

    // =========================================================================
    // Zitadel propagation — guards
    // =========================================================================

    public function testRevokeOneSessionSkipsPropagationWhenNoZitadelClient() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'update' ) ;

        // No ZitadelClient wired ; sid present on the row should NOT trigger
        // a propagation attempt — the local soft-delete still runs.
        $fixture = $this->createFixture( $sessions ) ;

        $this->assertTrue( $fixture->revokeOneSession( 's-1' , null , 'zid-1' ) ) ;
    }

    public function testRevokeOneSessionSkipsPropagationWhenSidNull() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'update' ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->never() )->method( 'revokeSession' ) ;

        $fixture = $this->createFixture( $sessions , $zitadel ) ;

        $this->assertTrue( $fixture->revokeOneSession( 's-1' ) ) ;
    }

    public function testRevokeOneSessionSkipsPropagationWhenSidEmpty() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'update' ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->never() )->method( 'revokeSession' ) ;

        $fixture = $this->createFixture( $sessions , $zitadel ) ;

        $this->assertTrue( $fixture->revokeOneSession( 's-1' , null , '' ) ) ;
    }

    // =========================================================================
    // Zitadel propagation — happy path + idempotent paths
    // =========================================================================

    public function testRevokeOneSessionPropagatesToZitadelWithSidAndTimeout() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'update' ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->once() )
            ->method( 'revokeSession' )
            ->with
            (
                $this->identicalTo( 'zid-42' ) ,
                $this->identicalTo( SessionsRevokerFixture::DEFAULT_ZITADEL_PROPAGATION_TIMEOUT_SECONDS )
            )
            ->willReturn( ZitadelOutput::success( 204 ) ) ;

        $fixture = $this->createFixture( $sessions , $zitadel ) ;

        $this->assertTrue( $fixture->revokeOneSession( 's-1' , SessionRevocationReason::ADMIN_REVOKED , 'zid-42' ) ) ;
    }

    public function testRevokeOneSessionTreatsNotFoundAsIdempotentSuccess() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'update' ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->once() )
            ->method( 'revokeSession' )
            ->willReturn( ZitadelOutput::failure( ZitadelError::HTTP_ERROR , 404 ) ) ;

        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->never() )->method( 'warning' ) ;

        $fixture = $this->createFixture( $sessions , $zitadel ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->revokeOneSession( 's-1' , null , 'zid-gone' ) ) ;
    }

    public function testRevokeOneSessionLogsWarningOnTransientFailure() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'update' ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->once() )
            ->method( 'revokeSession' )
            ->willReturn( ZitadelOutput::failure( ZitadelError::HTTP_ERROR , 500 ) ) ;

        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->once() )
            ->method( 'warning' )
            ->with( $this->stringContains( 'zid-down' ) ) ;

        $fixture = $this->createFixture( $sessions , $zitadel ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->revokeOneSession( 's-1' , null , 'zid-down' ) ) ;
    }

    public function testRevokeOneSessionLogsWarningOnTransportFailure() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'update' ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->once() )
            ->method( 'revokeSession' )
            ->willReturn( ZitadelOutput::failure( ZitadelError::TRANSPORT_ERROR ) ) ;

        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->once() )->method( 'warning' ) ;

        $fixture = $this->createFixture( $sessions , $zitadel ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->revokeOneSession( 's-1' , null , 'zid-net' ) ) ;
    }

    // =========================================================================
    // Zitadel propagation — bulk paths
    // =========================================================================

    public function testRevokeActiveSessionsPropagatesSidPerRow() :void
    {
        $rows =
        [
            $this->buildSessionRow( 's-1' , null , 'zid-1' ) ,
            $this->buildSessionRow( 's-2' , null , 'zid-2' ) ,
            $this->buildSessionRow( 's-3' , null , 'zid-3' ) ,
        ] ;

        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once()       )->method( 'list'   )->willReturn( $rows ) ;
        $sessions->expects( $this->exactly( 3 ) )->method( 'update' ) ;

        $zitadel  = $this->createZitadelClientMock() ;
        $seenSids = [] ;
        $zitadel->expects( $this->exactly( 3 ) )
            ->method( 'revokeSession' )
            ->willReturnCallback( function( string $sid , ?int $timeout ) use ( &$seenSids ) :array
            {
                $seenSids[] = $sid ;
                return ZitadelOutput::success( 204 ) ;
            } ) ;

        $fixture = $this->createFixture( $sessions , $zitadel ) ;

        $this->assertSame( 3 , $fixture->revokeActiveSessions( 'user-42' ) ) ;
        $this->assertSame( [ 'zid-1' , 'zid-2' , 'zid-3' ] , $seenSids ) ;
    }

    public function testRevokeActiveSessionsSkipsRowsWithoutSid() :void
    {
        $rows =
        [
            $this->buildSessionRow( 's-1' , null , 'zid-1' ) ,
            $this->buildSessionRow( 's-2' )                  , // no sid captured
            $this->buildSessionRow( 's-3' , null , 'zid-3' ) ,
        ] ;

        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once()       )->method( 'list'   )->willReturn( $rows ) ;
        $sessions->expects( $this->exactly( 3 ) )->method( 'update' ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->exactly( 2 ) )
            ->method( 'revokeSession' )
            ->willReturn( ZitadelOutput::success( 204 ) ) ;

        $fixture = $this->createFixture( $sessions , $zitadel ) ;

        $this->assertSame( 3 , $fixture->revokeActiveSessions( 'user-42' ) ) ;
    }

    // =========================================================================
    // Timeout configurability
    // =========================================================================

    public function testZitadelPropagationTimeoutDefaultsToConstantValue() :void
    {
        $fixture = $this->createFixture() ;

        $this->assertSame
        (
            SessionsRevokerFixture::DEFAULT_ZITADEL_PROPAGATION_TIMEOUT_SECONDS ,
            $fixture->getZitadelPropagationTimeout()
        ) ;
    }

    public function testInitializeZitadelPropagationTimeoutOverridesDefault() :void
    {
        $fixture = $this->createFixture() ;
        $fixture->initializeZitadelPropagationTimeout
        ([
            SessionsRevokerFixture::ZITADEL_PROPAGATION_TIMEOUT_SECONDS => 7 ,
        ]) ;

        $this->assertSame( 7 , $fixture->getZitadelPropagationTimeout() ) ;
    }

    public function testInitializeZitadelPropagationTimeoutIgnoresNonInteger() :void
    {
        $fixture = $this->createFixture() ;
        $fixture->initializeZitadelPropagationTimeout
        ([
            SessionsRevokerFixture::ZITADEL_PROPAGATION_TIMEOUT_SECONDS => '5' ,
        ]) ;

        $this->assertSame
        (
            SessionsRevokerFixture::DEFAULT_ZITADEL_PROPAGATION_TIMEOUT_SECONDS ,
            $fixture->getZitadelPropagationTimeout()
        ) ;
    }

    public function testInitializeZitadelPropagationTimeoutIgnoresZeroOrNegative() :void
    {
        $fixture = $this->createFixture() ;
        $fixture->initializeZitadelPropagationTimeout
        ([
            SessionsRevokerFixture::ZITADEL_PROPAGATION_TIMEOUT_SECONDS => 0 ,
        ]) ;
        $this->assertSame
        (
            SessionsRevokerFixture::DEFAULT_ZITADEL_PROPAGATION_TIMEOUT_SECONDS ,
            $fixture->getZitadelPropagationTimeout()
        ) ;

        $fixture->initializeZitadelPropagationTimeout
        ([
            SessionsRevokerFixture::ZITADEL_PROPAGATION_TIMEOUT_SECONDS => -3 ,
        ]) ;
        $this->assertSame
        (
            SessionsRevokerFixture::DEFAULT_ZITADEL_PROPAGATION_TIMEOUT_SECONDS ,
            $fixture->getZitadelPropagationTimeout()
        ) ;
    }

    public function testRevokeOneSessionUsesConfiguredTimeoutWhenOverridden() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'update' ) ;

        $zitadel = $this->createZitadelClientMock() ;
        $zitadel->expects( $this->once() )
            ->method( 'revokeSession' )
            ->with( $this->anything() , $this->identicalTo( 9 ) )
            ->willReturn( ZitadelOutput::success( 204 ) ) ;

        $fixture = $this->createFixture( $sessions , $zitadel ) ;
        $fixture->initializeZitadelPropagationTimeout
        ([
            SessionsRevokerFixture::ZITADEL_PROPAGATION_TIMEOUT_SECONDS => 9 ,
        ]) ;

        $this->assertTrue( $fixture->revokeOneSession( 's-1' , null , 'zid-1' ) ) ;
    }

    // =========================================================================
    // Failures and skipped rows
    // =========================================================================

    /**
     * A row without an Arango key cannot be written : it is skipped and not counted.
     */
    public function testRevokeActiveSessionsSkipsRowsWithoutKey() :void
    {
        $orphan = new stdClass() ;

        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'list'   )->willReturn([ $orphan , $this->buildSessionRow( 's-1' ) ]) ;
        $sessions->expects( $this->once() )->method( 'update' ) ;

        $fixture = $this->createFixture( $sessions ) ;

        $this->assertSame( 1 , $fixture->revokeActiveSessions( 'u-1' ) ) ;
    }

    /**
     * A refused read is logged and answered `0` : the caller is never interrupted.
     */
    public function testRevokeActiveSessionsLogsAndAnswersZeroWhenTheReadFails() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once()  )->method( 'list'   )->willThrowException( new RuntimeException( 'read refused' ) ) ;
        $sessions->expects( $this->never() )->method( 'update' ) ;

        $logger          = new RecordingLogger() ;
        $fixture         = $this->createFixture( $sessions ) ;
        $fixture->logger = $logger ;

        $this->assertSame( 0 , $fixture->revokeActiveSessions( 'u-1' ) ) ;

        $this->assertCount( 1 , $logger->lines ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Failed to revoke active sessions for user u-1: read refused' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * A refused write of one session is logged and answered `false`.
     */
    public function testRevokeOneSessionLogsAndAnswersFalseWhenTheWriteFails() :void
    {
        $sessions = $this->createSessionsMock() ;
        $sessions->expects( $this->once() )->method( 'update' )->willThrowException( new RuntimeException( 'write refused' ) ) ;

        $logger          = new RecordingLogger() ;
        $fixture         = $this->createFixture( $sessions ) ;
        $fixture->logger = $logger ;

        $this->assertFalse( $fixture->revokeOneSession( 's-1' ) ) ;

        $this->assertCount( 1 , $logger->lines ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Failed to revoke session s-1: write refused' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * The write guards itself against a missing model, although both callers check it first :
     * no public path reaches this guard, so it is called directly.
     */
    public function testWriteRevocationWithoutSessionsModelWritesNothing() :void
    {
        $fixture = $this->createFixture() ;

        new ReflectionMethod( $fixture , 'writeRevocation' )->invoke( $fixture , 's-1' , '2026-01-01T00:00:00Z' , null ) ;

        $this->assertNull( $fixture->logger ) ;
    }
}
