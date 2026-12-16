<?php

namespace tests\oihana\api\idempotency ;

use RuntimeException ;
use stdClass ;

use oihana\api\idempotency\ArangoIdempotencyStore ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\ConflictException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\middleware\enums\IdempotencyField ;
use oihana\middleware\idempotency\IdempotencyRecord ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\MockObject\MockObject ;
use PHPUnit\Framework\TestCase ;

#[CoversClass( ArangoIdempotencyStore::class )]
#[AllowMockObjectsWithoutExpectations]
class ArangoIdempotencyStoreTest extends TestCase
{
    private const int NOW = 1_000_000 ;

    /**
     * @return Documents&MockObject
     */
    private function newModel() :Documents
    {
        $model = $this->getMockBuilder( Documents::class )
                      ->disableOriginalConstructor()
                      ->onlyMethods( [ 'delete' , 'get' , 'getFirstResult' , 'insert' , 'replace' ] )
                      ->getMock() ;

        $model->collection = 'idempotency' ;
        $model->initializeQueryID( 'idempotency' ) ;

        return $model ;
    }

    private function newStore( Documents $model ) :ArangoIdempotencyStore
    {
        return new ArangoIdempotencyStore( $model , fn() :int => self::NOW ) ;
    }

    private function uniqueViolation() :ArangoException
    {
        return ArangoException::fromResponse( 409 , [ 'errorNum' => ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED , 'errorMessage' => 'unique constraint violated' ] ) ;
    }

    private function stored( int $expires , ?int $status = null ) :stdClass
    {
        return (object)
        [
            Schema::_KEY                  => 'idempotency:k' ,
            IdempotencyField::FINGERPRINT => 'held' ,
            IdempotencyField::LOCKED_UNTIL => $status === null ? $expires : 0 ,
            IdempotencyField::STATUS      => $status ,
            IdempotencyField::HEADERS     => (object) [ 'Location' => [ '/appointments/42' ] ] ,
            IdempotencyField::BODY        => $status === null ? null : '{"id":42}' ,
            Schema::EXPIRES               => $expires ,
        ] ;
    }

    public function testBeginClaimsAFreeKey() :void
    {
        $model = $this->newModel() ;

        $model->expects( $this->once() )
              ->method( 'insert' )
              ->with( $this->callback( function( array $init ) :bool
              {
                  $doc = $init[ Arango::DOC ] ;
                  return $doc[ Schema::_KEY ] === 'idempotency:k'
                      && $doc[ IdempotencyField::FINGERPRINT ] === 'fp'
                      && $doc[ IdempotencyField::LOCKED_UNTIL ] === self::NOW + 120
                      && $doc[ Schema::EXPIRES ] === self::NOW + 120
                      && $doc[ IdempotencyField::STATUS ] === null ;
              } ) )
              ->willReturn( new stdClass() ) ;

        $model->expects( $this->never() )->method( 'get' ) ;

        $this->assertNull( $this->newStore( $model )->begin( 'idempotency:k' , 'fp' , 120 ) ) ;
    }

    public function testBeginReturnsAHeldRecord() :void
    {
        $model = $this->newModel() ;

        $model->method( 'insert' )->willThrowException( $this->uniqueViolation() ) ;
        $model->method( 'get' )->willReturn( $this->stored( self::NOW + 3600 , 201 ) ) ;

        $held = $this->newStore( $model )->begin( 'idempotency:k' , 'fp' , 120 ) ;

        $this->assertSame( 'held' , $held?->fingerprint ) ;
        $this->assertSame( 201 , $held?->status ) ;
        $this->assertSame( [ 'Location' => [ '/appointments/42' ] ] , $held?->headers ) ;
    }

    public function testBeginRaisesAnyOtherArangoFailure() :void
    {
        $model = $this->newModel() ;

        $model->method( 'insert' )->willThrowException( ArangoException::fromResponse( 500 , [ 'errorNum' => 4 , 'errorMessage' => 'server down' ] ) ) ;
        $model->expects( $this->never() )->method( 'get' ) ;

        $this->expectException( ArangoException::class ) ;

        $this->newStore( $model )->begin( 'idempotency:k' , 'fp' , 120 ) ;
    }

    public function testBeginTakesOverALapsedClaimWithAConditionalReplace() :void
    {
        $model = $this->newModel() ;

        $model->expects( $this->once() )->method( 'insert' )->willThrowException( $this->uniqueViolation() ) ;
        $model->method( 'get' )->willReturn( $this->stored( self::NOW ) ) ;

        $model->expects( $this->once() )
              ->method( 'getFirstResult' )
              ->with
              (
                  $this->logicalAnd( $this->stringContains( 'FILTER' ) , $this->stringContains( 'REPLACE' ) , $this->stringContains( '<=' ) ) ,
                  $this->callback( fn( array $binds ) :bool => in_array( self::NOW , $binds , true ) && in_array( 'idempotency:k' , $binds , true ) ) ,
              )
              ->willReturn( 'idempotency:k' ) ;

        $this->assertNull( $this->newStore( $model )->begin( 'idempotency:k' , 'fp' , 120 ) ) ;
    }

