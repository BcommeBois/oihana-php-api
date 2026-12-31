<?php

namespace tests\oihana\api\controllers\auth\traits;

use RuntimeException;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use oihana\api\controllers\auth\traits\AccountReservationTrait;
use oihana\middleware\idempotency\IdempotencyRecord;
use oihana\middleware\idempotency\IdempotencyStore;
use oihana\middleware\idempotency\InMemoryIdempotencyStore;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\middlewares\RecordingLogger;

/**
 * Bare consumer of AccountReservationTrait.
 */
class AccountReservationFixture
{
    public function __construct( mixed $store = null , public ?LoggerInterface $logger = null )
    {
        $this->initializeAccountReservations( [ self::ACCOUNT_RESERVATIONS => $store ] , ControllerContainer::create() ) ;
    }

    use AccountReservationTrait ;

    /**
     * Runs the work on the account, or answers `busy`.
     */
    public function run( string $userKey , callable $work ) :mixed
    {
        return $this->whileAccountReserved( $userKey , $work , static fn() :string => 'busy' ) ;
    }
}

/**
 * One request at a time runs on an account : the second one is refused, the claim is given
 * back whatever happens, and it lapses by itself. The keys are fictional.
 */
#[CoversTrait( AccountReservationTrait::class )]
final class AccountReservationTraitTest extends TestCase
{
    private const string KEY = AccountReservationFixture::RESERVATION_PREFIX . 'alice' ;

    public function testTheWorkRunsAndTheClaimIsGivenBack() :void
    {
        $store   = new InMemoryIdempotencyStore() ;
        $fixture = new AccountReservationFixture( $store ) ;

        $held = $fixture->run( 'alice' , static fn() :bool => $store->find( self::KEY ) !== null ) ;

        $this->assertTrue( $held , 'the account is claimed while the work runs' ) ;
        $this->assertNull( $store->find( self::KEY ) , 'the claim is given back' ) ;
    }

    public function testASecondRequestOnTheSameAccountIsRefused() :void
    {
        $store  = new InMemoryIdempotencyStore() ;
        $first  = new AccountReservationFixture( $store ) ;
        $second = new AccountReservationFixture( $store ) ;

        $this->assertSame( 'busy' , $first->run( 'alice' , static fn() :mixed => $second->run( 'alice' , static fn() :string => 'done' ) ) ) ;
        $this->assertSame( 'done' , $second->run( 'alice' , static fn() :string => 'done' ) , 'the account is free again' ) ;
    }

    public function testTheRefusedRequestLeavesTheClaimOfTheFirstOne() :void
    {
        $store  = new InMemoryIdempotencyStore() ;
        $first  = new AccountReservationFixture( $store ) ;
        $second = new AccountReservationFixture( $store ) ;

        $first->run( 'alice' , function() use ( $second ) :void
        {
            $this->assertSame( 'busy' , $second->run( 'alice' , static fn() :string => 'done' ) ) ;
            $this->assertSame( 'busy' , $second->run( 'alice' , static fn() :string => 'done' ) ) ;
        }) ;
    }

    public function testAnotherAccountIsNotRefused() :void
    {
        $store  = new InMemoryIdempotencyStore() ;
        $first  = new AccountReservationFixture( $store ) ;
        $second = new AccountReservationFixture( $store ) ;

        $this->assertSame( 'done' , $first->run( 'alice' , static fn() :mixed => $second->run( 'bob' , static fn() :string => 'done' ) ) ) ;
    }

    public function testTheClaimIsGivenBackWhenTheWorkFails() :void
    {
        $store   = new InMemoryIdempotencyStore() ;
        $fixture = new AccountReservationFixture( $store ) ;

        try
        {
            $fixture->run( 'alice' , static fn() :mixed => throw new RuntimeException( 'no answer' ) ) ;
            $this->fail( 'the failure of the work travels' ) ;
        }
        catch( RuntimeException $e )
        {
            $this->assertSame( 'no answer' , $e->getMessage() ) ;
        }

        $this->assertNull( $store->find( self::KEY ) ) ;
    }

    /**
     * A work longer than the lease : another request claimed the account meanwhile, and its claim is left.
     */
    public function testAClaimThatLapsedIsNotTakenFromTheNextRequest() :void
    {
        $now     = 1_000_000 ;
        $store   = new InMemoryIdempotencyStore( static function() use ( &$now ) :int { return $now ; } ) ;
        $fixture = new AccountReservationFixture( $store ) ;

        $fixture->run( 'alice' , function() use ( &$now , $store ) :void
        {
            $now += AccountReservationFixture::RESERVATION_LEASE ;
            $this->assertNull( $store->begin( self::KEY , 'another request' , 60 ) ) ;
        }) ;

        $this->assertSame( 'another request' , $store->find( self::KEY )?->fingerprint ) ;
    }

    public function testAClaimThatCannotBeGivenBackDoesNotLoseTheAnswer() :void
    {
        $store = $this->createStub( IdempotencyStore::class ) ;
        $store->method( 'begin' )->willReturn( null ) ;
        $store->method( 'find' )->willThrowException( new RuntimeException( 'database down' ) ) ;

        $logger = new RecordingLogger() ;

        $this->assertSame( 'done' , new AccountReservationFixture( $store , $logger )->run( 'alice' , static fn() :string => 'done' ) ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertStringContainsString( 'database down' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    public function testAnAccountHeldElsewhereIsBusy() :void
    {
        $store = $this->createMock( IdempotencyStore::class ) ;
        $store->expects( $this->once() )->method( 'begin' )
              ->with( self::KEY , $this->isString() , AccountReservationFixture::RESERVATION_LEASE )
              ->willReturn( new IdempotencyRecord( 'another request' ) ) ;
        $store->expects( $this->never() )->method( 'release' ) ;

        $this->assertSame( 'busy' , new AccountReservationFixture( $store )->run( 'alice' , static fn() :string => 'done' ) ) ;
    }

    public function testWithoutAStoreTheWorkRunsWithoutAClaim() :void
    {
        $this->assertSame( 'done' , new AccountReservationFixture()->run( 'alice' , static fn() :string => 'done' ) ) ;
    }
}
