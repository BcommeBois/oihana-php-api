<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaShareEventField ;
use oihana\api\medias\enums\MediaShareEventType ;
use oihana\api\medias\MediaShareEvents ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

#[CoversClass( MediaShareEvents::class )]
final class MediaShareEventsTest extends TestCase
{
    private const int DAY = 86400 ;

    private const int NOW = 1_798_963_200 ; // 2027-01-03T08:00:00Z

    private MediaShareEventsModel $model ;

    private int $now = self::NOW ;

    protected function setUp() :void
    {
        $this->model = new MediaShareEventsModel() ;
    }

    private function events( int $keepDays = 365 , int $ipDays = 180 ) :MediaShareEvents
    {
        return new MediaShareEvents( $this->model , $keepDays , $ipDays , fn() :int => $this->now ) ;
    }

    /**
     * @param list<string> $ancestors
     */
    private static function folder( string $key , array $ancestors ) :object
    {
        return (object) [ '_key' => $key , 'catalogue' => 'contracts' , 'ancestors' => $ancestors ] ;
    }

    private static function link( string $key , string $type = 'folder' ) :object
    {
        return (object) [ '_key' => $key , 'additionalType' => $type , 'password' => 'hash' , 'email' => 'notary@example.org' ] ;
    }

    /**
     * @param list<string> $ancestors
     */
    private static function media( string $key , array $ancestors ) :object
    {
        return (object) [ '_key' => $key , 'catalogue' => 'contracts' , 'ancestors' => $ancestors , 'name' => 'lease.pdf' ] ;
    }

    /**
     * A line kept.
     *
     * @return array<string, mixed>
     */
    private function line( string $key ) :array
    {
        return $this->model->lines[ $key ] ?? [] ;
    }

    /**
     * The kinds of the lines read, in their order.
     *
     * @param array{0: list<object>, 1: int} $read
     *
     * @return list<string>
     */
    private static function kinds( array $read ) :array
    {
        return array_map( static fn( object $line ) :string => is_string( $kind = get_object_vars( $line )[ Schema::ADDITIONAL_TYPE ] ?? null ) ? $kind : '' , $read[ 0 ] ) ;
    }

    public function testALineAboutAFolderHoldsItsPathAndItselfAndNoSecret() :void
    {
        $this->assertTrue( $this->events( keepDays : 2 , ipDays : 1 )->write( MediaShareEventType::LINK_OPENED , self::link( '4100' ) , self::folder( '200' , [ '100' ] ) , ip : '203.0.113.7' ) ) ;

        $this->assertSame
        (
            [
                Schema::_KEY                   => '7300' ,
                Schema::AT_TYPE                => 'Action' ,
                Schema::ADDITIONAL_TYPE        => 'linkOpened' ,
                Schema::START_TIME             => '2027-01-03T08:00:00Z' ,
                MediaShareEventField::CATALOGUE => 'contracts' ,
                MediaShareEventField::LINK      => '4100' ,
                MediaShareEventField::FOLDER    => '200' ,
                MediaShareEventField::MEDIA     => null ,
                MediaShareEventField::ANCESTORS => [ '100' , '200' ] ,
                MediaShareEventField::IP        => '203.0.113.7' ,
                MediaShareEvents::PURGE_AT      => '2027-01-05T08:00:00Z' ,
            ] ,
            $this->line( '7300' )
        ) ;

        $this->assertStringNotContainsString( 'notary' , (string) json_encode( $this->model->lines ) ) ;
        $this->assertStringNotContainsString( 'hash'   , (string) json_encode( $this->model->lines ) ) ;
    }

    public function testALineAboutAMediaTakesItsOwnFolder() :void
    {
        $events = $this->events() ;

        $events->write( MediaShareEventType::FILE_DOWNLOADED , self::link( '4100' ) , self::folder( '200' , [ '100' ] ) , self::media( '100046' , [ '100' , '200' , '210' ] ) , null , [ MediaShareEventField::BYTES => 482113 ] ) ;
        $events->write( MediaShareEventType::LINK_OPENED , self::link( '4200' , 'media' ) , self::media( '100042' , [ '100' , '200' ] ) ) ;

        $inFolder = $this->line( '7300' ) ;
        $byItself = $this->line( '7301' ) ;

        $this->assertSame( [ '210' , '100046' , [ '100' , '200' , '210' ] , 482113 ] , [ $inFolder[ 'folder' ] , $inFolder[ 'media' ] , $inFolder[ 'ancestors' ] , $inFolder[ 'bytes' ] ] ) ;
        $this->assertSame( [ '200' , '100042' , [ '100' , '200' ] , null ] , [ $byItself[ 'folder' ] , $byItself[ 'media' ] , $byItself[ 'ancestors' ] , $byItself[ 'ip' ] ] ) ;
    }

