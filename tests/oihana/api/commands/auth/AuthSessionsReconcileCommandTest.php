<?php

namespace tests\oihana\api\commands\auth ;

use oihana\api\commands\auth\AuthSessionsReconcileCommand;
use oihana\arango\models\Documents;
use oihana\zitadel\ZitadelClient;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionException;
use ReflectionMethod;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

use xyz\oihana\schema\constants\SessionRevocationReason;

/**
 * Tests for {@see AuthSessionsReconcileCommand}, focused on the
 * private helpers that drive the reconcile sweep : Zitadel audit
 * classification (200 / 404 / transient), the AQL bulk flip query
 * shape, the rows-without-sid classifier, and the `--scope`
 * validator.
 *
 * The dry-run / apply branching, the actual Documents reads, the
 * progress bar wiring and the cron orchestration are exercised by
 * the E2E command ({@see AuthTestSessionsReconcileCommand}) and by
 * manual smoke against a live Zitadel.
 *
 * Pattern aligned on {@see AuthSessionsRevokeAllCommandTest} (Lot A
 * — reflection + onlyMethods) and {@see AuthSessionsPurgeCommandTest}
 * (Lot B — partial mock that overrides `getDocuments`).
 */
#[CoversClass( AuthSessionsReconcileCommand::class )]
#[AllowMockObjectsWithoutExpectations]
class AuthSessionsReconcileCommandTest extends TestCase
{
    /**
     * @throws ReflectionException
     */
    private function commandWithoutKernel() :AuthSessionsReconcileCommand
    {
        return new ReflectionClass( AuthSessionsReconcileCommand::class )
            ->newInstanceWithoutConstructor() ;
    }

