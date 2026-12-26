<?php

namespace tests\oihana\api\medias ;

use DI\Container ;

use GuzzleHttp\Client ;
use GuzzleHttp\Handler\MockHandler ;
use GuzzleHttp\HandlerStack ;
use GuzzleHttp\Psr7\Response ;

use Imagick ;
use ImagickPixel ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\embeds\MediaEmbedReader ;
use oihana\api\medias\embeds\MediaEmbedRecorder ;
use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\embeds\Vimeo ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaExporter ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaImport ;
use oihana\api\medias\MediaImporter ;
use oihana\api\medias\MediaImportFolders ;
use oihana\api\medias\MediaImportIssue ;
use oihana\api\medias\MediaImportLinks ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResourceIdentifiers ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\MediaSubtitler ;
use oihana\api\medias\MediaThumbnailer ;
use oihana\api\medias\Storages ;
use oihana\files\storage\DiskStorage ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\MediaFolder ;
use xyz\oihana\schema\medias\MediaObject ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaImporter} : the media, the folders and the links of an archive, told first, then written ; what is there
 * already stays.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaImport::class )]
#[CoversClass( MediaImporter::class )]
#[CoversClass( MediaImportFolders::class )]
#[CoversClass( MediaImportIssue::class )]
#[CoversClass( MediaImportLinks::class )]
final class MediaImporterTest extends TestCase
{
    use MediaArchiveFixtureTrait ,
        PhotoFixtureTrait ;

    /**
     * The start of an MP4.
     */
    private const string MP4 = "\0\0\0\x18ftypmp42\0\0\0\0mp42isom" ;

    /**
     * Subtitles that can be used.
     */
    private const string VTT = "WEBVTT\n\n00:01.000 --> 00:04.000\nHello\n" ;

    /**
     * The type of the media of the catalogue, and more.
     *
     * @var array<string, mixed>
     */
    private array $rules = [] ;

    private string $directory ;

    private MediaFoldersModel $folders ;

    private MediaLinksModel $links ;

    private MediaRecordsModel $medias ;

    private MediaExporterModel $shows ;

    private MockHandler $site ;

    private DiskStorage $storage ;

    /**
     * Runs while a record is written, when it is set.
     *
     * @var callable():void|null
     */
    private $meanwhile = null ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-import-test-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/files' , 0700 , true ) ;

