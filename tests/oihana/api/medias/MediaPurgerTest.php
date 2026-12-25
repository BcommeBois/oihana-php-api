<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Arango ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;
use function oihana\files\storage\hashPath ;

/**
 * Tests of {@see MediaPurger} : the records whose time in the trash is over, and the purge of a record and its file.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaPurger::class )]
final class MediaPurgerTest extends TestCase
{
    /**
     * The date of the clock of the tests.
     */
    private const string NOW = '2027-03-01T08:00:00.000Z' ;

    /**
     * The records, in memory.
     */
    private MediaRecordsModel $model ;

    /**
     * The root of the disk storage.
     */
    private string $root ;

    protected function setUp() :void
    {
        $this->root  = sys_get_temp_dir() . '/media-purger-' . bin2hex( random_bytes( 6 ) ) ;
        $this->model = new MediaRecordsModel() ;

        mkdir( $this->root , 0700 , true ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->root ) ;
    }

    /**
     * Stores a file and writes a record that holds it.
     */
    private function hosted( string $key , string $catalogue , string $content , ?string $trashed = null , ?string $purgeDate = null ) :string
    {
        $file = $this->root . '/' . $key . '.tmp' ;

        file_put_contents( $file , $content ) ;

        $sha256 = (string) hash_file( 'sha256' , $file ) ;

        new DiskStorage( $this->root )->put( $sha256 , $file ) ;

        unlink( $file ) ;

        $this->model->records[] =
        [
            Schema::_KEY         => $key ,
            Schema::SHA256       => $sha256 ,
            MediaProp::CATALOGUE => $catalogue ,
            MediaProp::NATURE    => MediaNature::HOSTED ,
            MediaProp::STORAGE   => 'disk' ,
            MediaProp::TRASHED   => $trashed ,
            MediaProp::PURGE_DATE => $purgeDate ,
        ] ;

        return $this->root . '/' . hashPath( $sha256 ) ;
    }

    /**
     * Stores a picture and names it in the record at an index.
     */
    private function picture( int $index , string $content ) :string
    {
        $file = $this->root . '/picture.tmp' ;

        file_put_contents( $file , $content ) ;

        $sha256 = (string) hash_file( 'sha256' , $file ) ;

        new DiskStorage( $this->root )->put( $sha256 , $file ) ;

        unlink( $file ) ;

        $this->model->records[ $index ][ MediaProp::COMPANIONS ] = [ [ MediaCompanion::ROLE => MediaCompanionRole::THUMBNAIL , Schema::SHA256 => $sha256 ] ] ;

        return $this->root . '/' . hashPath( $sha256 ) ;
    }

    private function purger() :MediaPurger
    {
        return new MediaPurger
        (
            new Catalogues
            ([
                new Catalogue( 'posters'  , 'Posters'  , [ 'text/plain' ] , 1048576 ) ,
                new Catalogue( 'invoices' , 'Invoices' , [ 'text/plain' ] , 1048576 , trashDays : 3650 ) ,
            ]) ,
            new Storages( [ 'disk' => new DiskStorage( $this->root ) ] ) ,
            $this->model ,
            fn() :string => self::NOW
        ) ;
    }

    public function testAFileIsReleasedOnceNoRecordHoldsIt() :void
    {
        $path    = $this->hosted( '1' , 'posters' , 'a' ) ;
        $picture = $this->picture( 0 , 'p' ) ;
        $purger  = $this->purger() ;

        $this->assertFalse( $purger->release( 'disk' , hash( 'sha256' , 'a' ) ) , 'the file of a record' ) ;
        $this->assertFalse( $purger->release( 'disk' , hash( 'sha256' , 'p' ) ) , 'the picture of a record' ) ;
        $this->assertFileExists( $path ) ;
        $this->assertFileExists( $picture ) ;

        $this->model->records[ 0 ][ MediaProp::COMPANIONS ] = [] ;

        $this->assertFalse( $purger->release( 'elsewhere' , hash( 'sha256' , 'p' ) ) , 'a storage that is not declared' ) ;
        $this->assertTrue( $purger->release( 'disk' , hash( 'sha256' , 'p' ) ) ) ;
        $this->assertFileDoesNotExist( $picture ) ;
        $this->assertFalse( $purger->release( 'disk' , hash( 'sha256' , 'p' ) ) , 'already erased' ) ;
        $this->assertFileExists( $path ) ;
    }

    public function testTheExpiredRecordsAreThoseThrownAwayLongerThanTheirCatalogueKeepsThem() :void
    {
        $this->hosted( '1' , 'posters'  , 'a' , '2027-01-01T00:00:00.000Z' ) ; // 59 days : expired
        $this->hosted( '2' , 'posters'  , 'b' , '2027-02-20T00:00:00.000Z' ) ; // 9 days  : kept
        $this->hosted( '3' , 'posters'  , 'c' ) ;                              // out of the trash
        $this->hosted( '4' , 'invoices' , 'd' , '2027-01-01T00:00:00.000Z' ) ; // ten years for the invoices
        $this->hosted( '5' , 'archives' , 'e' , '2020-01-01T00:00:00.000Z' ) ; // an undeclared catalogue

        $expired = $this->purger()->expired() ;

        $this->assertSame( [ '1' ] , array_map( fn( object $record ) :mixed => $record->{ Schema::_KEY } ?? null , $expired ) ) ;
        $this->assertObjectHasProperty( MediaProp::STORAGE , $expired[ 0 ] ) ;
    }

    public function testTheDayWrittenDecidesWhateverTheCatalogueKeepsToday() :void
    {
        $this->hosted( '1' , 'posters'  , 'a' , '2027-02-25T00:00:00.000Z' , '2027-02-27T00:00:00Z' ) ; // 2 days written, past
        $this->hosted( '2' , 'posters'  , 'b' , '2027-01-01T00:00:00.000Z' , '2027-03-31T00:00:00Z' ) ; // 59 days, but kept until written
        $this->hosted( '3' , 'archives' , 'c' , '2027-02-01T00:00:00.000Z' , '2027-02-02T00:00:00Z' ) ; // an undeclared catalogue, its day written

        $expired = $this->purger()->expired() ;

        $this->assertSame( [ '1' , '3' ] , array_map( fn( object $record ) :mixed => $record->{ Schema::_KEY } ?? null , $expired ) ) ;
    }

    public function testTheDayWrittenIsComparedToTheClockToTheSecond() :void
    {
        $this->purger()->expired( 10 ) ;

        $this->assertSame( '2027-03-01T08:00:00Z' , ( (array) $this->model->lists[ 0 ][ Arango::BINDS ] )[ MediaPurger::BIND_NOW ] ) ;
        $this->assertSame( 10 , $this->model->lists[ 0 ][ Arango::LIMIT ] ) ;
    }

    public function testTheCutOffIsTheDayOfTheClockLessTheDaysOfTheCatalogue() :void
    {
        $this->purger()->expired( 10 ) ;

        $binds = (array) $this->model->lists[ 1 ][ Arango::BINDS ] ;

        $this->assertSame( 'posters'                  , $binds[ MediaPurger::BIND_CATALOGUE ] ) ;
        $this->assertSame( '2027-01-30T08:00:00.000Z' , $binds[ MediaPurger::BIND_CUTOFF ] ) ;
        $this->assertSame( 10                         , $this->model->lists[ 1 ][ Arango::LIMIT ] ) ;
        $this->assertSame( MediaPurger::FIELDS        , $this->model->lists[ 1 ][ Arango::QUERY_FIELDS ] ) ;
    }

    public function testAPurgeRemovesTheRecordThenItsFile() :void
    {
        $path = $this->hosted( '1' , 'posters' , 'a' , '2027-01-01T00:00:00.000Z' ) ;

        $this->assertTrue( $this->purger()->purge( (object) $this->model->records[ 0 ] ) ) ;

        $this->assertSame( [] , $this->model->records ) ;
        $this->assertFileDoesNotExist( $path ) ;
    }

    public function testAFileHeldByAnotherRecordStaysEvenInTheTrash() :void
    {
        $path = $this->hosted( '1' , 'posters'  , 'same' , '2027-01-01T00:00:00.000Z' ) ;
        $this->hosted( '2' , 'invoices' , 'same' , '2027-02-27T00:00:00.000Z' ) ;

        $this->assertFalse( $this->purger()->purge( (object) $this->model->records[ 0 ] ) ) ;

        $this->assertCount( 1 , $this->model->records ) ;
        $this->assertFileExists( $path ) ;
    }

    public function testAPurgeErasesTheFilesKeptWithTheMedia() :void
    {
        $path    = $this->hosted( '1' , 'posters' , 'a' , '2027-01-01T00:00:00.000Z' ) ;
        $picture = $this->picture( 0 , 'its first page' ) ;

        $expired = $this->purger()->expired() ;

        $this->assertTrue( $this->purger()->purge( $expired[ 0 ] ) , 'the record is the one the purge reads, with its fields' ) ;

        $this->assertFileDoesNotExist( $path    ) ;
        $this->assertFileDoesNotExist( $picture ) ;
    }

    public function testAPictureAnotherRecordHoldsStays() :void
    {
        $first  = $this->hosted( '1' , 'posters' , 'a' , '2027-01-01T00:00:00.000Z' ) ;
        $second = $this->hosted( '2' , 'posters' , 'b' ) ;

        $picture = $this->picture( 0 , 'the same page' ) ;
        $this->picture( 1 , 'the same page' ) ;

        $this->assertTrue( $this->purger()->purge( (object) $this->model->records[ 0 ] ) ) ;

        $this->assertFileDoesNotExist( $first ) ;
        $this->assertFileExists( $second  ) ;
        $this->assertFileExists( $picture ) ;
    }

    public function testAFileKeptWithAnotherMediaStays() :void
    {
        $photo = $this->hosted( '1' , 'posters' , 'a page' , '2027-01-01T00:00:00.000Z' ) ;
        $this->hosted( '2' , 'posters' , 'b' ) ;
        $this->picture( 1 , 'a page' ) ;

        $this->assertFalse( $this->purger()->purge( (object) $this->model->records[ 0 ] ) , 'the photo is the picture of the other media too' ) ;
        $this->assertFileExists( $photo ) ;
    }

    public function testAPictureGoesEvenWhenTheFileOfTheMediaStays() :void
    {
        $path = $this->hosted( '1' , 'posters'  , 'same' , '2027-01-01T00:00:00.000Z' ) ;
        $this->hosted( '2' , 'invoices' , 'same' ) ;
        $picture = $this->picture( 0 , 'chosen for the first' ) ;

        $this->assertFalse( $this->purger()->purge( (object) $this->model->records[ 0 ] ) ) ;

        $this->assertFileExists( $path ) ;
        $this->assertFileDoesNotExist( $picture ) ;
    }

    public function testARecordWhoseFileTheApiDoesNotKeepLosesOnlyItsRecord() :void
    {
        $this->model->records[] = [ Schema::_KEY => '1' , MediaProp::CATALOGUE => 'posters' , MediaProp::NATURE => MediaNature::REMOTE ] ;

        $this->assertFalse( $this->purger()->purge( (object) $this->model->records[ 0 ] ) ) ;
        $this->assertSame( [] , $this->model->records ) ;
    }

    public function testAFileTheMediaDoesNotKeepHereIsNeverErased() :void
    {
        $path = $this->hosted( '1' , 'posters' , 'a' ) ;

        $this->model->records[ 0 ][ MediaProp::NATURE ] = MediaNature::REMOTE ;

        $this->assertFalse( $this->purger()->purge( (object) $this->model->records[ 0 ] ) ) ;
        $this->assertFileExists( $path ) ;
    }

    public function testThePictureOfAMediaOfAnotherSiteGoesWithIt() :void
    {
        $this->model->records[] =
        [
            Schema::_KEY         => '1' ,
            MediaProp::CATALOGUE => 'posters' ,
            MediaProp::NATURE    => MediaNature::EMBEDDED ,
            MediaProp::STORAGE   => 'disk' ,
        ] ;

        $picture = $this->picture( 0 , 'an image of the film' ) ;

        $this->assertFalse( $this->purger()->purge( (object) $this->model->records[ 0 ] ) , 'the media had no file here' ) ;
        $this->assertSame( [] , $this->model->records ) ;
        $this->assertFileDoesNotExist( $picture ) ;
    }

    public function testARecordWithoutKeyIsLeftAlone() :void
    {
        $this->hosted( '1' , 'posters' , 'a' ) ;

        $this->assertFalse( $this->purger()->purge( (object) [ Schema::NAME => 'nothing' ] ) ) ;
        $this->assertCount( 1 , $this->model->records ) ;
    }
}
