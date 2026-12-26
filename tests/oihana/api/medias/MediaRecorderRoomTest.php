<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\enums\Config ;
use oihana\api\medias\MediaHistory ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\MediaRoomAlerter ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\enums\Arango ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * The way in keeps room : a catalogue within its `maxTotalBytes`, its trash included ; a storage above the
 * `minFreeBytes` of the media library.
 */
#[CoversClass( MediaRecorder::class )]
final class MediaRecorderRoomTest extends TestCase
{
    private string $directory ;

    private MediaRecordsModel $model ;

    private RoomStorage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'oihana-media-room-' . bin2hex( random_bytes( 4 ) ) ;

        mkdir( $this->directory . '/storage' , 0777 , true ) ;

        $this->model   = new MediaRecordsModel() ;
        $this->storage = new RoomStorage( new DiskStorage( $this->directory . '/storage' ) , free : 1_000_000 , total : 2_000_000 ) ;
    }

    protected function tearDown() :void
    {
        if ( is_dir( $this->directory ) )
        {
            deleteDirectory( $this->directory ) ;
        }
    }

    /**
     * The way in, with one catalogue of notes that has room for 100 bytes in all, 60 for one file.
     */
    private function recorder( ?int $minFreeBytes = null , string $duplicates = MediaDuplicates::ALLOW , ?int $maxTotalBytes = 100 , ?MediaRoomAlerter $alerter = null ) :MediaRecorder
    {
        return new MediaRecorder
        (
            new Catalogues
            ([
                new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 60 , duplicates : $duplicates , maxTotalBytes : $maxTotalBytes ) ,
            ]) ,
            new Storages( [ 'disk' => $this->storage ] , minFreeBytes : $minFreeBytes === null ? [] : [ 'disk' => $minFreeBytes ] ) ,
            $this->model ,
            alerter : $alerter
        ) ;
    }

    /**
     * The one that tells the team of a refusal, by a mailer of the test.
     */
    private static function alerter( MediaRoomMailer $mailer ) :MediaRoomAlerter
    {
        return new MediaRoomAlerter
        (
            new MediaHistory( new MediaHistoryModel() ) ,
            $mailer ,
            alerts : [ Config::ENABLED => true , Config::ENVIRONMENT => 'test' , Config::EMAILS => [ 'team@example.com' ] ] ,
            sender : [ Config::FROM => 'api@example.com' ]
        ) ;
    }

    /**
     * A text file of the test, of a given size.
     */
    private function note( int $size , string $letter = 'a' ) :string
    {
        $file = $this->directory . '/' . bin2hex( random_bytes( 4 ) ) . '.txt' ;
        file_put_contents( $file , str_repeat( $letter , $size ) ) ;

        return $file ;
    }

    /**
     * Runs the way in, and returns the reason it refuses the file.
     */
    private function reason( MediaRecorder $recorder , string $file ) :string
    {
        try
        {
            $recorder->record( 'notes' , $file , MediaProvenance::UPLOADED ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            return $exception->reason ;
        }

        $this->fail( 'The file entered.' ) ;
    }

    /**
     * Runs the check of the way in, and returns the reason it refuses the file.
     */
    private function checked( MediaRecorder $recorder , string $file , int $entering = 0 , int $stored = 0 ) :string
    {
        try
        {
            $recorder->check( 'notes' , $file , entering : $entering , stored : $stored ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            return $exception->reason ;
        }

        $this->fail( 'The check lets the file in.' ) ;
    }

    public function testAFileEntersWhileTheCatalogueHasRoom() :void
    {
        $recorder = $this->recorder() ;

        $recorder->record( 'notes' , $this->note( 60 , 'a' ) , MediaProvenance::UPLOADED ) ;
        $recorder->record( 'notes' , $this->note( 40 , 'b' ) , MediaProvenance::UPLOADED ) ;

        $this->assertCount( 2 , $this->model->records , 'exactly the room of the catalogue' ) ;
    }

    public function testAFileThatWouldPassTheRoomOfItsCatalogueIsRefused() :void
    {
        $recorder = $this->recorder() ;

        $recorder->record( 'notes' , $this->note( 60 , 'a' ) , MediaProvenance::UPLOADED ) ;

        $file = $this->note( 41 , 'b' ) ;

        $this->assertSame( MediaRejection::CATALOGUE_FULL , $this->reason( $recorder , $file ) ) ;
        $this->assertCount( 1 , $this->model->records ) ;
        $this->assertFalse( $this->storage->has( hash_file( 'sha256' , $file ) ?: '' ) , 'nothing is stored' ) ;
    }

    public function testTheCheckCountsTheFilesThatEnterBefore() :void
    {
        $recorder = $this->recorder() ;

        $recorder->record( 'notes' , $this->note( 30 , 'a' ) , MediaProvenance::UPLOADED ) ;

        $this->assertSame( 40 , $recorder->check( 'notes' , $this->note( 40 , 'b' ) , entering : 30 )->size , 'exactly the room of the catalogue' ) ;
        $this->assertSame( MediaRejection::CATALOGUE_FULL , $this->checked( $recorder , $this->note( 41 , 'c' ) , 30 ) ) ;

        $kept     = $this->note( 50 , 'd' ) ;
        $recorder = $this->recorder( 999_900 , maxTotalBytes : null ) ;

        $this->assertSame( 50 , $recorder->check( 'notes' , $kept , stored : 50 )->size , 'exactly the room of the storage' ) ;
        $this->assertSame( MediaRejection::STORAGE_FULL , $this->checked( $recorder , $this->note( 51 , 'e' ) , stored : 50 ) ) ;

        $this->storage->put( hash_file( 'sha256' , $kept ) ?: '' , $kept ) ;

        $this->assertSame( 50 , $recorder->check( 'notes' , $kept , stored : 5000 )->size , 'a file the storage holds takes no more room' ) ;
    }

    public function testTheCheckTellsTheTeamNothing() :void
    {
        $mailer  = new MediaRoomMailer() ;
        $alerter = self::alerter( $mailer ) ;

        $this->assertSame( MediaRejection::CATALOGUE_FULL , $this->checked( $this->recorder( alerter : $alerter ) , $this->note( 60 ) , 60 ) ) ;
        $this->assertSame( MediaRejection::STORAGE_FULL   , $this->checked( $this->recorder( 999_990 , maxTotalBytes : null , alerter : $alerter ) , $this->note( 60 ) ) ) ;
        $this->assertSame( [] , $mailer->subjects ) ;
    }

    public function testTheTrashTakesRoomUntilThePurge() :void
    {
        $recorder = $this->recorder() ;

        $recorder->record( 'notes' , $this->note( 60 , 'a' ) , MediaProvenance::UPLOADED ) ;

        $this->model->records[ 0 ][ MediaProp::TRASHED ] = '2027-01-12T09:30:00Z' ;

        $this->assertSame( MediaRejection::CATALOGUE_FULL , $this->reason( $recorder , $this->note( 41 , 'b' ) ) ) ;
    }

    public function testTheRoomIsTheSumOfTheSizesOfTheCatalogue() :void
    {
        $this->recorder()->record( 'notes' , $this->note( 30 ) , MediaProvenance::UPLOADED ) ;

        $collect = array_values( array_filter( $this->model->lists , fn( array $init ) :bool => array_key_exists( Arango::COLLECT , $init ) ) ) ;

        $this->assertCount( 1 , $collect ) ;
        $this->assertSame( [ 'aggregate' => [ MediaRecorder::BYTES => 'SUM(doc.' . Schema::CONTENT_SIZE . ')' ] ] , $collect[ 0 ][ Arango::COLLECT ] ) ;
        $this->assertSame( [ MediaRecorder::BIND_CATALOGUE => 'notes' ] , $collect[ 0 ][ Arango::BINDS ] ) ;
    }

    public function testAReusedFileTakesNoRoom() :void
    {
        $recorder = $this->recorder( duplicates : MediaDuplicates::REUSE ) ;
        $reused   = false ;

        $first = $recorder->record( 'notes' , $this->note( 60 , 'a' ) , MediaProvenance::UPLOADED ) ;
        $again = $recorder->record( 'notes' , $this->note( 60 , 'a' ) , MediaProvenance::UPLOADED , reused : $reused ) ;

        $this->assertTrue( $reused ) ;
        $this->assertEquals( $first , $again ) ;
    }

    public function testACatalogueWithoutRoomSaysNothingOfIt() :void
    {
        $recorder = $this->recorder( maxTotalBytes : null ) ;

        $recorder->record( 'notes' , $this->note( 60 , 'a' ) , MediaProvenance::UPLOADED ) ;
        $recorder->record( 'notes' , $this->note( 60 , 'b' ) , MediaProvenance::UPLOADED ) ;

        $this->assertCount( 2 , $this->model->records ) ;
        $this->assertSame( [] , array_filter( $this->model->lists , fn( array $init ) :bool => array_key_exists( Arango::COLLECT , $init ) ) , 'no sum asked' ) ;
    }

    public function testAFileThatWouldLeaveTheStorageTooLittleRoomIsRefused() :void
    {
        $this->storage->free = 1_000 ;

        $recorder = $this->recorder( minFreeBytes : 960 , maxTotalBytes : null ) ;

        $recorder->record( 'notes' , $this->note( 40 , 'a' ) , MediaProvenance::UPLOADED ) ;

        $this->assertSame( MediaRejection::STORAGE_FULL , $this->reason( $recorder , $this->note( 41 , 'b' ) ) ) ;
        $this->assertCount( 1 , $this->model->records ) ;
    }

    public function testARefusalForWantOfRoomIsToldToTheAlerter() :void
    {
        $mailer  = new MediaRoomMailer() ;
        $alerter = self::alerter( $mailer ) ;

        $recorder = $this->recorder( minFreeBytes : 960 , maxTotalBytes : 60 , alerter : $alerter ) ;

        $this->storage->free = 970 ;

        $this->assertSame( MediaRejection::STORAGE_FULL , $this->reason( $recorder , $this->note( 15 , 'b' ) ) ) ;

        $this->storage->free = 1_000_000 ;

        $recorder->record( 'notes' , $this->note( 40 , 'a' ) , MediaProvenance::UPLOADED ) ;

        $this->assertSame( MediaRejection::CATALOGUE_FULL , $this->reason( $recorder , $this->note( 21 , 'c' ) ) ) ;

        $this->assertSame
        (
            [
                '[TEST] Médiathèque : le stockage « disk » refuse les fichiers : 970 B libres' ,
                '[TEST] Médiathèque : le catalogue « notes » est plein : envoi refusé' ,
            ] ,
            $mailer->subjects
        ) ;
    }

    public function testAFileTheStorageAlreadyHoldsTakesNoRoomOnIt() :void
    {
        $recorder = $this->recorder( minFreeBytes : 960 , maxTotalBytes : null ) ;

        $recorder->record( 'notes' , $this->note( 50 , 'a' ) , MediaProvenance::UPLOADED ) ;

        $this->storage->free = 1_000 ;

        $recorder->record( 'notes' , $this->note( 50 , 'a' ) , MediaProvenance::UPLOADED ) ;

        $this->assertCount( 2 , $this->model->records , 'the same content : a second record, no second copy' ) ;
    }

    public function testAStorageThatCannotTellItsRoomIsNotGuarded() :void
    {
        $this->storage->free = null ;

        $this->recorder( minFreeBytes : PHP_INT_MAX , maxTotalBytes : null )->record( 'notes' , $this->note( 10 ) , MediaProvenance::UPLOADED ) ;

        $this->assertCount( 1 , $this->model->records ) ;
    }

    public function testAStorageThatDoesNotMeasureItselfIsNotGuarded() :void
    {
        $recorder = new MediaRecorder
        (
            new Catalogues( [ new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 60 ) ] ) ,
            new Storages( [ 'disk' => new PlainStorage( new DiskStorage( $this->directory . '/storage' ) ) ] , minFreeBytes : [ 'disk' => PHP_INT_MAX ] ) ,
            $this->model
        ) ;

        $recorder->record( 'notes' , $this->note( 10 ) , MediaProvenance::UPLOADED ) ;

        $this->assertCount( 1 , $this->model->records ) ;
    }

    public function testTheRoomOfACatalogueHoldsItsLargestFile() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 60 , maxTotalBytes : 59 ) ;
    }
}