    public function testAJournalThatCannotBeWrittenStopsNothing() :void
    {
        $this->model->broken = true ;

        $this->assertFalse( $this->events()->write( MediaShareEventType::CODE_SENT , self::link( '4100' ) , self::folder( '200' , [] ) ) ) ;
        $this->assertFalse( $this->events()->writeOf( MediaShareEventType::FILE_READ , '73006' , self::media( '100042' , [ '200' ] ) ) ) ;
    }

    public function testALineAboutAUserHoldsTheUserInPlaceOfALink() :void
    {
        $this->assertTrue( $this->events( keepDays : 2 , ipDays : 1 )->writeOf( MediaShareEventType::FILE_READ , '73006' , self::media( '100046' , [ '100' , '200' ] ) , '192.0.2.8' , [ MediaShareEventField::BYTES => 482113 ] ) ) ;

        $this->assertSame
        (
            [
                Schema::_KEY                    => '7300' ,
                Schema::AT_TYPE                 => 'Action' ,
                Schema::ADDITIONAL_TYPE         => 'fileRead' ,
                Schema::START_TIME              => '2027-01-03T08:00:00Z' ,
                MediaShareEventField::CATALOGUE => 'contracts' ,
                MediaShareEventField::USER      => '73006' ,
                MediaShareEventField::FOLDER    => '200' ,
                MediaShareEventField::MEDIA     => '100046' ,
                MediaShareEventField::ANCESTORS => [ '100' , '200' ] ,
                MediaShareEventField::IP        => '192.0.2.8' ,
                MediaShareEventField::BYTES     => 482113 ,
                MediaShareEvents::PURGE_AT      => '2027-01-05T08:00:00Z' ,
            ] ,
            $this->line( '7300' )
        ) ;
    }

    public function testTheJournalOfAShareIsWhatItsRecipientDidUnderItAndAFolderLeavesOutTheCaller() :void
    {
        $events = $this->events() ;

        $events->writeOf( 'fileRead'   , '73006' , self::media( '100046' , [ '100' , '200' ] ) ) ;
        $events->writeOf( 'linkSigned' , '73006' , self::media( '100047' , [ '100' , '230' ] ) ) ;
        $events->writeOf( 'fileRead'   , '73005' , self::media( '100046' , [ '100' , '200' ] ) ) ;
        $events->write( 'linkOpened' , self::link( '4100' ) , self::folder( '200' , [ '100' ] ) ) ;

        $this->assertSame( [ 'linkSigned' , 'fileRead' ] , self::kinds( $events->ofShare( '73006' , '100' ) ) ) ;
        $this->assertSame( [ 'fileRead' ] , self::kinds( $events->ofShare( '73006' , '200' ) ) ) ;
        $this->assertSame( [ 'fileRead' ] , self::kinds( $events->ofShare( '73006' , '100046' ) ) , 'a media shared' ) ;
        $this->assertSame( 0 , $events->ofShare( '73007' , '100' )[ 1 ] ) ;

        $this->assertSame( 4 , $events->ofFolder( '100' )[ 1 ] ) ;
        $this->assertSame( [ 'linkOpened' , 'linkSigned' , 'fileRead' ] , self::kinds( $events->ofFolder( '100' , except : '73005' ) ) , 'the lines of a link stay' ) ;
    }

    public function testTheDaysAreOneAtLeastAndTheAddressDoesNotOutliveTheLine() :void
    {
        foreach ( [ [ 0 , 1 ] , [ 1 , 0 ] , [ 30 , 31 ] ] as [ $keep , $ip ] )
        {
            try
            {
                $this->events( $keep , $ip ) ;
                $this->fail( sprintf( '%d and %d days are refused.' , $keep , $ip ) ) ;
            }
            catch ( InvalidArgumentException )
            {
                $this->addToAssertionCount( 1 ) ;
            }
        }

        $this->assertSame( [ 365 , 180 ] , [ $this->events()->keepDays , $this->events()->ipDays ] ) ;
    }