        $this->folders   = new MediaFoldersModel() ;
        $this->links     = new MediaLinksModel() ;
        $this->meanwhile = null ;
        $this->medias    = new MediaRecordsModel() ;
        $this->rules     = [] ;
        $this->shows     = new MediaExporterModel( [ [ '_key' => '811' , 'number' => 'S-204' ] , [ '_key' => '812' , 'number' => 505 ] , [ '_key' => '813' , 'number' => 'twice' ] , [ '_key' => '814' , 'number' => 'twice' ] ] ) ;
        $this->site      = new MockHandler() ;
        $this->storage   = new DiskStorage( $this->directory . '/files' ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    private function catalogues() :Catalogues
    {
        $types = [ 'text/plain' , 'text/csv' , 'image/*' , 'image/svg+xml' , 'video/*' ] ;

        return new Catalogues
        ([
            new Catalogue( ...[ 'key' => 'posters' , 'name' => 'Posters' , 'mimeTypes' => $types , 'maxBytes' => 65536 , 'maxPixels' => 1000000 , 'embeds' => [ Vimeo::NAME ] , ...$this->rules ] ) ,
            new Catalogue( 'notes' , 'Notes' , $types , 65536 , maxPixels : 1000000 ) ,
            new Catalogue( 'old'   , 'Old'   , $types , 65536 , maxPixels : 1000000 , active : false ) ,
        ]) ;
    }

    private function importer( bool $embeds = true , bool $linked = true ) :MediaImporter
    {
        $catalogues  = $this->catalogues() ;
        $storages    = new Storages( [ 'disk' => $this->storage ] ) ;
        $thumbnailer = new MediaThumbnailer( $storages ) ;

        $resources = new MediaResources
        ([
            new MediaResource( 'shows' , 'shows' , 'models:shows' , '/shows' , identifier : 'number' ) ,
        ]) ;

        $properties = new MediaProperties( new MediaPropertiesModel() , $resources , $catalogues ) ;

        $properties->create( [ 'resource' => 'shows' , 'name' => 'image'  , 'catalogues' => [ 'posters' ] ] ) ;
        $properties->create( [ 'resource' => 'shows' , 'name' => 'photos' , 'catalogues' => [ 'posters' ] , 'max' => 3 ] ) ;
        $properties->create( [ 'resource' => 'shows' , 'name' => 'films'  , 'catalogues' => [ 'posters' ] , 'mimeTypes' => [ 'video/*' ] ] ) ;
        $properties->create( [ 'resource' => 'shows' , 'name' => 'wide'   , 'catalogues' => [ 'posters' ] , 'minWidth' => 30 , 'minHeight' => 15 , 'mimeTypes' => [ 'image/*' ] ] ) ;
        $properties->create( [ 'resource' => 'shows' , 'name' => 'light'  , 'catalogues' => [ 'posters' ] , 'maxBytes' => 2 ] ) ;

        return new MediaImporter
        (
            catalogues    : $catalogues ,
            medias        : $this->medias ,
            folders       : new MediaFolders( $this->folders , $this->medias ) ,
            storages      : $storages ,
            recorder      : new MediaRecorder( $catalogues , $storages , $this->medias , fn() :string => $this->clock() , thumbnailer : $thumbnailer ) ,
            subtitler     : new MediaSubtitler( $storages ) ,
            embedRecorder : $embeds ? new MediaEmbedRecorder( $catalogues , $this->medias , new MediaEmbeds() , new MediaEmbedReader( new Client( [ 'handler' => HandlerStack::create( $this->site ) ] ) ) , thumbnailer : $thumbnailer ) : null ,
            attacher      : $linked ? new MediaAttacher( $this->links , $this->medias , $properties , 'medias' ) : null ,
            resources     : $resources ,
            identifiers   : new MediaResourceIdentifiers( new Container( [ 'models:shows' => $this->shows ] ) )
        ) ;
    }

    private function clock() :string
    {
        if ( $this->meanwhile !== null )
        {
            ( $this->meanwhile )() ;
        }

        return '2027-01-12T09:30:00.000Z' ;
    }

    /**
     * Imports an archive of these media, told first when it is written : both must tell the same.
     *
     * @param list<array<string, mixed>> $medias
     * @param array<int|string, string>  $contents
     * @param array<string, mixed>       $manifest
     */
    private function import( array $medias , array $contents = [] , array $manifest = [] , ?string $to = null , bool $apply = true , ?MediaImporter $importer = null ) :MediaImport
    {
        $file      = self::archive( $this->directory . '/posters.zip' , [ 'medias' => $medias , ...$manifest ] , $contents ) ;
        $importer ??= $this->importer() ;

        $before = $this->state() ;
        $told   = $importer->import( $file , $to ) ;

        $this->assertSame( $before , $this->state() , 'a run that tells writes nothing' ) ;

        if ( !$apply )
        {
            return $told ;
        }

        $done = $importer->import( $file , $to , true ) ;

        $this->assertEquals( [ ...get_object_vars( $told ) , 'applied' => true ] , get_object_vars( $done ) , 'what was told is what is done' ) ;

        return $done ;
    }

    /**
     * All that an import may write.
     *
     * @return list<mixed>
     */
    private function state() :array
    {
        return [ $this->medias->records , $this->folders->folders , $this->links->edges , iterator_to_array( $this->storage->keys() , false ) ] ;
    }

    /**
     * The usage of a media by a show.
     *
     * @return array<string, mixed>
     */
    private static function usage( string $property = 'image' , int|string $identifier = 'S-204' , int $position = 0 ) :array
    {
        return [ 'resource' => 'shows' , 'property' => $property , 'identifier' => $identifier , 'position' => $position ] ;
    }

    /**
     * The name and the reason of the media of a list.
     *
     * @param list<MediaImportIssue> $issues
     *
     * @return array<string, string>
     */
    private static function reasons( array $issues ) :array
    {
        return array_column( $issues , 'reason' , 'name' ) ;
    }

    private static function image( int $width = 40 , int $height = 20 , string $format = 'png' ) :string
    {
        $image = new Imagick() ;
        $image->newImage( $width , $height , new ImagickPixel( 'red' ) ) ;
        $image->setImageFormat( $format ) ;

        return $image->getImageBlob() ;
    }

    public function testARunThatTellsWritesNothing() :void
    {
        $told = $this->import
        (
            [ self::told( 'one' , 'One' , [ 'folder' => [ 'Shows' ] , 'usages' => [ self::usage() ] ] ) , self::told( 'two' , 'Two' ) ] ,
            [ 'one' , 'two' ] ,
            [ 'folders' => [ [ 'path' => [ 'Shows' ] ] ] ] ,
            apply : false
        ) ;

        $this->assertEquals( new MediaImport( 'posters' , false , medias : 2 , folders : 1 , links : 1 ) , $told ) ;
        $this->assertFalse( $told->isEmpty() ) ;
    }

    public function testAMediaEntersWithWhatItsRecordTold() :void
    {
        $this->import
        (
            [ self::told( 'one' , 'One' , [ 'folder' => [ 'Shows' ] , 'caption' => 'First' , 'expires' => '2099-03-31T21:59:59Z' , 'provenance' => 'harvested' , 'source' => [ 'name' => 'shop' , 'identifier' => '42' ] ] ) ] ,
            [ 'one' ]
        ) ;

        $record = $this->medias->records[ 0 ] ;
        $folder = $this->folders->folders[ 0 ] ;

        $expected =
        [
            'ancestors'      => [ $folder[ '_key' ] ] ,
            'author'         => null ,
            'caption'        => 'First' ,
            'catalogue'      => 'posters' ,
            'contentSize'    => 3 ,
            'encodingFormat' => 'text/plain' ,
            'expires'        => '2099-03-31T21:59:59Z' ,
            'isPartOf'       => $folder[ '_key' ] ,
            'name'           => 'One' ,
            'owner'          => null ,
            'provenance'     => 'harvested' ,
            'service'        => null ,
            'sha256'         => hash( 'sha256' , 'one' ) ,
            'source'         => [ 'name' => 'shop' , 'identifier' => '42' ] ,
            'storage'        => 'disk' ,
        ] ;

        $this->assertEquals( $expected , array_intersect_key( $record , $expected ) ) ;
        $this->assertArrayNotHasKey( 'datePublished' , $record ) ;
        $this->assertTrue( $this->storage->has( hash( 'sha256' , 'one' ) ) ) ;
    }

    public function testAnImportRunAgainHasNothingToDo() :void
    {
        $medias   = [ self::told( 'one' , 'One' , [ 'folder' => [ 'Shows' ] , 'usages' => [ self::usage() ] ] ) , self::told( 'two' , 'Two' ) ] ;
        $contents = [ 'one' , 'two' ] ;

        $this->import( $medias , $contents ) ;

        $this->medias->records[ 1 ][ 'name' ] = 'Renamed' ;

        $before = $this->state() ;
        $done   = $this->import( $medias , $contents ) ;

        $this->assertEquals( new MediaImport( 'posters' , true , present : 2 ) , $done ) ;
        $this->assertTrue( $done->isEmpty() ) ;
        $this->assertSame( $before , $this->state() ) ;
    }

    public function testAnImportThatStoppedGoesOn() :void
    {
        $medias = [ self::told( 'one' , 'One' , [ 'usages' => [ self::usage() ] ] ) , self::told( 'two' , 'Two' ) ] ;

        $this->import( [ self::told( 'one' , 'One' ) ] , [ 'one' ] ) ;

        $done = $this->import( $medias , [ 'one' , 'two' ] ) ;

        $this->assertEquals( new MediaImport( 'posters' , true , medias : 1 , present : 1 , links : 1 ) , $done , 'the link of a media already there is made' ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->links->order( 'shows/811' , 'image' ) ) ;
    }

    public function testTheSameFileTwiceEntersTwiceWhereTheCatalogueTakesIt() :void
    {
        $medias = [ self::told( 'one' , 'One' ) , self::told( 'one' , 'Copy' ) , self::told( 'one' , 'Third' ) ] ;

        $this->import( [ $medias[ 0 ] ] , [ 'one' ] ) ;

        $done = $this->import( $medias , [ 'one' ] ) ;

        $this->assertSame( [ 2 , 1 ] , [ $done->medias , $done->present ] , 'a record there answers for one media of the archive' ) ;
        $this->assertCount( 3 , $this->medias->records ) ;
        $this->assertSame( [ 0 , 3 ] , [ ( $done = $this->import( $medias , [ 'one' ] ) )->medias , $done->present ] ) ;
    }

    #[DataProvider( 'singles' )]
    public function testTheSameFileTwiceEntersOnceWhereTheCatalogueRefusesIt( string $duplicates ) :void
    {
        $this->rules = [ 'duplicates' => $duplicates ] ;

        $medias = [ self::told( 'one' , 'One' , [ 'usages' => [ self::usage() ] ] ) , self::told( 'one' , 'Copy' , [ 'usages' => [ self::usage( identifier : 505 ) , self::usage() ] ] ) ] ;

        $this->assertEquals( new MediaImport( 'posters' , true , medias : 1 , present : 1 , links : 2 ) , $this->import( $medias , [ 'one' ] ) ) ;
        $this->assertCount( 1 , $this->medias->records ) ;
        $this->assertEquals( new MediaImport( 'posters' , true , present : 2 ) , $this->import( $medias , [ 'one' ] ) ) ;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function singles() :array
    {
        return [ 'refused' => [ MediaDuplicates::REFUSE ] , 'reused' => [ MediaDuplicates::REUSE ] ] ;
    }

    public function testACopyInTheTrashOrInAClosedFolderIsNotThere() :void
    {
        $this->import( [ self::told( 'one' , 'One' ) , self::told( 'two' , 'Two' ) ] , [ 'one' , 'two' ] ) ;

        $this->medias->records[ 0 ][ 'trashed'  ] = '2027-01-01T00:00:00.000Z' ;
        $this->medias->records[ 1 ][ 'closedIn' ] = '900' ;

        $done = $this->import( [ self::told( 'one' , 'One' ) , self::told( 'two' , 'Two' ) ] , [ 'one' , 'two' ] ) ;

        $this->assertSame( [ 2 , 0 ] , [ $done->medias , $done->present ] ) ;
    }

    public function testAMediaRefusedLeavesTheOthersEnter() :void
    {
        $svg   = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>alert(1)</script></svg>' ;
        $heavy = str_repeat( 'a' , 65537 ) ;

        $done = $this->import
        (
            [
                self::told( "%PDF-1.4\n" , 'Sheet' ) ,
                self::told( $svg , 'Drawing' , [ 'encodingFormat' => 'image/svg+xml' , 'usages' => [ self::usage() ] ] ) ,
                self::told( $heavy , 'Heavy' ) ,
                self::told( 'hurt' , 'Hurt' ) ,
                self::told( 'one' , 'One' ) ,
            ] ,
            [ "%PDF-1.4\n" , $svg , $heavy , hash( 'sha256' , 'hurt' ) => 'other' , 'one' ]
        ) ;

        $this->assertSame( [ 'Sheet' => 'typeNotAllowed' , 'Drawing' => 'unsafeSvg' , 'Heavy' => 'tooLarge' , 'Hurt' => '' ] , self::reasons( $done->refused ) ) ;
        $this->assertStringContainsString( 'damaged' , $done->refused[ 3 ]->message ) ;
        $this->assertSame( [ 1 , 0 ] , [ $done->medias , $done->links ] , 'a media that stays out has no link' ) ;
        $this->assertSame( [ 'One' ] , array_column( $this->medias->records , 'name' ) ) ;
    }

    public function testNoFileOfTheArchiveIsLeftBehind() :void
    {
        $content = bin2hex( random_bytes( 16 ) ) ; // Its own : another run may be at work in the same temporary directory.

        $this->import( [ self::told( $content , 'One' ) , self::told( 'hurt' , 'Hurt' ) ] , [ $content , hash( 'sha256' , 'hurt' ) => $content ] ) ;

        foreach ( glob( sys_get_temp_dir() . '/' . MediaImporter::TEMPORARY_PREFIX . '*/*' ) ?: [] as $file )
        {
            $this->assertNotSame( $content , @file_get_contents( $file ) , $file ) ;
        }

        $this->assertTrue( $this->storage->has( hash( 'sha256' , $content ) ) ) ;
    }

    public function testTheRoomIsCountedForAllThatWouldEnter() :void
    {
        $this->rules = [ 'maxTotalBytes' => 70000 ] ;

        $contents = array_map( static fn( string $letter ) :string => str_repeat( $letter , 30000 ) , [ 'a' , 'b' , 'c' ] ) ;
        $done     = $this->import( array_map( static fn( string $content ) :array => self::told( $content , 'Note ' . $content[ 0 ] ) , $contents ) , $contents ) ;

        $this->assertSame( [ 'Note c' => 'catalogueFull' ] , self::reasons( $done->refused ) ) ;
        $this->assertSame( 2 , $done->medias ) ;
    }

    public function testTheRoomOfTheStorageIsCountedToo() :void
    {
        $catalogues = $this->catalogues() ;
        $storages   = new Storages( [ 'disk' => new RoomStorage( $this->storage , free : 100 , total : 1000 ) ] , minFreeBytes : [ 'disk' => 50 ] ) ;
        $importer   = new MediaImporter( $catalogues , $this->medias , new MediaFolders( $this->folders , $this->medias ) , $storages , new MediaRecorder( $catalogues , $storages , $this->medias ) , new MediaSubtitler( $storages ) ) ;

        $contents = array_map( static fn( string $letter ) :string => str_repeat( $letter , 20 ) , [ 'a' , 'b' , 'c' ] ) ;

        file_put_contents( $this->directory . '/source' , $contents[ 0 ] ) ;

        $medias = array_map( static fn( string $content ) :array => self::told( $content , 'Note ' . $content[ 0 ] ) , $contents ) ;

        $this->assertSame( [ 'Note c' => 'storageFull' ] , self::reasons( $this->import( $medias , $contents , apply : false , importer : $importer )->refused ) ) ;

        $this->storage->put( hash( 'sha256' , $contents[ 0 ] ) , $this->directory . '/source' ) ;

        $this->assertSame( [] , $this->import( $medias , $contents , apply : false , importer : $importer )->refused , 'a file the storage holds takes no room' ) ;
    }

    public function testAFolderOfTheSameNameIsUsedAndStaysAsItIs() :void
    {
        $shows = $this->folders->add( 'SHOWS' , 'posters' ) ;

        $done = $this->import
        (
            [ self::told( 'one' , 'One' , [ 'folder' => [ 'Shows' , 'Summer' ] ] ) , self::told( 'two' , 'Two' , [ 'folder' => [ 'Shows' ] ] ) ] ,
            [ 'one' , 'two' ] ,
            [ 'folders' => [ [ 'path' => [ 'Shows' ] , 'description' => 'Another' , 'color' => '#000000' ] , [ 'path' => [ 'Shows' , 'Summer' ] , 'description' => 'Outside' , 'color' => '#1565C0' ] , [ 'path' => [ 'Shows' , 'Summer' , 'Late' ] ] ] ]
        ) ;

        $this->assertSame( 2 , $done->folders ) ;
        $this->assertSame( [ 'SHOWS' , 'Summer' , 'Late' ] , array_column( $this->folders->folders , 'name' ) ) ;

        [ $found , $summer , $late ] = $this->folders->folders ;

        $this->assertArrayNotHasKey( 'description' , $found ) ;
        $this->assertArrayNotHasKey( 'description' , $late ) ;
        $this->assertArrayNotHasKey( 'color' , $found , 'a folder found keeps what it has' ) ;
        $this->assertArrayNotHasKey( 'color' , $late ) ;
        $this->assertSame( '#1565C0' , $summer[ 'color' ] ?? null ) ;
        $this->assertSame( [ 'Outside' , 'posters' , $shows , [ $shows ] ] , [ $summer[ 'description' ] , $summer[ 'catalogue' ] , $summer[ 'isPartOf' ] , $summer[ 'ancestors' ] ] ) ;
        $this->assertSame( [ $shows , $summer[ '_key' ] ] , $this->medias->records[ 0 ][ 'ancestors' ] ) ;
        $this->assertSame( $shows , $this->medias->records[ 1 ][ 'isPartOf' ] ) ;
        $this->assertSame( 0 , $this->import( [] , manifest : [ 'folders' => [ [ 'path' => [ 'Shows' , 'Summer' ] ] ] ] )->folders ) ;
    }

    public function testAFolderToMakeIsCountedOnceAndNotLookedForElsewhere() :void
    {
        $this->folders->add( 'Summer' , 'posters' ) ; // At the root : not the one of "Shows".

        $done = $this->import
        (
            [ self::told( 'one' , 'One' , [ 'folder' => [ 'Shows' , 'Summer' ] ] ) , self::told( 'two' , 'Two' , [ 'folder' => [ 'SHOWS' ] ] ) ] ,
            [ 'one' , 'two' ]
        ) ;

        $this->assertSame( 2 , $done->folders ) ;
        $this->assertSame( [ 'Summer' , 'Shows' , 'Summer' ] , array_column( $this->folders->folders , 'name' ) ) ;
    }

    public function testAFolderOfAnotherCatalogueIsNotTheSame() :void
    {
        $this->folders->add( 'Shows' , 'notes' ) ;

        $this->assertSame( 1 , $this->import( [] , manifest : [ 'folders' => [ [ 'path' => [ 'Shows' ] ] ] ] )->folders ) ;
    }

    public function testNothingEntersAClosedFolder() :void
    {
        $closed = $this->folders->add( 'Private' , 'posters' ) ;

        $this->folders->folders[ 0 ][ 'closedIn' ] = $closed ;

        $done = $this->import
        (
            [ self::told( 'one' , 'One' , [ 'folder' => [ 'Private' ] ] ) , self::told( 'two' , 'Two' , [ 'folder' => [ 'Private' , 'Inside' ] ] ) , self::told( 'three' , 'Three' ) ] ,
            [ 'one' , 'two' , 'three' ] ,
            [ 'folders' => [ [ 'path' => [ 'Private' ] ] , [ 'path' => [ 'Private' , 'Inside' ] ] ] ]
        ) ;

        $this->assertSame( [ 'One' => 'closed' , 'Two' => 'closed' ] , self::reasons( $done->refused ) ) ;
        $this->assertSame( [ 1 , 0 ] , [ $done->medias , $done->folders ] ) ;
        $this->assertCount( 1 , $this->folders->folders ) ;
    }

    public function testAFolderClosedWhileAMediaIsWrittenKeepsItClosed() :void
    {
        $shows = $this->folders->add( 'Shows' , 'posters' ) ;

        $this->meanwhile = function() use ( $shows ) :void { $this->folders->folders[ 0 ][ 'closedIn' ] = $shows ; } ;

        $this->import( [ self::told( 'one' , 'One' , [ 'folder' => [ 'Shows' ] ] ) ] , [ 'one' ] ) ;

        $this->assertSame( $shows , $this->medias->records[ 0 ][ 'closedIn' ] ) ;
    }

    /**
     * @param array<string, mixed> $rules
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'publications' )]
    public function testAPublishedMediaIsPublishedWhereItMayBe( array $rules , array $fields , bool $published , bool $public ) :void
    {
        $this->rules = $rules ;

        $done = $this->import( [ self::told( 'one' , 'One' , $fields ) ] , [ 'one' ] ) ;

        $this->assertSame( $public ? 1 : 0 , $done->published ) ;
        $this->assertSame( $published , ( $this->medias->records[ 0 ][ 'datePublished' ] ?? null ) !== null ) ;
        $this->assertNull( $this->medias->records[ 0 ][ 'publishedBy' ] ?? null ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>, bool, bool}>
     */
    public static function publications() :array
    {
        $public = [ 'public' => true ] ;

        return
        [
            'published, in a public catalogue'     => [ $public , [ 'published' => true ] , true , true ] ,
            'published, in one that is not'        => [ [] , [ 'published' => true ] , false , false ] ,
            'not published'                        => [ $public , [] , false , false ] ,
            'its rights go on'                     => [ $public , [ 'published' => true , 'expires' => '2099-01-01T00:00:00Z' ] , true , true ] ,
            'its rights ended'                     => [ $public , [ 'published' => true , 'expires' => '2020-01-01T00:00:00Z' ] , false , false ] ,
            'a catalogue that publishes at once'   => [ [ ...$public , 'autoPublish' => true ] , [] , true , true ] ,
            'one that does, for a file deposited'  => [ [ ...$public , 'autoPublish' => true ] , [ 'provenance' => 'deposited' ] , false , false ] ,
            'a deposited file someone published'   => [ [ ...$public , 'autoPublish' => true ] , [ 'provenance' => 'deposited' , 'published' => true ] , true , true ] ,
        ] ;
    }

    public function testAPhotoTellsNoMoreThanItsRecordDid() :void
    {
        $this->rules = [ 'photoData' => [ 'location' => 'keep' , 'camera' => 'drop' ] ] ;

        $photo  = (string) file_get_contents( self::phonePhoto( $this->directory ) ) ;
        $fields = [ 'encodingFormat' => 'image/jpeg' , 'width' => 40 , 'height' => 20 ] ;

        $this->import( [ self::told( $photo , 'Quiet' , $fields ) ] , [ $photo ] ) ;

        $record = $this->medias->records[ 0 ] ;

        $this->assertSame( [] , array_intersect_key( $record , array_flip( [ 'caption' , 'contentLocation' , 'dateCreated' , 'exifData' , 'keywords' ] ) ) ) ;
        $this->assertSame( [ 40 , 20 ] , [ $record[ 'width' ] , $record[ 'height' ] ] ) ;

        $this->medias->records = [] ;

        $this->import( [ self::told( $photo , 'Told' , [ ...$fields , 'contentLocation' => [ 'geo' => [] ] , 'exifData' => [ [ 'name' => 'author' , 'value' => 'Someone' ] , [ 'name' => 'make' , 'value' => 'x' ] ] , 'keywords' => 'mine' ] ) ] , [ $photo ] ) ;

        $record = $this->medias->records[ 0 ] ;

        $this->assertArrayHasKey( 'contentLocation' , $record ) ;
        $this->assertSame( 'mine' , $record[ 'keywords' ] ) ;
        $this->assertSame( [ 'author' , 'copyright' ] , array_column( (array) $record[ 'exifData' ] , 'name' ) , 'the catalogue drops the camera' ) ;
    }

    public function testATableIsKnownByTheTypeItHad() :void
    {
        $this->import( [ self::told( "a;b\n1;2\n" , 'Prices' , [ 'encodingFormat' => 'text/csv' ] ) , self::told( "c;d\n1;2\n" , 'Plain.csv' ) ] , [ "a;b\n1;2\n" , "c;d\n1;2\n" ] ) ;

        $this->assertSame( [ 'text/csv' , 'text/plain' ] , array_column( $this->medias->records , 'encodingFormat' ) ) ;
        $this->assertSame( [ 'Prices' , 'Plain.csv' ] , array_column( $this->medias->records , 'name' ) ) ;
    }

    /**
     * A film with its picture and its subtitles.
     *
     * @return array{array<string, mixed>, list<string>}
     */
    private static function film( string $subtitles = self::VTT ) :array
    {
        $picture = self::image() ;

        return
        [
            self::told( self::MP4 , 'Film' ,
            [
                'encodingFormat' => 'video/mp4' ,
                'duration'       => 62.5 ,
                'published'      => true ,
                'companions'     =>
                [
                    [ 'role' => 'thumbnail' , 'sha256' => hash( 'sha256' , $picture ) , 'encodingFormat' => 'image/png' , 'contentSize' => strlen( $picture ) ] ,
                    [ 'role' => 'subtitle' , 'sha256' => hash( 'sha256' , $subtitles ) , 'encodingFormat' => 'text/vtt' , 'contentSize' => strlen( $subtitles ) , 'inLanguage' => 'fr' , 'name' => 'Pour tous' ] ,
                ] ,
            ]) ,
            [ self::MP4 , $picture , $subtitles ] ,
        ] ;
    }

    public function testAVideoKeepsItsPictureItsSubtitlesAndItsLength() :void
    {
        $this->rules = [ 'public' => true ] ;

        [ $film , $contents ] = self::film() ;

        $this->import( [ $film ] , $contents ) ;

        $record     = $this->medias->records[ 0 ] ;
        $companions = array_map( static fn( mixed $companion ) :array => (array) $companion , (array) $record[ 'companions' ] ) ;

        $this->assertSame( 62.5 , $record[ 'duration' ] ) ;
        $this->assertNotNull( $record[ 'datePublished' ] ) ;
        $this->assertSame( [ 'thumbnail' , 'subtitle' ] , array_column( $companions , 'role' ) ) ;
        $this->assertSame( [ 'fr' , 'Pour tous' , hash( 'sha256' , self::VTT ) ] , [ $companions[ 1 ][ 'inLanguage' ] , $companions[ 1 ][ 'name' ] , $companions[ 1 ][ 'sha256' ] ] ) ;
        $this->assertTrue( $this->storage->has( hash( 'sha256' , self::VTT ) ) ) ;
        $this->assertTrue( $this->storage->has( (string) $companions[ 0 ][ 'sha256' ] ) ) ;
        $this->assertFalse( $this->medias->manies[ count( $this->medias->manies ) - 1 ][ 'touch' ] ?? null , 'nobody edited it' ) ;
    }

    public function testAVideoWhoseSubtitlesCannotBeUsedStaysOut() :void
    {
        [ $film , $contents ] = self::film( 'Hello' ) ;

        $this->assertSame( [ 'Film' => 'subtitle' ] , self::reasons( $this->import( [ $film ] , $contents )->refused ) ) ;
        $this->assertSame( [] , iterator_to_array( $this->storage->keys() , false ) ) ;
    }

    public function testAVideoRefusedStoresNoSubtitles() :void
    {
        $this->rules = [ 'maxBytes' => 5 ] ;

        [ $film , $contents ] = self::film() ;

        $this->assertSame( [ 'Film' => 'tooLarge' ] , self::reasons( $this->import( [ $film ] , $contents )->refused ) ) ;
        $this->assertSame( [] , iterator_to_array( $this->storage->keys() , false ) ) ;
    }

    public function testAVideoHasSubtitlesInSoManyLanguages() :void
    {
        [ $film , $contents ] = self::film() ;

        $film[ 'companions' ] = array_fill( 0 , MediaSubtitler::MAX_LANGUAGES + 1 , ( (array) $film[ 'companions' ] )[ 1 ] ) ;

        $this->assertSame( [ 'Film' => 'subtitle' ] , self::reasons( $this->import( [ $film ] , $contents )->refused ) ) ;
    }

    public function testAPictureThatCannotBeUsedRefusesItsMedia() :void
    {
        [ $film , $contents ] = self::film() ;

        $film[ 'companions' ] = [ [ 'role' => 'thumbnail' , 'sha256' => hash( 'sha256' , 'note' ) , 'encodingFormat' => 'image/png' , 'contentSize' => 4 ] ] ;

        $this->assertSame( [ 'Film' => 'thumbnail' ] , self::reasons( $this->import( [ $film ] , [ ...$contents , 'note' ] )->refused ) ) ;
    }

    /**
     * What an archive tells of a video of another site.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function remote( array $fields = [] ) :array
    {
        return
        [
            'embedUrl'   => 'https://vimeo.com/76979871' ,
            'name'       => 'Ours' ,
            'nature'     => 'embedded' ,
            'provenance' => 'uploaded' ,
            'source'     => [ 'name' => 'vimeo' , 'identifier' => '76979871' ] ,
            ...$fields ,
        ] ;
    }

    private function answer( int $status = 200 , int $times = 2 ) :void
    {
        for ( $i = 0 ; $i < $times ; $i++ )
        {
            $this->site->append( new Response( $status , [] , '{"title":"Theirs","author_name":"Someone","duration":62}' ) ) ;
        }
    }

    public function testAMediaOfAnotherSiteEntersOnce() :void
    {
        $this->rules = [ 'public' => true ] ;

        $picture = self::image() ;
        $media   = self::remote
        ([
            'companions' => [ [ 'role' => 'thumbnail' , 'sha256' => hash( 'sha256' , $picture ) , 'encodingFormat' => 'image/png' , 'contentSize' => strlen( $picture ) ] ] ,
            'duration'   => 61.5 ,
            'folder'     => [ 'Shows' ] ,
            'provenance' => 'harvested' ,
            'published'  => true ,
            'usages'     => [ self::usage( 'films' ) ] ,
        ]) ;

        $this->answer() ;

        $done   = $this->import( [ $media ] , [ $picture ] ) ;
        $record = $this->medias->records[ 0 ] ;

        $this->assertEquals( new MediaImport( 'posters' , true , medias : 1 , folders : 1 , links : 1 ) , $done , 'nothing of it is published here' ) ;
        $this->assertSame( [ 'Ours' , 61.5 , 'harvested' , null ] , [ $record[ 'name' ] , $record[ 'duration' ] , $record[ 'provenance' ] , $record[ 'owner' ] ] ) ;
        $this->assertSame( $this->folders->folders[ 0 ][ '_key' ] , $record[ 'isPartOf' ] ) ;
        $this->assertCount( 1 , (array) $record[ 'companions' ] ) ;

        $this->assertEquals( new MediaImport( 'posters' , true , present : 1 ) , $this->import( [ $media ] , [ $picture ] ) , 'its site is not asked again' ) ;
    }

    public function testAMediaItsSiteNoLongerHasIsRefused() :void
    {
        $this->answer( 404 ) ;

        $this->assertSame( [ 'Ours' => 'embedNotFound' ] , self::reasons( $this->import( [ self::remote() ] )->refused ) ) ;
    }

    public function testAPictureThatCannotBeUsedRefusesAMediaOfAnotherSite() :void
    {
        $this->answer() ;

        $picture = [ 'role' => 'thumbnail' , 'sha256' => hash( 'sha256' , 'note' ) , 'encodingFormat' => 'image/png' , 'contentSize' => 4 ] ;

        $this->assertSame( [ 'Ours' => 'thumbnail' ] , self::reasons( $this->import( [ self::remote( [ 'companions' => [ $picture ] ] ) ] , [ 'note' ] )->refused ) ) ;
    }

    public function testAnInstanceThatTakesNoOtherSiteRefusesTheirMedia() :void
    {
        $this->assertSame( [ 'Ours' => 'embedNotAllowed' ] , self::reasons( $this->import( [ self::remote() ] , importer : $this->importer( embeds : false ) )->refused ) ) ;
    }

    public function testALinkIsMadeToTheResourceOfTheSameIdentifier() :void
    {
        $done = $this->import
        (
            [
                self::told( 'one' , 'One' , [ 'usages' => [ self::usage( identifier : 505 ) , self::usage( 'photos' ) ] ] ) ,
                self::told( 'two' , 'Two' , [ 'usages' => [ self::usage( identifier : '505' ) , self::usage( identifier : 'gone' ) , self::usage( identifier : 'twice' ) ] ] ) ,
            ] ,
            [ 'one' , 'two' ]
        ) ;

        $this->assertSame( 2 , $done->links ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->links->order( 'shows/812' , 'image' ) ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->links->order( 'shows/811' , 'photos' ) ) ;
        $this->assertCount( 3 , $done->lost , 'the text 505, a show gone, two shows of one name' ) ;
        $this->assertStringContainsString( 'gone' , $done->lost[ 1 ]->message ) ;
        $this->assertSame( [ false , null ] , [ $this->links->edges[ 7000 ][ 'own' ] , $this->links->edges[ 7000 ][ 'author' ] ] ) ;
    }

    public function testAPropertyThatHoldsAnotherMediaKeepsIt() :void
    {
        $this->medias->insert( [ 'doc' => [ 'catalogue' => 'posters' , 'nature' => 'hosted' , 'sha256' => hash( 'sha256' , 'mine' ) ] ] ) ;
        $this->links->insert( [ 'doc' => [ '_from' => 'shows/811' , '_to' => 'medias/1' , 'additionalType' => 'shows' , 'property' => 'image' , 'position' => 0 ] ] ) ;
        $this->links->insert( [ 'doc' => [ '_from' => 'shows/811' , '_to' => 'medias/1' , 'additionalType' => 'shows' , 'property' => 'photos' , 'position' => 0 ] ] ) ;

        $done = $this->import( [ self::told( 'one' , 'One' , [ 'usages' => [ self::usage() , self::usage( 'photos' ) ] ] ) ] , [ 'one' ] ) ;

        $this->assertSame( [ 1 , 0 , 2 ] , [ $done->medias , $done->links , count( $done->kept ) ] , 'a gallery someone began too' ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->links->order( 'shows/811' , 'image' ) ) ;
    }

    public function testAPropertyThatDoesNotTakeAMediaIsLeftAsItIs() :void
    {
        $image = self::image( 20 , 10 ) ;

        $usages =
        [
            self::usage( 'films' ) ,
            self::usage( 'light' ) ,
            self::usage( 'gone' ) ,
            [ ...self::usage() , 'resource' => 'halls' ] ,
        ] ;

        $done = $this->import
        (
            [
                self::told( 'one' , 'One' , [ 'usages' => $usages ] ) ,
                self::told( $image , 'Small' , [ 'encodingFormat' => 'image/png' , 'usages' => [ self::usage( 'wide' ) ] ] ) ,
            ] ,
            [ 'one' , $image ]
        ) ;

        $this->assertSame( [ 2 , 0 ] , [ $done->medias , $done->links ] ) ;
        $this->assertEqualsCanonicalizing( [ 'notAdmitted' , 'notAdmitted' , 'notAdmitted' , 'unknownProperty' , 'unknownProperty' ] , array_column( $done->unlinked , 'reason' ) ) ;
    }

    public function testAnImageLargeEnoughIsTaken() :void
    {
        $image = self::image() ;

        $this->assertSame( 1 , $this->import( [ self::told( $image , 'Wide' , [ 'encodingFormat' => 'image/png' , 'usages' => [ self::usage( 'wide' ) ] ] ) ] , [ $image ] )->links ) ;

        $flat = self::image( 40 , 10 ) ;
        $done = $this->import( [ self::told( $flat , 'Flat' , [ 'encodingFormat' => 'image/png' , 'usages' => [ self::usage( 'wide' , 505 ) ] ] ) ] , [ $flat ] ) ;

        $this->assertSame( [ 'Flat' => 'notAdmitted' ] , self::reasons( $done->unlinked ) , 'its width is not taken for its height' ) ;
    }

    public function testAGalleryFindsItsOrderBack() :void
    {
        $medias =
        [
            self::told( 'one'   , 'One'   , [ 'usages' => [ self::usage( 'photos' , position : 2 ) ] ] ) ,
            self::told( 'two'   , 'Two'   , [ 'usages' => [ self::usage( 'photos' , position : 0 ) ] ] ) ,
            self::told( 'three' , 'Three' , [ 'usages' => [ self::usage( 'photos' , position : 1 ) ] ] ) ,
            self::told( 'four'  , 'Four'  , [ 'usages' => [ self::usage( 'photos' , position : 3 ) ] ] ) ,
        ] ;

        $done = $this->import( $medias , [ 'one' , 'two' , 'three' , 'four' ] ) ;

        $this->assertSame( [ '0:medias/2' , '1:medias/3' , '2:medias/1' ] , $this->links->order( 'shows/811' , 'photos' ) ) ;
        $this->assertSame( [ 'Four' => 'propertyFull' ] , self::reasons( $done->unlinked ) ) ;

        array_pop( $this->links->edges ) ;

        $this->assertSame( [ 1 , 0 ] , [ ( $done = $this->import( $medias , [ 'one' , 'two' , 'three' , 'four' ] ) )->links , count( $done->kept ) ] , 'a gallery half made goes on' ) ;
        $this->assertSame( [ '0:medias/2' , '1:medias/3' , '2:medias/1' ] , $this->links->order( 'shows/811' , 'photos' ) ) ;
    }

    public function testAnInstanceWithoutLinksMakesNone() :void
    {
        $done = $this->import( [ self::told( 'one' , 'One' , [ 'usages' => [ self::usage() ] ] ) ] , [ 'one' ] , importer : $this->importer( linked : false ) ) ;

        $this->assertSame( [ 1 , 0 , 1 ] , [ $done->medias , $done->links , count( $done->unlinked ) ] ) ;
    }

    public function testTheMediaEnterAnotherCatalogueWhenItIsNamed() :void
    {
        $this->import( [ self::told( 'one' , 'One' ) ] , [ 'one' ] ) ;

        $done = $this->import( [ self::told( 'one' , 'One' , [ 'folder' => [ 'Shows' ] ] ) ] , [ 'one' ] , to : 'notes' ) ;

        $this->assertSame( [ 'notes' , 1 , 0 ] , [ $done->catalogue , $done->medias , $done->present ] ) ;
        $this->assertSame( [ 'posters' , 'notes' ] , array_column( $this->medias->records , 'catalogue' ) ) ;
        $this->assertSame( [ 'notes' ] , array_column( $this->folders->folders , 'catalogue' ) ) ;
    }

    #[DataProvider( 'refusedCatalogues' )]
    public function testACatalogueThatTakesNothingRefusesTheWhole( string $to , string $reason ) :void
    {
        $file = self::archive( $this->directory . '/posters.zip' , [ 'folders' => [ [ 'path' => [ 'Shows' ] ] ] ] ) ;

        try
        {
            $this->importer()->import( $file , $to , true ) ;
            $this->fail( $to ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( $reason , $rejection->reason ) ;
            $this->assertSame( [] , $this->folders->folders ) ;
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedCatalogues() :array
    {
        return [ 'not there' => [ 'gone' , 'unknownCatalogue' ] , 'archived' => [ 'old' , 'archivedCatalogue' ] ] ;
    }

    public function testWhatIsExportedIsFoundBack() :void
    {
        $this->rules = [ 'public' => true , 'photoData' => [ 'location' => 'keep' ] ] ;

        [ $film , $contents ] = self::film() ;

        $photo = (string) file_get_contents( self::phonePhoto( $this->directory ) ) ;

        $this->import
        (
            [
                [ ...$film , 'folder' => [ 'Shows' , 'Summer' ] ] ,
                self::told( $photo , 'Photo' , [ 'encodingFormat' => 'image/jpeg' , 'contentLocation' => [ 'geo' => [] ] , 'dateCreated' => '2026-05-14T10:32:07+02:00' , 'exifData' => [ [ 'name' => 'model' ] ] , 'usages' => [ self::usage() ] ] ) ,
            ] ,
            [ ...$contents , $photo ]
        ) ;

        $exporter = new MediaExporter
        (
            catalogues : $this->catalogues() ,
            medias     : new MediaExporterModel( $this->medias->records , MediaObject::class ) ,
            folders    : new MediaExporterModel( $this->folders->folders , MediaFolder::class ) ,
            storages   : new Storages( [ 'disk' => $this->storage ] )
        ) ;

        $first = $this->medias->records ;

        $exporter->export( 'posters' , $this->directory . '/again.zip' ) ;

        $this->medias->records   = [] ;
        $this->folders->folders = [] ;

        $done = $this->importer()->import( $this->directory . '/again.zip' , apply : true ) ;

        $this->assertSame( [ 2 , 2 , 1 , [] ] , [ $done->medias , $done->folders , $done->published , $done->refused ] ) ;

        foreach ( $first as $index => $record )
        {
            $left = array_flip( [ 'ancestors' , 'companions' , 'datePublished' , 'isPartOf' ] ) ; // Their keys and their dates are new.

            $this->assertEquals( array_diff_key( $record , $left ) , array_diff_key( $this->medias->records[ $index ] , $left ) ) ;
        }
    }
}