    public function testALostTakeoverReadsTheWinnersClaim() :void
    {
        $model = $this->newModel() ;

        $model->method( 'insert' )->willThrowException( $this->uniqueViolation() ) ;
        $model->method( 'get' )->willReturn( $this->stored( self::NOW ) , $this->stored( self::NOW + 120 ) ) ;
        $model->method( 'getFirstResult' )->willReturn( null ) ;

        $held = $this->newStore( $model )->begin( 'idempotency:k' , 'fp' , 120 ) ;

        $this->assertSame( self::NOW + 120 , $held?->lockedUntil ) ;
    }

    public function testAWriteWriteConflictIsALostTakeover() :void
    {
        $model = $this->newModel() ;

        $model->method( 'insert' )->willThrowException( $this->uniqueViolation() ) ;
        $model->method( 'get' )->willReturn( $this->stored( self::NOW ) , $this->stored( self::NOW + 120 ) ) ;
        $model->method( 'getFirstResult' )->willThrowException( new ConflictException() ) ;

        $this->assertNotNull( $this->newStore( $model )->begin( 'idempotency:k' , 'fp' , 120 ) ) ;
    }

    public function testAClaimRemovedBetweenInsertAndReadIsInsertedAgain() :void
    {
        $model = $this->newModel() ;

        $model->expects( $this->exactly( 2 ) )
              ->method( 'insert' )
              ->willReturnCallback( function() :stdClass
              {
                  static $calls = 0 ;
                  if ( $calls++ === 0 )
                  {
                      throw $this->uniqueViolation() ;
                  }
                  return new stdClass() ;
              } ) ;

        $model->method( 'get' )->willReturn( null ) ;

        $this->assertNull( $this->newStore( $model )->begin( 'idempotency:k' , 'fp' , 120 ) ) ;
    }

    public function testBeginThrowsWhenTheKeyCanNeitherBeClaimedNorRead() :void
    {
        $model = $this->newModel() ;

        $model->method( 'insert' )->willThrowException( $this->uniqueViolation() ) ;
        $model->method( 'get' )->willReturn( null ) ;

        $this->expectException( RuntimeException::class ) ;

        $this->newStore( $model )->begin( 'idempotency:k' , 'fp' , 120 ) ;
    }

    public function testCompleteReplacesTheClaimWithTheResponse() :void
    {
        $model  = $this->newModel() ;
        $record = new IdempotencyRecord( 'fp' , status : 201 , body : '{"id":42}' ) ;

        $model->expects( $this->once() )
              ->method( 'replace' )
              ->with( $this->callback( fn( array $init ) :bool => $init[ Arango::VALUE ] === 'idempotency:k'
                                                                && $init[ Arango::DOC ][ IdempotencyField::STATUS ] === 201
                                                                && $init[ Arango::DOC ][ Schema::EXPIRES ] === self::NOW + 604800 ) )
              ->willReturn( new stdClass() ) ;

        $model->expects( $this->never() )->method( 'insert' ) ;

        $this->newStore( $model )->complete( 'idempotency:k' , $record , 604800 ) ;
    }

    public function testCompleteInsertsWhenTheClaimWasSweptAway() :void
    {
        $model = $this->newModel() ;

        $model->method( 'replace' )->willReturn( null ) ;
        $model->expects( $this->once() )->method( 'insert' )->willReturn( new stdClass() ) ;

        $this->newStore( $model )->complete( 'idempotency:k' , new IdempotencyRecord( 'fp' , status : 201 ) , 60 ) ;
    }

    public function testCompleteThrowsWhenTheKeyWasClaimedAgainMeanwhile() :void
    {
        $model = $this->newModel() ;

        $model->method( 'replace' )->willReturn( null ) ;
        $model->method( 'insert' )->willThrowException( $this->uniqueViolation() ) ;

        $this->expectException( RuntimeException::class ) ;

        $this->newStore( $model )->complete( 'idempotency:k' , new IdempotencyRecord( 'fp' , status : 201 ) , 60 ) ;
    }

    public function testFindReadsALiveRecord() :void
    {
        $model = $this->newModel() ;
        $model->method( 'get' )->willReturn( $this->stored( self::NOW + 1 , 201 ) ) ;

        $this->assertSame( 201 , $this->newStore( $model )->find( 'idempotency:k' )?->status ) ;
    }

    public function testFindReadsAnExpiredRecordAsAbsent() :void
    {
        $model = $this->newModel() ;
        $model->method( 'get' )->willReturn( $this->stored( self::NOW , 201 ) ) ;

        $this->assertNull( $this->newStore( $model )->find( 'idempotency:k' ) ) ;
    }

    public function testFindReadsAnAbsentKey() :void
    {
        $model = $this->newModel() ;
        $model->method( 'get' )->willReturn( null ) ;

        $this->assertNull( $this->newStore( $model )->find( 'idempotency:k' ) ) ;
    }

    public function testReleaseDeletesTheKey() :void
    {
        $model = $this->newModel() ;

        $model->expects( $this->once() )->method( 'delete' )->with( [ Arango::VALUE => 'idempotency:k' ] ) ;

        $this->newStore( $model )->release( 'idempotency:k' ) ;
    }

    public function testTheDefaultClockIsTheSystemTime() :void
    {
        $model = $this->newModel() ;
        $model->method( 'get' )->willReturn( $this->stored( time() + 60 , 201 ) ) ;

        $this->assertNotNull( new ArangoIdempotencyStore( $model )->find( 'idempotency:k' ) ) ;
    }
}
