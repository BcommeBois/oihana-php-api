<?php

namespace tests\oihana\api\legal ;

use DateTimeImmutable ;
use RuntimeException ;

use oihana\api\enums\ApiReason ;
use oihana\api\exceptions\LegalRefusedException ;
use oihana\api\init\AfterResponse ;
use oihana\api\legal\LegalAgreements ;
use oihana\api\legal\LegalReader ;
use oihana\api\legal\LegalRecipients ;
use oihana\api\legal\LegalReminderLog ;
use oihana\api\legal\LegalReminderMailer ;
use oihana\api\legal\LegalReminders ;
use oihana\api\legal\LegalReminding ;
use oihana\arango\models\Edges ;
use oihana\exceptions\http\Error404 ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LoggerInterface ;

use xyz\oihana\schema\constants\LegalStrategy ;

/**
 * Reminding the persons a text waits for. On January 12th, two texts are in force : `personal-data`, for everybody, and `terms`, for
 * the role 7, that the account 1 holds.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
#[CoversClass( LegalReminders::class )]
#[CoversClass( LegalReminding::class )]
final class LegalRemindersTest extends TestCase
{
    protected function setUp() :void
    {
        $this->agreements = new LegalModel() ;
        $this->documents  = new LegalModel() ;
        $this->mailbox    = new LegalMailbox() ;
        $this->reminders  = new LegalModel() ;
        $this->users      = new LegalPersonsModel( 'users' ) ;
        $this->versions   = new LegalModel() ;

        $this->text( 'personal-data' , 'Vos données' ) ;
        $this->text( 'terms' , 'Règles' , [ 'roles' => [ '7' ] ] ) ;

        $this->users->rows =
        [
            $this->person( '1' , 'ada'   ) ,
            $this->person( '2' , 'alan'  ) ,
            $this->person( '3' , 'grace' , [ 'activated' => false ] ) ,
        ] ;
    }

    /**
     * What people answered, in memory.
     */
    private LegalModel $agreements ;

    /**
     * The texts, in memory.
     */
    private LegalModel $documents ;

    /**
     * What leaves.
     */
    private LegalMailbox $mailbox ;

    /**
     * The current date.
     */
    private string $now = '2030-01-12T09:30:00Z' ;

    /**
     * The last reminder of each person, in memory.
     */
    private LegalModel $reminders ;

    /**
     * The accounts.
     */
    private LegalPersonsModel $users ;

    /**
     * The versions of the texts, in memory.
     */
    private LegalModel $versions ;

    // =========================================================================
    // Who receives a mail
    // =========================================================================

    /**
     * 🔑 One asks for a text, and the mail names every text that waits.
     */
    public function testAPersonReceivesOneMailForEveryText() :void
    {
        $reminding = $this->service()->remind( 'personal-data' , [ '1' , '1' ] , '42' ) ;

        $this->assertSame( [ '1' ] , $reminding->sending ) ;
        $this->assertSame( []      , $reminding->skipped ) ;
        $this->assertCount( 1 , $this->mailbox->mails ) ;
        $this->assertSame( 'ada@example.org' , $this->mailbox->mails[ 0 ][ 'to' ] ) ;
        $this->assertSame( [ 'Vos données' , 'Règles' ] , array_column( $this->mailbox->mails[ 0 ][ 'variables' ][ 'documents' ] , 'title' ) ) ;

        $row = $this->reminders->rows[ '1' ] ;

        $this->assertSame( [ '42' , 'sent' , [ 'personal-data-1' , 'terms-1' ] ] , [ $row[ 'agent' ] , $row[ 'actionStatus' ] , $row[ 'object' ] ] ) ;
        $this->assertStringNotContainsString( 'example.org' , json_encode( $row ) ) ; // no address is kept
    }

    /**
     * Who is left out keeps nobody else from their mail.
     */
    public function testWhoIsNotRemindedIsToldWithTheReason() :void
    {
        $this->answer( '2' , 'personal-data' ) ;

        $reminding = $this->service()->remind( 'personal-data' , [ '9' , '2' , '3' , '1' ] , '42' ) ;

        $this->assertSame( [ '1' ] , $reminding->sending ) ;
        $this->assertSame
        (
            [
                [ '_key' => '9' , 'reason' => 'not_waiting'   ] ,
                [ '_key' => '2' , 'reason' => 'not_waiting'   ] ,
                [ '_key' => '3' , 'reason' => 'not_activated' ] ,
            ] ,
            $reminding->skipped
        ) ;
        $this->assertSame( [ 1 ] , array_keys( $this->reminders->rows ) ) ;
    }

    /**
     * The story of a week : a second text does not make a second mail.
     */
    public function testAPersonIsRemindedOnceAWeek() :void
    {
        $service = $this->service() ;
        $recent  = [ [ '_key' => '1' , 'reason' => 'reminded_recently' ] ] ;

        $service->remind( 'personal-data' , [ '1' ] , '42' ) ;

        $this->now = '2030-01-19T09:29:59Z' ;

        $this->assertSame( $recent , $service->remind( 'terms' , [ '1' ] , '43' )->skipped ) ;

        $this->now = '2030-01-19T09:30:00Z' ;

        $this->assertSame( [ '1' ] , $service->remind( 'terms' , [ '1' ] , '43' )->sending ) ;
        $this->assertCount( 2 , $this->mailbox->mails ) ;
    }

    /**
     * Somebody else asked for it between the moment the persons were read and the one the reminder is claimed.
     */
    public function testAReminderClaimedMeanwhileIsNotSentTwice() :void
    {
        $this->reminders->before = fn() => $this->service()->remind( 'personal-data' , [ '1' ] , '43' ) ;

        $reminding = $this->service()->remind( 'personal-data' , [ '1' ] , '42' ) ;

        $this->assertSame( [ [ '_key' => '1' , 'reason' => 'reminded_recently' ] ] , $reminding->skipped ) ;
        $this->assertCount( 1 , $this->mailbox->mails ) ;
        $this->assertSame( '43' , $this->reminders->rows[ '1' ][ 'agent' ] ) ;
    }

    public function testARetiredTextRemindsNobody() :void
    {
        $this->documents->rows[ 'personal-data' ][ 'retiredAt' ] = '2030-01-10T00:00:00Z' ;

        try
        {
            $this->service()->remind( 'personal-data' , [ '1' ] , '42' ) ;

            $this->fail( 'It was sent.' ) ;
        }
        catch( LegalRefusedException $exception )
        {
            $this->assertSame( ApiReason::LEGAL_DOCUMENT_RETIRED , $exception->reason ) ;
            $this->assertSame( [] , $this->reminders->rows ) ;
        }
    }

    public function testAnUnknownTextIsNotFound() :void
    {
        $this->expectException( Error404::class ) ;

        $this->service()->remind( 'cookies' , [ '1' ] , '42' ) ;
    }

    // =========================================================================
    // A mail that does not leave
    // =========================================================================

    /**
     * The next one receives theirs, and the person may be reminded again at once.
     */
    public function testAMailThatFailsDoesNotCount() :void
    {
        $logger = $this->createMock( LoggerInterface::class ) ;

        $logger->expects( $this->once() )->method( 'warning' )->with( $this->logicalAnd
        (
            $this->stringContains( 'the user 1 did not leave' ) ,
            $this->logicalNot( $this->stringContains( 'ada@example.org' ) )
        )) ;

        $this->mailbox->onSend = static fn( string $to ) => $to === 'ada@example.org' ? throw new RuntimeException( 'No ' . $to ) : null ;

        $this->assertSame( [ '1' , '2' ] , $this->service( logger : $logger )->remind( 'personal-data' , [ '1' , '2' ] , '42' )->sending ) ;

        $this->assertSame( [ 'alan@example.org' ] , array_column( $this->mailbox->mails , 'to' ) ) ;
        $this->assertSame( [ 'failed' , 'sent' ] , array_column( $this->reminders->rows , 'actionStatus' ) ) ;

        $this->mailbox->onSend = null ;

        $this->assertSame( [ '1' ] , $this->service()->remind( 'personal-data' , [ '1' ] , '42' )->sending ) ;
        $this->assertSame( 'sent' , $this->reminders->rows[ '1' ][ 'actionStatus' ] ) ;
    }

    /**
     * The mails leave after the response : what the person did meanwhile is looked at.
     */
    public function testTheMailsLeaveAfterTheResponse() :void
    {
        $after   = new AfterResponse( release : static fn() => null ) ;
        $service = $this->service( $after ) ;

        $this->assertSame( [ '1' , '2' ] , $service->remind( 'personal-data' , [ '1' , '2' ] , '42' )->sending ) ;
        $this->assertSame( [] , $this->mailbox->mails ) ;
        $this->assertSame( [ 'pending' , 'pending' ] , array_column( $this->reminders->rows , 'actionStatus' ) ) ;

        $this->answer( '2' , 'personal-data' ) ; // nothing waits for them any more

        $after->run() ;

        $this->assertSame( [ 'ada@example.org' ] , array_column( $this->mailbox->mails , 'to' ) ) ;
        $this->assertSame( [ 1 ] , array_keys( $this->reminders->rows ) ) ;
    }

    public function testAnAccountDisabledMeanwhileReceivesNothing() :void
    {
        $after = new AfterResponse( release : static fn() => null ) ;

        $this->service( $after )->remind( 'personal-data' , [ '1' , '2' ] , '42' ) ;

        $this->users->rows = [ $this->person( '1' , 'ada' , [ 'status' => 'disabled' ] ) ] ; // and the other one is removed

        $after->run() ;

        $this->assertSame( [] , $this->mailbox->mails   ) ;
        $this->assertSame( [] , $this->reminders->rows ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Keeps that a person read the first version of a text.
     */
    private function answer( string $userKey , string $name ) :void
    {
        $this->agreements->rows[ $name . '-1_' . $userKey ] =
        [
            '_key' => $name . '-1_' . $userKey , 'agent' => $userKey , 'document' => $name , 'version' => 1 , 'startTime' => '2030-01-10T00:00:00Z' ,
        ] ;
    }

    /**
     * Returns an account.
     *
     * @param array<string, mixed> $more
     */
    private function person( string $key , string $name , array $more = [] ) :object
    {
        return (object) [ '_key' => $key , 'givenName' => $name , 'email' => $name . '@example.org' , 'status' => 'active' , 'activated' => true , ...$more ] ;
    }

    /**
     * Returns the service.
     */
    private function service( ?AfterResponse $after = null , ?LoggerInterface $logger = null ) :LegalReminders
    {
        $clock = fn() :DateTimeImmutable => new DateTimeImmutable( $this->now ) ;
        $bonds = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'list' ])->getStub() ;

        $bonds->collection = 'user_has_roles' ;
        $bonds->to         = new LegalPersonsModel( 'roles' ) ;
        $bonds->method( 'list' )->willReturnCallback( static fn( array $init ) :array => in_array( 'users/1' , $init[ 'binds' ] , true ) ? [ (object) [ '_to' => 'roles/7' ] ] : [] ) ;

        $reader     = new LegalReader( $this->documents , $this->versions , 'fr' , $clock ) ;
        $agreements = new LegalAgreements( $this->agreements , $reader , null , $clock ) ;
        $log        = new LegalReminderLog( $this->reminders , clock : $clock ) ;
        $recipients = new LegalRecipients( $this->users , $bonds , $this->agreements , $reader , $log ) ;
        $mailer     = new LegalReminderMailer( $this->mailbox , 'https://app.example.org' ) ;

        return new LegalReminders( $this->users , $reader , $recipients , $agreements , $log , $mailer , 'fr' , $after , $logger ) ;
    }

    /**
     * Adds a text, whose first version is in force since January 5th.
     *
     * @param array<string, mixed> $more
     */
    private function text( string $name , string $title , array $more = [] ) :void
    {
        $this->documents->rows[ $name ] = [ '_key' => $name , 'name' => $name , 'alternateName' => [ 'fr' => $title ] , ...$more ] ;

        $this->versions->rows[ $name . '-1' ] =
        [
            '_key' => $name . '-1' , 'isPartOf' => $name , 'version' => 1 , 'strategy' => LegalStrategy::REMINDER , 'inLanguage' => [ 'fr' ] ,
            'datePublished' => '2030-01-05T00:00:00Z' , 'validFrom' => '2030-01-05T00:00:00Z' ,
        ] ;
    }
}
