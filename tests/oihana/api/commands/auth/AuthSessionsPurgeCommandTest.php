<?php

namespace tests\oihana\api\commands\auth ;

use oihana\api\commands\auth\AuthSessionsPurgeCommand;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionException;
use ReflectionMethod;

/**
 * Tests for {@see AuthSessionsPurgeCommand}, focused on the helpers
 * driving the GDPR purge : eligibility count and the AQL bulk REMOVE
 * query shape (with and without the `LIMIT @batchSize` clause).
 *
 * Like {@see AuthSessionsRevokeAllCommandTest}, the dry-run / apply
 * branching and the invariant check live inside `execute()` whose
 * smoke is performed against a real Arango. The unit suite covers the
 * AQL surface that would otherwise drift silently when the bind
 * shape changes.
 */
#[CoversClass( AuthSessionsPurgeCommand::class )]
#[AllowMockObjectsWithoutExpectations]
class AuthSessionsPurgeCommandTest extends TestCase
{
    /**
     * Returns a partial mock that bypasses the Kernel constructor and
     * overrides `getDocuments` so the AQL queries built by the
     * private helpers are captured without hitting a real database.
     */
    private function commandWithMockedGetDocuments() :MockObject&AuthSessionsPurgeCommand
    {
        return $this->getMockBuilder( AuthSessionsPurgeCommand::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'getDocuments' ] )
            ->getMock() ;
    }

    /**
     * @throws ReflectionException
     */
    private function invokePrivate( AuthSessionsPurgeCommand $command , string $method , array $args = [] ) :mixed
    {
        return new ReflectionMethod( $command , $method )->invokeArgs( $command , $args ) ;
    }

    private function setProtected( AuthSessionsPurgeCommand $command , string $property , mixed $value ) :void
    {
        $reflection = new ReflectionClass( $command ) ;
        $prop       = $reflection->getProperty( $property ) ;
        $prop->setValue( $command , $value ) ;
    }

    // =========================================================================
    // countEligibleSessions
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testCountEligibleSessionsReturnsTotalReturnedByAql() :void
    {
        $command = $this->commandWithMockedGetDocuments() ;
        $command->method( 'getDocuments' )->willReturn( [ 42 ] ) ;

        $count = $this->invokePrivate( $command , 'countEligibleSessions' , [ 'sessions' , 365 ] ) ;

        $this->assertSame( 42 , $count ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testCountEligibleSessionsReturnsZeroWhenAqlIsEmpty() :void
    {
        $command = $this->commandWithMockedGetDocuments() ;
        $command->method( 'getDocuments' )->willReturn( [] ) ;

        $count = $this->invokePrivate( $command , 'countEligibleSessions' , [ 'sessions' , 365 ] ) ;

        $this->assertSame( 0 , $count ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testCountEligibleSessionsBindsCollectionAndDays() :void
    {
        $command       = $this->commandWithMockedGetDocuments() ;
        $capturedQuery = '' ;
        $capturedBinds = [] ;

        $command->method( 'getDocuments' )->willReturnCallback
        (
            function( string $query , array $binds ) use ( &$capturedQuery , &$capturedBinds ) :array
            {
                $capturedQuery = $query ;
                $capturedBinds = $binds ;
                return [ 0 ] ;
            }
        ) ;

        $this->invokePrivate( $command , 'countEligibleSessions' , [ 'sessions' , 90 ] ) ;

        $this->assertStringContainsString( 'COLLECT WITH COUNT INTO total' , $capturedQuery ) ;
        $this->assertSame( 'sessions' , $capturedBinds[ '@collection' ] ) ;
        $this->assertSame( 90         , $capturedBinds[ 'days'        ] ) ;
    }

    // =========================================================================
    // purgeEligibleSessions
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testPurgeEligibleSessionsReturnsRemovedRowCount() :void
    {
        $command = $this->commandWithMockedGetDocuments() ;
        $command->method( 'getDocuments' )->willReturn(
        [
            (object) [ '_key' => 's1' ] ,
            (object) [ '_key' => 's2' ] ,
            (object) [ '_key' => 's3' ] ,
        ]) ;

        $removed = $this->invokePrivate( $command , 'purgeEligibleSessions' , [ 'sessions' , 365 , 0 ] ) ;

        $this->assertSame( 3 , $removed ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testPurgeEligibleSessionsOmitsLimitClauseWhenBatchSizeIsZero() :void
    {
        $command       = $this->commandWithMockedGetDocuments() ;
        $capturedQuery = '' ;
        $capturedBinds = [] ;

        $command->method( 'getDocuments' )->willReturnCallback
        (
            function( string $query , array $binds ) use ( &$capturedQuery , &$capturedBinds ) :array
            {
                $capturedQuery = $query ;
                $capturedBinds = $binds ;
                return [] ;
            }
        ) ;

        $this->invokePrivate( $command , 'purgeEligibleSessions' , [ 'sessions' , 365 , 0 ] ) ;

        $this->assertStringContainsString( 'REMOVE s IN @@collection' , $capturedQuery ) ;
        $this->assertStringContainsString( 'RETURN OLD'               , $capturedQuery ) ;
        $this->assertStringNotContainsString( 'LIMIT' , $capturedQuery ) ;
        $this->assertArrayNotHasKey( 'batchSize' , $capturedBinds ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testPurgeEligibleSessionsIncludesLimitClauseWhenBatchSizeProvided() :void
    {
        $command       = $this->commandWithMockedGetDocuments() ;
        $capturedQuery = '' ;
        $capturedBinds = [] ;

        $command->method( 'getDocuments' )->willReturnCallback
        (
            function( string $query , array $binds ) use ( &$capturedQuery , &$capturedBinds ) :array
            {
                $capturedQuery = $query ;
                $capturedBinds = $binds ;
                return [] ;
            }
        ) ;

        $this->invokePrivate( $command , 'purgeEligibleSessions' , [ 'sessions' , 365 , 250 ] ) ;

        $this->assertStringContainsString( 'LIMIT @batchSize' , $capturedQuery ) ;
        $this->assertSame( 250 , $capturedBinds[ 'batchSize' ] ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testPurgeEligibleSessionsBindsCollectionAndDays() :void
    {
        $command       = $this->commandWithMockedGetDocuments() ;
        $capturedBinds = [] ;

        $command->method( 'getDocuments' )->willReturnCallback
        (
            function( string $query , array $binds ) use ( &$capturedBinds ) :array
            {
                $capturedBinds = $binds ;
                return [] ;
            }
        ) ;

        $this->invokePrivate( $command , 'purgeEligibleSessions' , [ 'sessions_test' , 730 , 0 ] ) ;

        $this->assertSame( 'sessions_test' , $capturedBinds[ '@collection' ] ) ;
        $this->assertSame( 730             , $capturedBinds[ 'days'        ] ) ;
    }

    // =========================================================================
    // Hydration from $init keys
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testPropsAreSetFromReflectionOnPartialMock() :void
    {
        $command = $this->commandWithMockedGetDocuments() ;
        $this->setProtected( $command , 'anonymizeAfter' , 30 ) ;
        $this->setProtected( $command , 'purgeAfter'     , 400 ) ;

        $this->assertSame( 30  , $command->anonymizeAfter ) ;
        $this->assertSame( 400 , $command->purgeAfter ) ;
    }
}
