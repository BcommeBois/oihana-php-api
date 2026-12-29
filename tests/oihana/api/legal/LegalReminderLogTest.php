<?php

namespace tests\oihana\api\legal ;

use DateTimeImmutable ;

use oihana\api\legal\LegalReminderLog ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\models\Documents ;
use oihana\models\notices\AfterDelete ;
use oihana\signals\Signal ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\constants\LegalReminderStatus ;

/**
 * The last reminder of each person, and how long it keeps another one from being sent.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalReminderLog::class )]
final class LegalReminderLogTest extends TestCase
{
    protected function setUp() :void
    {
        $this->reminders = new LegalModel() ;
        $this->log       = new LegalReminderLog( $this->reminders , clock : fn() => new DateTimeImmutable( $this->now ) ) ;
    }

    /**
     * The log.
     */
    private LegalReminderLog $log ;

    /**
     * The current date.
     */
    private string $now = '2030-01-12T10:30:00+01:00' ;

    /**
     * The reminders, in memory.
     */
    private LegalModel $reminders ;

    // =========================================================================
    // Who may be reminded
    // =========================================================================

    public function testAFirstReminderIsClaimed() :void
    {
        $this->assertSame( '2030-01-12T09:30:00Z' , $this->log->claim( '4242' , '42' ) ) ;
        $this->assertTrue( $this->reminders->options->exclusive ) ;

        $row = $this->reminders->rows[ '4242' ] ;

        $this->assertSame( [ '42' , 'pending' , '2030-01-12T09:30:00Z' ] , [ $row[ 'agent' ] , $row[ 'actionStatus' ] , $row[ 'startTime' ] ] ) ;
        $this->assertNull( $this->log->claim( '4242' , '43' ) ) ;
        $this->assertSame( '42' , $this->reminders->rows[ '4242' ][ 'agent' ] ) ;
    }

    /**
     * What counts, and until when : a mail that left for seven days, one that is about to leave for an hour, one that failed never.
     */
    #[DataProvider( 'delays' )]
    public function testHowLongAReminderCounts( string $status , string $date , bool $recent ) :void
    {
        $this->reminder( $status , $date ) ;

        $this->assertSame( $recent , $this->log->isRecent( (object) $this->reminders->rows[ '4242' ] ) ) ;
        $this->assertSame( $recent , $this->log->claim( '4242' , '43' ) === null ) ;
        $this->assertSame( $recent ? '42' : '43' , $this->reminders->rows[ '4242' ][ 'agent' ] ) ;
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function delays() :array
    {
        return
        [
            'it left a moment ago'         => [ LegalReminderStatus::SENT    , '2030-01-12T09:29:59Z' , true  ] ,
            'a second before seven days'   => [ LegalReminderStatus::SENT    , '2030-01-05T09:30:01Z' , true  ] ,
            'seven days'                   => [ LegalReminderStatus::SENT    , '2030-01-05T09:30:00Z' , false ] ,
            'it is about to leave'         => [ LegalReminderStatus::PENDING , '2030-01-12T08:30:01Z' , true  ] ,
            'it has been for an hour'      => [ LegalReminderStatus::PENDING , '2030-01-12T08:30:00Z' , false ] ,
            'it did not leave'             => [ LegalReminderStatus::FAILED  , '2030-01-12T09:29:59Z' , false ] ,
        ] ;
    }

    public function testNoReminderIsNotRecent() :void
    {
        $this->assertFalse( $this->log->isRecent( null ) ) ;
    }

    public function testTheNumberOfDaysIsTheOneOfTheApplication() :void
    {
        $this->reminder( LegalReminderStatus::SENT , '2030-01-10T09:30:00Z' ) ;

        $log = new LegalReminderLog( $this->reminders , 2 , clock : fn() => new DateTimeImmutable( $this->now ) ) ;

        $this->assertNotNull( $log->claim( '4242' , '43' ) ) ;
    }

    public function testTheClockOfTheSystemIsReadByDefault() :void
    {
        $this->reminder( LegalReminderStatus::SENT , new DateTimeImmutable( '-1 day' )->format( DATE_ATOM ) ) ;

        $this->assertNull( new LegalReminderLog( $this->reminders )->claim( '4242' , '43' ) ) ;
    }

    /**
     * 🔑 Two requests at the same moment : one of them sends the mail, whether the person was reminded before or not.
     */
    public function testTwoRequestsAtOnceClaimOneReminder() :void
    {
        foreach( [ false , true ] as $before )
        {
            $this->reminders->rows = [] ;

            if( $before )
            {
                $this->reminder( LegalReminderStatus::SENT , '2030-01-01T00:00:00Z' ) ;
            }

            $other = null ;

            $this->reminders->before = function() use ( &$other ) :void { $other = $this->log->claim( '4242' , '43' ) ; } ;

            $this->assertNull( $this->log->claim( '4242' , '42' ) ) ;
            $this->assertNotNull( $other ) ;
            $this->assertSame( '43' , $this->reminders->rows[ '4242' ][ 'agent' ] ) ;
            $this->assertTrue( $this->reminders->options->exclusive ) ;
        }
    }

    public function testABaseThatFailsIsNotSilent() :void
    {
        $this->reminders->error = ErrorCode::ARANGO_CONFLICT ;

        $this->expectException( ArangoException::class ) ;

        $this->log->claim( '4242' , '42' ) ;
    }

    // =========================================================================
    // What became of it
    // =========================================================================

    public function testWhatBecameOfAReminderIsKept() :void
    {
        $claim = $this->log->claim( '4242' , '42' ) ;

        $this->log->mark( '4242' , $claim , LegalReminderStatus::SENT , [ 'personal-data-2' , 'terms-1' ] ) ;

        $row = $this->reminders->rows[ '4242' ] ;

        $this->assertSame( LegalReminderStatus::SENT , $row[ 'actionStatus' ] ) ;
        $this->assertSame( [ 'personal-data-2' , 'terms-1' ] , $row[ 'object' ] ) ;
        $this->assertSame( [ '42' , $claim ] , [ $row[ 'agent' ] , $row[ 'startTime' ] ] ) ;
    }

    /**
     * The next reminder does not name the texts of the last one.
     */
    public function testANewReminderTakesThePlaceOfTheLastOne() :void
    {
        $this->reminder( LegalReminderStatus::SENT , '2030-01-01T00:00:00Z' , [ 'object' => [ 'terms-1' ] ] ) ;

        $this->log->claim( '4242' , '43' ) ;

        $this->assertCount( 1 , $this->reminders->rows ) ;
        $this->assertNull( $this->reminders->rows[ '4242' ][ 'object' ] ) ;
    }

    /**
     * A server that was slow comes back once another reminder left : it does not write over it.
     */
    public function testALateMarkChangesNothing() :void
    {
        $claim = $this->log->claim( '4242' , '42' ) ;

        $this->now = '2030-01-12T12:00:00Z' ;

        $second = $this->log->claim( '4242' , '43' ) ;

        $this->log->mark( '4242' , $claim , LegalReminderStatus::FAILED ) ;
        $this->assertSame( LegalReminderStatus::PENDING , $this->reminders->rows[ '4242' ][ 'actionStatus' ] ) ;

        $this->log->mark( '4242' , $second , LegalReminderStatus::SENT   ) ;
        $this->log->mark( '4242' , $second , LegalReminderStatus::FAILED ) ;
        $this->assertSame( LegalReminderStatus::SENT , $this->reminders->rows[ '4242' ][ 'actionStatus' ] ) ;
    }

    public function testTheRemindersOfSomePersonsAreRead() :void
    {
        $this->reminder( LegalReminderStatus::SENT    , '2030-01-01T00:00:00Z' , key : '1' ) ;
        $this->reminder( LegalReminderStatus::PENDING , '2030-01-12T09:00:00Z' , key : '2' ) ;
        $this->reminder( LegalReminderStatus::PENDING , '2030-01-12T07:00:00Z' , key : '3' ) ; // the server stopped
        $this->reminder( LegalReminderStatus::SENT    , '2030-01-01T00:00:00Z' , key : '4' ) ;

        $found = $this->log->of( [ '1' , '2' , '3' , '9' ] ) ;

        $this->assertSame( [ 1 => 'sent' , 2 => 'pending' , 3 => 'failed' ] , array_map( static fn( object $reminder ) :string => $reminder->actionStatus , $found ) ) ;
        $this->assertSame( [ '_key' , 'actionStatus' , 'startTime' ] , array_keys( (array) $found[ '1' ] ) ) ; // who asked is not told
        $this->assertSame( [] , $this->log->of( [] ) ) ;
    }

    // =========================================================================
    // An account that is removed
    // =========================================================================

    public function testAReminderGoesWithItsAccount() :void
    {
        $logger = $this->createMock( LoggerInterface::class ) ;
        $users  = $this->users() ;

        $logger->expects( $this->never() )->method( 'error' ) ; // a notice without a key is not a failure

        foreach( [ '1' , '2' , '3' , '4' ] as $key )
        {
            $this->reminder( LegalReminderStatus::SENT , '2030-01-01T00:00:00Z' , key : $key ) ;
        }

        $log = new LegalReminderLog( $this->reminders , logger : $logger ) ;

        $this->assertSame( $log , $log->register( $users ) ) ;

        $users->afterDelete->emit( new AfterDelete( data : (object) [ '_key' => '1' ] , target : $users ) ) ;
        $users->afterDelete->emit( new AfterDelete( data : [ (object) [ '_key' => '2' ] , (object) [] , (object) [ '_key' => '' ] , null , (object) [ '_key' => '3' ] ] , target : $users ) ) ;

        $this->assertSame( [ 4 ] , array_keys( $this->reminders->rows ) ) ;
    }

    public function testAReminderThatCannotBeRemovedIsTold() :void
    {
        $logger = $this->createMock( LoggerInterface::class ) ;
        $users  = $this->users() ;

        $logger->expects( $this->once() )->method( 'error' )->with( $this->stringContains( 'the user 1, who was removed' ) ) ;

        $this->reminders->conflict = true ;

        new LegalReminderLog( $this->reminders , logger : $logger )->register( $users ) ;

        $users->afterDelete->emit( new AfterDelete( data : (object) [ '_key' => '1' ] , target : $users ) ) ;
    }

    /**
     * Keeps a reminder that the account 42 asked for.
     *
     * @param array<string, mixed> $more
     */
    private function reminder( string $status , string $date , array $more = [] , string $key = '4242' ) :void
    {
        $this->reminders->rows[ $key ] = [ '_key' => $key , 'agent' => '42' , 'actionStatus' => $status , 'startTime' => $date , ...$more ] ;
    }

    /**
     * Returns the accounts, that tell when one is removed.
     */
    private function users() :Documents
    {
        $users = new LegalModel() ;

        $users->afterDelete = new Signal() ;

        return $users ;
    }
}