    public function testTheJournalOfALinkComesTheMostRecentFirstByKindAndMoment() :void
    {
        $events = $this->events() ;

        foreach ( [ 'linkOpened' , 'passwordRefused' , 'fileDownloaded' , 'linkOpened' ] as $i => $kind )
        {
            $this->now = self::NOW + $i * self::DAY ;
            $events->write( $kind , self::link( '4100' ) , self::folder( '200' , [ '100' ] ) ) ;
        }

        $events->write( 'linkOpened' , self::link( '4900' ) , self::folder( '200' , [ '100' ] ) ) ;

        $this->assertSame( [ [ 'linkOpened' , 'fileDownloaded' , 'passwordRefused' , 'linkOpened' ] , 4 ] , [ self::kinds( $all = $events->ofLink( '4100' ) ) , $all[ 1 ] ] ) ;
        $this->assertSame( [ 'linkOpened' , 'linkOpened' ] , self::kinds( $events->ofLink( '4100' , [ 'linkOpened' ] ) ) ) ;
        $this->assertSame( [ 'fileDownloaded' , 'passwordRefused' ] , self::kinds( $events->ofLink( '4100' , since : '2027-01-04T08:00:00Z' , until : '2027-01-06T08:00:00Z' ) ) ) ;

        $page = $events->ofLink( '4100' , limit : 2 , offset : 1 ) ;

        $this->assertSame( [ [ 'fileDownloaded' , 'passwordRefused' ] , 4 ] , [ self::kinds( $page ) , $page[ 1 ] ] ) ;
    }

    public function testTheJournalOfAFolderHoldsTheFoldersItHolds() :void
    {
        $events = $this->events() ;

        $events->write( 'linkOpened' , self::link( '4100' ) , self::folder( '200' , [ '100' ] ) ) ;
        $events->write( 'fileDownloaded' , self::link( '4100' ) , self::folder( '200' , [ '100' ] ) , self::media( '100046' , [ '100' , '200' , '210' ] ) ) ;
        $events->write( 'linkOpened' , self::link( '4300' ) , self::folder( '230' , [ '100' ] ) ) ;

        $this->assertSame( 3 , $events->ofFolder( '100' )[ 1 ] ) ;
        $this->assertSame( 2 , $events->ofFolder( '200' )[ 1 ] ) ;
        $this->assertSame( [ 'fileDownloaded' ] , self::kinds( $events->ofFolder( '210' ) ) ) ;
        $this->assertSame( 0 , $events->ofFolder( '999' )[ 1 ] ) ;
    }

    public function testTheAddressesOlderThanTheirDaysAreErasedAndTheLinesStay() :void
    {
        $events = $this->events( 365 , 180 ) ;

        foreach ( [ 200 , 181 , 179 , 10 ] as $age )
        {
            $this->now = self::NOW - $age * self::DAY ;
            $events->write( 'linkOpened' , self::link( '4100' ) , self::folder( '200' , [] ) , ip : '203.0.113.7' ) ;
        }

        $this->now = self::NOW - 300 * self::DAY ;
        $events->write( 'linkOpened' , self::link( '4100' ) , self::folder( '200' , [] ) ) ;

        $this->now = self::NOW ;

        $this->assertSame( 2 , $events->aged() ) ;
        $this->assertSame( 2 , $events->forget() ) ;
        $this->assertSame( [ null , null , '203.0.113.7' , '203.0.113.7' , null ] , array_column( array_values( $this->model->lines ) , MediaShareEventField::IP ) ) ;
        $this->assertSame( [ 0 , 0 , 5 ] , [ $events->aged() , $events->forget() , count( $this->model->lines ) ] ) ;
    }

    public function testTheAddressesAreErasedByBatches() :void
    {
        $events = $this->events() ;

        $this->now = self::NOW - 200 * self::DAY ;

        for ( $i = 0 ; $i < MediaShareEvents::BATCH + 3 ; $i++ )
        {
            $events->write( 'linkOpened' , self::link( '4100' ) , self::folder( '200' , [] ) , ip : '203.0.113.7' ) ;
        }

        $this->now = self::NOW ;

        $this->assertSame( [ MediaShareEvents::BATCH + 3 , 2 , 0 ] , [ $events->forget() , $this->model->updates , $events->aged() ] ) ;
    }

    public function testWhatAReaderDecidedOfAFileSentStays() :void
    {
        $model  = new MediaShareEventsModel() ;
        $events = new MediaShareEvents( $model ) ;
        $folder = self::folder( '200' , [ '100' ] ) ;

        $events->write( 'depositAdmitted' , self::link( '4100' ) , $folder , self::media( '100046' , [ '100' , '200' ] ) , fields : [ 'deposit' => 'abc' , 'user' => '73005' ] ) ;
        $events->writeOf( 'fileRead' , '73005' , self::media( '100046' , [ '100' , '200' ] ) ) ;

        $this->assertSame( [ 'depositAdmitted' ] , self::kinds( $events->ofFolder( '200' , except : '73005' ) ) , 'their own readings alone are left out' ) ;
        $this->assertSame( [ 'fileRead' ] , self::kinds( $events->ofShare( '73005' , '200' ) ) , 'a share tells what was read' ) ;
    }
}