    /**
     * Partial mock that bypasses the Kernel constructor and
     * overrides `getDocuments` so the AQL queries built by the
     * private helpers can be captured without hitting a real
     * database.
     */
    private function commandWithMockedGetDocuments() :MockObject&AuthSessionsReconcileCommand
    {
        return $this->getMockBuilder( AuthSessionsReconcileCommand::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'getDocuments' ] )
            ->getMock() ;
    }

    /**
     * @throws ReflectionException
     */
    private function invokePrivate( AuthSessionsReconcileCommand $command , string $method , array $args = [] ) :mixed
    {
        return new ReflectionMethod( $command , $method )->invokeArgs( $command , $args ) ;
    }

    private function makeDocumentsMock()
    {
        return $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [] )
            ->getMock() ;
    }

    private function makeZitadelMock( array $methods )
    {
        return $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods( $methods )
            ->getMock() ;
    }

    private function setProtected( AuthSessionsReconcileCommand $command , string $property , mixed $value ) :void
    {
        $reflection = new ReflectionClass( $command ) ;
        $prop       = $reflection->getProperty( $property ) ;
        $prop->setValue( $command , $value ) ;
    }

    private function inputWithScope( ?string $scope ) :ArrayInput
    {
        $definition = new InputDefinition
        ([
            new InputOption( AuthSessionsReconcileCommand::OPTION_SCOPE , null , InputOption::VALUE_REQUIRED , '' , AuthSessionsReconcileCommand::SCOPE_FULL ) ,
        ]) ;

        return new ArrayInput
        (
            $scope === null ? [] : [ '--' . AuthSessionsReconcileCommand::OPTION_SCOPE => $scope ] ,
            $definition
        ) ;
    }

    // =========================================================================
    // auditAgainstZitadel — classification by HTTP status
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testAuditClassifies200As404AsOrphanAndOthersAsErrors() :void
    {
        $command = $this->commandWithoutKernel() ;

        $zitadel = $this->makeZitadelMock( [ 'getSessionRaw' ] ) ;
        $zitadel->method( 'getSessionRaw' )->willReturnOnConsecutiveCalls(
            [ 'success' => true  , 'status' => 200 ] ,
            [ 'success' => false , 'status' => 404 ] ,
            [ 'success' => false , 'status' => 503 ] ,
            [ 'success' => false , 'status' => 404 ] ,
        ) ;

        $this->setProtected( $command , 'zitadelClient' , $zitadel ) ;

        $rows =
        [
            [ 'sessionKey' => 's1' , 'sid' => 'sid-alive' ] ,
            [ 'sessionKey' => 's2' , 'sid' => 'sid-gone'  ] ,
            [ 'sessionKey' => 's3' , 'sid' => 'sid-flaky' ] ,
            [ 'sessionKey' => 's4' , 'sid' => 'sid-gone2' ] ,
        ] ;

        $result = $this->invokePrivate
        (
            $command ,
            'auditAgainstZitadel' ,
            [ new BufferedOutput() , $rows , 2 ]
        ) ;

        $this->assertSame( [ 's2' , 's4' ] , $result[ 'orphans' ] ) ;
        $this->assertSame( 1 , $result[ 'alive'  ] ) ;
        $this->assertSame( 1 , $result[ 'errors' ] ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testAuditTreatsThrowableAsTransientError() :void
    {
        $command = $this->commandWithoutKernel() ;

        $zitadel = $this->makeZitadelMock( [ 'getSessionRaw' ] ) ;
        $zitadel->method( 'getSessionRaw' )->willThrowException( new \RuntimeException( 'connection refused' ) ) ;

        $this->setProtected( $command , 'zitadelClient' , $zitadel ) ;

        $rows =
        [
            [ 'sessionKey' => 's1' , 'sid' => 'sid-a' ] ,
            [ 'sessionKey' => 's2' , 'sid' => 'sid-b' ] ,
        ] ;

        $result = $this->invokePrivate
        (
            $command ,
            'auditAgainstZitadel' ,
            [ new BufferedOutput() , $rows , 2 ]
        ) ;

        $this->assertSame( []  , $result[ 'orphans' ] ) ;
        $this->assertSame( 0   , $result[ 'alive'  ] ) ;
        $this->assertSame( 2   , $result[ 'errors' ] ) ;
    }

    // =========================================================================
    // bulkFlipOrphans — AQL query shape + binds
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testBulkFlipOrphansReturnsZeroWhenInputIsEmpty() :void
    {
        $command = $this->commandWithMockedGetDocuments() ;
        $command->expects( $this->never() )->method( 'getDocuments' ) ;

        $count = $this->invokePrivate( $command , 'bulkFlipOrphans' , [ [] ] ) ;

        $this->assertSame( 0 , $count ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testBulkFlipOrphansBuildsUpdateAqlWithOrphanedReason() :void
    {
        $command = $this->commandWithMockedGetDocuments() ;

        $sessionsModel = $this->makeDocumentsMock() ;
        $sessionsModel->collection = 'sessions' ;
        $this->setProtected( $command , 'sessionsModel' , $sessionsModel ) ;

        $capturedQuery = '' ;
        $capturedBinds = [] ;

        $command->method( 'getDocuments' )->willReturnCallback
        (
            function( string $query , array $binds ) use ( &$capturedQuery , &$capturedBinds ) :array
            {
                $capturedQuery = $query ;
                $capturedBinds = $binds ;
                return [ 2 ] ;
            }
        ) ;

        $count = $this->invokePrivate( $command , 'bulkFlipOrphans' , [ [ 'k1' , 'k2' ] ] ) ;

        $this->assertSame( 2 , $count ) ;
        $this->assertStringContainsString( 'UPDATE s WITH'           , $capturedQuery ) ;
        $this->assertStringContainsString( 's._key IN @keys'         , $capturedQuery ) ;
        $this->assertStringContainsString( 's.active == true'        , $capturedQuery ) ;
        $this->assertStringContainsString( 'active           : false', $capturedQuery ) ;
        $this->assertSame( 'sessions'                   , $capturedBinds[ '@sessions' ] ) ;
        $this->assertSame( [ 'k1' , 'k2' ]              , $capturedBinds[ 'keys'      ] ) ;
        $this->assertSame( SessionRevocationReason::ORPHANED , $capturedBinds[ 'reason' ] ) ;
        $this->assertArrayHasKey( 'revokedAt' , $capturedBinds ) ;
    }

    /**
     * The base removes a session at `expiresAt` : a closed one that kept it would disappear with the reason of its closing.
     *
     * @throws ReflectionException
     */
    public function testBulkFlipOrphansEmptiesTheDateOfExpiration() :void
    {
        $command = $this->commandWithMockedGetDocuments() ;

        $sessionsModel = $this->makeDocumentsMock() ;
        $sessionsModel->collection = 'sessions' ;
        $this->setProtected( $command , 'sessionsModel' , $sessionsModel ) ;

        $asked = '' ;

        $command->method( 'getDocuments' )->willReturnCallback( function( string $query ) use ( &$asked ) :array
        {
            $asked = $query ;
            return [ 1 ] ;
        }) ;

        $this->invokePrivate( $command , 'bulkFlipOrphans' , [ [ 'k1' ] ] ) ;

        $this->assertMatchesRegularExpression( '/UPDATE s WITH \{[^}]*\bexpiresAt\s*:\s*null\b[^}]*\}/' , $asked ) ;
    }

    // =========================================================================
    // classifyRowsWithoutSid — M2M vs user-bound split
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testClassifyRowsWithoutSidSplitsByPresenceOfUserId() :void
    {
        $command = $this->commandWithoutKernel() ;

        $rows =
        [
            [ 'userId' => 'user-1' ] ,
            [ 'userId' => null     ] ,
            [ 'userId' => ''       ] ,
            [ 'userId' => 'user-2' ] ,
            [ 'userId' => null     ] ,
        ] ;

        $result = $this->invokePrivate( $command , 'classifyRowsWithoutSid' , [ $rows ] ) ;

        $this->assertSame( 2 , $result[ 'user' ] ) ;
        $this->assertSame( 3 , $result[ 'm2m'  ] ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testClassifyRowsWithoutSidReturnsZerosOnEmpty() :void
    {
        $command = $this->commandWithoutKernel() ;

        $result = $this->invokePrivate( $command , 'classifyRowsWithoutSid' , [ [] ] ) ;

        $this->assertSame( 0 , $result[ 'user' ] ) ;
        $this->assertSame( 0 , $result[ 'm2m'  ] ) ;
    }

    // =========================================================================
    // resolveScope — validator
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testResolveScopeAcceptsFullAndArangoOnly() :void
    {
        $command = $this->commandWithoutKernel() ;

        $this->assertSame
        (
            AuthSessionsReconcileCommand::SCOPE_FULL ,
            $this->invokePrivate( $command , 'resolveScope' , [ $this->inputWithScope( null ) ] )
        ) ;

        $this->assertSame
        (
            AuthSessionsReconcileCommand::SCOPE_ARANGO_ONLY ,
            $this->invokePrivate( $command , 'resolveScope' , [ $this->inputWithScope( AuthSessionsReconcileCommand::SCOPE_ARANGO_ONLY ) ] )
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testResolveScopeReturnsNullOnUnknownValue() :void
    {
        $command = $this->commandWithoutKernel() ;

        $this->assertNull
        (
            $this->invokePrivate( $command , 'resolveScope' , [ $this->inputWithScope( 'bogus' ) ] )
        ) ;
    }
}
