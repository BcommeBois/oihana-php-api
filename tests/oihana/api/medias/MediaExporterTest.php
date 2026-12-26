<?php

namespace tests\oihana\api\medias ;

use DI\Container ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaManifest ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaExport ;
use oihana\api\medias\MediaExporter ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResourceIdentifiers ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\Storages ;
use oihana\files\exceptions\FileException ;
use oihana\files\storage\DiskStorage ;
use oihana\files\storage\Storage ;
use oihana\models\interfaces\GetModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\MediaFolder ;
use xyz\oihana\schema\medias\MediaObject ;

use function oihana\files\archive\zip\unzip ;
use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaExporter} : what the archive of a catalogue holds, what stays out of it, what refuses it.
 *
 * The catalogue `posters` has the folders `Shows` (101), `Shows/Summer` (102), `Notes` (103) and `Private` (104), closed.
 * The media 1 is at the root, 2 in `Shows`, 3 in `Shows/Summer`, 4 in the trash, 5 in the closed folder, 6 is a video of
 * another site, 7 a media whose file is elsewhere. The media 8 is in another catalogue.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaExporter::class )]
#[CoversClass( MediaExport::class )]
final class MediaExporterTest extends TestCase
{
    private Catalogues $catalogues ;

    private string $directory ;

    private MediaExporterModel $folders ;

    private MediaLinksModel $links ;

    private MediaExporterModel $medias ;

    private Storage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-export-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/files' , 0700 , true ) ;

        $this->catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 4096 ) ] ) ;
        $this->links      = new MediaLinksModel() ;
        $this->storage    = new DiskStorage( $this->directory . '/files' ) ;

        $this->folders = new MediaExporterModel
        ([
            [ '_key' => '102' , 'catalogue' => 'posters' , 'name' => 'Summer'  , 'ancestors' => [ '101' ] , 'description' => 'Outside' , 'closedIn' => null ] ,
            [ '_key' => '101' , 'catalogue' => 'posters' , 'name' => 'Shows'   , 'ancestors' => []        , 'closedIn' => null  , 'color' => '#1565C0' ] ,
            [ '_key' => '103' , 'catalogue' => 'posters' , 'name' => 'Notes'   , 'ancestors' => []        , 'closedIn' => null  ] ,
            [ '_key' => '104' , 'catalogue' => 'posters' , 'name' => 'Private' , 'ancestors' => []        , 'closedIn' => '104' ] ,
            [ '_key' => '105' , 'catalogue' => 'sheets'  , 'name' => 'Sheets'  , 'ancestors' => []        , 'closedIn' => null  ] ,
        ] , MediaFolder::class ) ;

        $this->medias = new MediaExporterModel
        ([
            $this->media( '1' , 'one' ) ,
            $this->media( '2' , 'two'   , [ 'isPartOf' => '101' , 'ancestors' => [ '101' ] , 'datePublished' => '2027-03-04T09:12:45.120Z' , 'publishedBy' => 'u42' ] ) ,
            $this->media( '3' , 'three' , [ 'isPartOf' => '102' , 'ancestors' => [ '101' , '102' ] ] ) ,
            $this->media( '4' , 'four'  , [ 'trashed' => '2027-03-05T08:00:00.000Z' ] ) ,
            $this->media( '5' , 'five'  , [ 'isPartOf' => '104' , 'ancestors' => [ '104' ] , 'closedIn' => '104' ] ) ,
            $this->media( '6' , null    , [ 'nature' => 'embedded' , 'embedUrl' => 'https://vimeo.com/76979871' , 'source' => [ 'name' => 'vimeo' , 'identifier' => '76979871' ] ] ) ,
            $this->media( '7' , null    , [ 'nature' => 'remote' ] ) ,
            $this->media( '8' , 'eight' , [ 'catalogue' => 'sheets' ] ) ,
        ] , MediaObject::class ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * The export, with the links of the media : a show is named by its `number`, a hall by nothing.
     */
    private function exporter( ?Storages $storages = null ) :MediaExporter
    {
        $shows = new MediaExporterModel( [ [ '_key' => '811' , 'number' => 'S-204' ] , [ '_key' => '812' , 'number' => 505 ] , [ '_key' => '813' ] ] ) ;

        $resources = new MediaResources
        ([
            new MediaResource( 'shows' , 'shows' , 'models:shows' , '/shows' , identifier : 'number' ) ,
            new MediaResource( 'halls' , 'halls' , 'models:halls' , '/halls' ) ,
        ]) ;

        $properties = new MediaProperties( new MediaPropertiesModel() , $resources , $this->catalogues ) ;

        return new MediaExporter
        (
            catalogues  : $this->catalogues ,
            medias      : $this->medias ,
            folders     : $this->folders ,
            storages    : $storages ?? new Storages( [ 'disk' => $this->storage ] ) ,
            attacher    : new MediaAttacher( $this->links , $this->createStub( GetModel::class ) , $properties , 'medias' ) ,
            resources   : $resources ,
            identifiers : new MediaResourceIdentifiers( new Container( [ 'models:shows' => $shows ] ) )
        ) ;
    }

    /**
     * The path of the archive.
     */
    private function file( string $name = 'posters.zip' ) :string
    {
        return $this->directory . '/' . $name ;
    }

    /**
     * Links a media to a property of a resource.
     */
    private function link( string $type , string $id , string $property , string $media , int $position = 0 ) :void
    {
        $this->links->insert( [ 'doc' => [ '_from' => $type . '/' . $id , '_to' => 'medias/' . $media , 'additionalType' => $type , 'property' => $property , 'position' => $position ] ] ) ;
    }

    /**
     * Opens an archive.
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>} Its description, then its files, by name.
     */
    private function open( string $file ) :array
    {
        $output = $this->directory . '/open-' . bin2hex( random_bytes( 4 ) ) ;

        mkdir( $output , 0700 ) ;
        unzip( $file , $output ) ;

        $manifest = json_decode( (string) file_get_contents( $output . '/manifest.json' ) , true , flags : JSON_THROW_ON_ERROR ) ;
        $files    = [] ;

        foreach ( glob( $output . '/files/*' ) ?: [] as $path )
        {
            $files[ basename( $path ) ] = (string) file_get_contents( $path ) ;
        }

        $this->assertIsArray( $manifest ) ;

        return [ $manifest , $files ] ;
    }

    /**
     * A record of the catalogue `posters` ; its file is kept when it has one.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function media( string $key , ?string $content , array $fields = [] ) :array
    {
        return
        [
            '_key'       => $key ,
            'catalogue'  => 'posters' ,
            'name'       => 'Media ' . $key ,
            'nature'     => 'hosted' ,
            'provenance' => 'uploaded' ,
            'storage'    => 'disk' ,
            'ancestors'  => [] ,
            'author'     => 'u42' ,
            'owner'      => 'u42' ,
            'created'    => '2027-03-01T10:00:00.000Z' ,
            ...( $content === null ? [] : [ 'sha256' => $this->put( $content ) , 'encodingFormat' => 'text/plain' ] ) ,
            ...$fields ,
        ] ;
    }

    /**
     * Keeps a content in the storage.
     *
     * @return string Its hash.
     */
    private function put( string $content ) :string
    {
        $sha256 = hash( 'sha256' , $content ) ;
        $source = $this->directory . '/source' ;

        file_put_contents( $source , $content ) ;

        $this->storage->put( $sha256 , $source ) ;

        return $sha256 ;
    }

    public function testACatalogueIsWrittenWithItsFilesAndWhatItsRecordsTell() :void
    {
        $export = $this->exporter()->export( 'posters' , $this->file() ) ;

        [ $manifest , $files ] = $this->open( $this->file() ) ;

        $this->assertSame( 1         , $manifest[ 'version'   ] ) ;
        $this->assertSame( 'posters' , $manifest[ 'catalogue' ] ) ;

        $this->assertSame
        (
            [
                [ 'name' => 'Media 1' , 'nature' => 'hosted' , 'provenance' => 'uploaded' , 'encodingFormat' => 'text/plain' , 'sha256' => hash( 'sha256' , 'one' ) ] ,
                [ 'name' => 'Media 2' , 'nature' => 'hosted' , 'provenance' => 'uploaded' , 'encodingFormat' => 'text/plain' , 'sha256' => hash( 'sha256' , 'two' ) , 'folder' => [ 'Shows' ] , 'published' => true ] ,
                [ 'name' => 'Media 3' , 'nature' => 'hosted' , 'provenance' => 'uploaded' , 'encodingFormat' => 'text/plain' , 'sha256' => hash( 'sha256' , 'three' ) , 'folder' => [ 'Shows' , 'Summer' ] ] ,
                [ 'name' => 'Media 6' , 'nature' => 'embedded' , 'provenance' => 'uploaded' , 'embedUrl' => 'https://vimeo.com/76979871' , 'source' => [ 'name' => 'vimeo' , 'identifier' => '76979871' ] ] ,
            ] ,
            array_map( self::ordered( ... ) , (array) $manifest[ 'medias' ] )
        ) ;

        $this->assertEqualsCanonicalizing( [ 'one' , 'two' , 'three' ] , array_values( $files ) ) ;

        foreach ( $files as $name => $content )
        {
            $this->assertSame( hash( 'sha256' , $content ) , $name ) ;
        }

        $this->assertEquals( new MediaExport( $this->file() , (int) filesize( $this->file() ) , medias : 4 , folders : 3 , files : 3 , closed : 1 , remote : 1 , trashed : 1 ) , $export ) ;
    }

    /**
     * Puts the fields of a media in the order the tests write them.
     *
     * @return array<array-key, mixed>
     */
    private static function ordered( mixed $media ) :array
    {
        $order = array_flip( [ 'name' , 'nature' , 'provenance' , 'encodingFormat' , 'embedUrl' , 'sha256' , 'source' , 'folder' , 'published' ] ) ;
        $media = (array) $media ;

        uksort( $media , static fn( int|string $a , int|string $b ) :int => ( $order[ $a ] ?? 99 ) <=> ( $order[ $b ] ?? 99 ) ) ;

        return $media ;
    }

    public function testTheFoldersKeepTheirPathAParentFirst() :void
    {
        $this->exporter()->export( 'posters' , $this->file() ) ;

        $this->assertSame
        (
            [
                [ 'path' => [ 'Notes' ] ] ,
                [ 'color' => '#1565C0' , 'path' => [ 'Shows' ] ] ,
                [ 'description' => 'Outside' , 'path' => [ 'Shows' , 'Summer' ] ] ,
            ] ,
            $this->open( $this->file() )[ 0 ][ 'folders' ]
        ) ;
    }

    public function testAParentComesBeforeADeepFolderWhateverItsName() :void
    {
        $this->folders->documents =
        [
            [ '_key' => '203' , 'catalogue' => 'posters' , 'name' => 'A' , 'ancestors' => [ '201' , '202' ] ] ,
            [ '_key' => '202' , 'catalogue' => 'posters' , 'name' => 'B' , 'ancestors' => [ '201' ] ] ,
            [ '_key' => '204' , 'catalogue' => 'posters' , 'name' => 'D' , 'ancestors' => [] ] ,
            [ '_key' => '201' , 'catalogue' => 'posters' , 'name' => 'C' , 'ancestors' => [] ] ,
        ] ;

        $this->exporter()->export( 'posters' , $this->file() ) ;

        $seen = [] ;

        foreach ( (array) $this->open( $this->file() )[ 0 ][ 'folders' ] as $folder )
        {
            $path   = (array) ( ( (array) $folder )[ 'path' ] ?? [] ) ;
            $parent = array_slice( $path , 0 , -1 ) ;

            $this->assertTrue( $parent === [] || in_array( $parent , $seen , true ) ) ;

            $seen[] = $path ;
        }

        $this->assertCount( 4 , $seen ) ;
    }

    public function testAFolderIsWrittenWithWhatItHoldsAndTheWayToIt() :void
    {
        $this->medias->documents[] = $this->media( '9' , 'nine' , [ 'isPartOf' => '103' , 'ancestors' => [ '103' ] ] ) ;

        $export = $this->exporter()->export( 'posters' , $this->file() , '102' ) ;

        [ $manifest , $files ] = $this->open( $this->file() ) ;

        $this->assertSame( [ 'three' ] , array_values( $files ) ) ;
        $this->assertSame( [ [ 'color' => '#1565C0' , 'path' => [ 'Shows' ] ] , [ 'description' => 'Outside' , 'path' => [ 'Shows' , 'Summer' ] ] ] , $manifest[ 'folders' ] ) ;
        $this->assertSame( [ 1 , 2 , 0 , 0 ] , [ $export->medias , $export->folders , $export->trashed , $export->closed ] ) ;

        $export = $this->exporter()->export( 'posters' , $this->file( 'shows.zip' ) , '101' ) ;

        $this->assertSame( [ 2 , 2 ] , [ $export->medias , $export->folders ] , 'at any depth' ) ;
    }

    public function testAFolderThatIsClosedElsewhereOrGoneIsRefused() :void
    {
        foreach ( [ '104' , '105' , '999' ] as $folder )
        {
            try
            {
                $this->exporter()->export( 'posters' , $this->file() , $folder ) ;
                $this->fail( $folder ) ;
            }
            catch ( InvalidArgumentException $exception )
            {
                $this->assertStringContainsString( $folder , $exception->getMessage() ) ;
            }
        }

        $this->assertFileDoesNotExist( $this->file() ) ;
    }

    public function testACatalogueThatIsNotThereIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'sheets' ) ;

        $this->exporter()->export( 'sheets' , $this->file() ) ;
    }

    public function testWhatIsToldOfAMediaIsCarriedAndNotThePeople() :void
    {
        $told =
        [
            'alternateName'   => [ 'en' => 'The storm' , 'fr' => 'La tempête' ] ,
            'caption'         => 'At dusk' ,
            'contentLocation' => [ 'geo' => [ 'latitude' => 43.6047 , 'longitude' => 1.4442 ] ] ,
            'copyrightHolder' => 'Example Studio' ,
            'creditText'      => 'Photo : Example Studio' ,
            'dateCreated'     => '2026-07-14T16:45:12+02:00' ,
            'description'     => 'A poster' ,
            'duration'        => 12.5 ,
            'exifData'        => [ [ 'name' => 'make' , 'value' => 'Fictive' ] ] ,
            'expires'         => '2030-01-01T00:00:00.000Z' ,
            'height'          => 600 ,
            'inLanguage'      => 'fr' ,
            'keywords'        => 'storm, lake' ,
            'license'         => 'https://creativecommons.org/licenses/by/4.0/' ,
            'numberOfPages'   => 3 ,
            'peaks'           => [ 0.1 , 0.42 ] ,
            'width'           => 800 ,
        ] ;

        $this->medias->documents =
        [
            $this->media( '1' , 'one' , [ ...$told , 'contributor' => [ 'u7' ] , 'depositedBy' => 'someone' , 'purgeDate' => null , 'contentSize' => 3 , 'uploadDate' => '2027-03-01T10:00:00.000Z' ] ) ,
        ] ;

        $this->exporter()->export( 'posters' , $this->file() ) ;

        $media = (array) ( (array) $this->open( $this->file() )[ 0 ][ 'medias' ] )[ 0 ] ;

        $this->assertEquals( [ ...$told , 'name' => 'Media 1' , 'nature' => 'hosted' , 'provenance' => 'uploaded' , 'encodingFormat' => 'text/plain' , 'sha256' => hash( 'sha256' , 'one' ) ] , $media ) ;

        $keys = array_keys( $media ) ;
        sort( $keys ) ;

        $this->assertSame( $keys , array_keys( $media ) , 'in alphabetical order' ) ;
    }

    public function testThePictureAndTheSubtitlesOfAMediaAreCarried() :void
    {
        $picture   = [ 'role' => 'thumbnail' , 'sha256' => $this->put( 'picture' )   , 'encodingFormat' => 'image/webp' , 'width' => 1280 , 'height' => 720 ] ;
        $subtitles = [ 'role' => 'subtitle'  , 'sha256' => $this->put( 'subtitles' ) , 'encodingFormat' => 'text/vtt'   , 'inLanguage' => 'fr' , 'name' => 'Français' ] ;

        $this->medias->documents =
        [
            $this->media( '1' , 'film' , [ 'companions' => [ $picture , $subtitles ] ] ) ,
            $this->media( '2' , null   , [ 'nature' => 'embedded' , 'embedUrl' => 'https://vimeo.com/76979871' , 'companions' => [ $picture ] ] ) ,
        ] ;

        $export = $this->exporter()->export( 'posters' , $this->file() ) ;

        [ $manifest , $files ] = $this->open( $this->file() ) ;

        $medias = (array) $manifest[ 'medias' ] ;

        $this->assertEqualsCanonicalizing( [ 'film' , 'picture' , 'subtitles' ] , array_values( $files ) ) ;
        $this->assertSame( 3 , $export->files , 'a picture two media share counts once' ) ;
        $this->assertEquals( [ $picture , $subtitles ] , ( (array) $medias[ 0 ] )[ 'companions' ] ) ;
        $this->assertEquals( [ $picture ]              , ( (array) $medias[ 1 ] )[ 'companions' ] ) ;
    }

    public function testAFileTwoMediaShareIsWrittenOnce() :void
    {
        $this->medias->documents = [ $this->media( '1' , 'same' ) , $this->media( '2' , 'same' ) ] ;

        $export = $this->exporter()->export( 'posters' , $this->file() ) ;

        $this->assertSame( [ 2 , 1 ] , [ $export->medias , $export->files ] ) ;
        $this->assertSame( [ 'same' ] , array_values( $this->open( $this->file() )[ 1 ] ) ) ;
    }

    public function testTheUsesTellWhatNamesTheirResourceEverywhere() :void
    {
        $this->link( 'shows' , '812' , 'photos' , '1' , 2 ) ;
        $this->link( 'shows' , '811' , 'poster' , '1' ) ;
        $this->link( 'shows' , '813' , 'poster' , '1' ) ;
        $this->link( 'halls' , '900' , 'plan'   , '1' ) ;
        $this->link( 'halls' , '900' , 'photos' , '2' ) ;
        $this->link( 'gone'  , '901' , 'plan'   , '2' ) ;
        $this->link( 'shows' , '811' , 'poster' , '4' ) ;

        $export = $this->exporter()->export( 'posters' , $this->file() ) ;
        $medias = (array) $this->open( $this->file() )[ 0 ][ 'medias' ] ;

        $this->assertSame
        (
            [
                [ 'resource' => 'shows' , 'property' => 'photos' , 'identifier' => 505     , 'position' => 2 ] ,
                [ 'resource' => 'shows' , 'property' => 'poster' , 'identifier' => 'S-204' , 'position' => 0 ] ,
            ] ,
            ( (array) $medias[ 0 ] )[ 'usages' ]
        ) ;

        $this->assertArrayNotHasKey( 'usages' , (array) $medias[ 1 ] ) ;
        $this->assertSame( [ 2 , 4 ] , [ $export->usages , $export->unidentified ] , 'the use of a media in the trash counts nowhere' ) ;
    }

    public function testWithoutTheLinksNoUseIsTold() :void
    {
        $this->link( 'shows' , '811' , 'poster' , '1' ) ;

        $export = new MediaExporter( $this->catalogues , $this->medias , $this->folders , new Storages( [ 'disk' => $this->storage ] ) )->export( 'posters' , $this->file() ) ;

        $this->assertSame( [ 4 , 0 , 0 ] , [ $export->medias , $export->usages , $export->unidentified ] ) ;
    }

    public function testNothingIsWrittenWhileAFileIsMissing() :void
    {
        $sha256 = hash( 'sha256' , 'two' ) ;

        $this->storage->delete( $sha256 ) ;

        try
        {
            $this->exporter()->export( 'posters' , $this->file() ) ;
            $this->fail( 'a file is missing' ) ;
        }
        catch ( FileException $exception )
        {
            $this->assertStringContainsString( '"2"'   , $exception->getMessage() ) ;
            $this->assertStringContainsString( $sha256 , $exception->getMessage() ) ;
        }

        $this->assertFileDoesNotExist( $this->file() ) ;
    }

    public function testNothingIsWrittenWithoutThePictureOfAMediaNorItsStorageNorItsHash() :void
    {
        $medias =
        [
            $this->media( '1' , 'one' , [ 'companions' => [ [ 'role' => 'thumbnail' , 'sha256' => str_repeat( 'a' , 64 ) ] ] ] ) ,
            $this->media( '1' , 'one' , [ 'storage' => 'gone' ] ) ,
            $this->media( '1' , null ) ,
        ] ;

        foreach ( $medias as $index => $media )
        {
            $this->medias->documents = [ $media ] ;

            try
            {
                $this->exporter()->export( 'posters' , $this->file() ) ;
                $this->fail( 'case ' . $index ) ;
            }
            catch ( FileException )
            {
                $this->assertFileDoesNotExist( $this->file() ) ;
            }
        }
    }

    public function testAFileAlreadyThereIsNeverWrittenOver() :void
    {
        file_put_contents( $this->file() , 'precious' ) ;

        try
        {
            $this->exporter()->export( 'posters' , $this->file() ) ;
            $this->fail( 'the file is there' ) ;
        }
        catch ( FileException $exception )
        {
            $this->assertStringContainsString( 'already there' , $exception->getMessage() ) ;
        }

        $this->assertStringEqualsFile( $this->file() , 'precious' ) ;
    }

    public function testOnlyTheAccountThatWritesTheArchiveReadsIt() :void
    {
        $this->exporter()->export( 'posters' , $this->file() ) ;

        $this->assertSame( 0600 , fileperms( $this->file() ) & 0777 ) ;
    }

    public function testACatalogueTooHeavyForAZipIsRefusedAndTheWayOutTold() :void
    {
        $storage = $this->createStub( Storage::class ) ;

        $storage->method( 'has'  )->willReturn( true ) ;
        $storage->method( 'size' )->willReturn( 3 * 1024 ** 3 ) ;

        try
        {
            $this->exporter( new Storages( [ 'disk' => $storage ] ) )->export( 'posters' , $this->file() ) ;
            $this->fail( '9 GiB' ) ;
        }
        catch ( FileException $exception )
        {
            $this->assertStringContainsString( 'folder by folder' , $exception->getMessage() ) ;
            $this->assertInstanceOf( FileException::class , $exception->getPrevious() ) ;
        }

        $this->assertFileDoesNotExist( $this->file() ) ;
    }

    public function testAnEmptyCatalogueGivesAnArchiveThatHoldsNoMedia() :void
    {
        $this->medias->documents  = [] ;
        $this->folders->documents = [] ;

        $export = $this->exporter()->export( 'posters' , $this->file() ) ;

        [ $manifest , $files ] = $this->open( $this->file() ) ;

        $this->assertSame( [ MediaManifest::VERSION => 1 , MediaManifest::CATALOGUE => 'posters' , MediaManifest::FOLDERS => [] , MediaManifest::MEDIAS => [] ] , $manifest ) ;
        $this->assertSame( [] , $files ) ;
        $this->assertSame( 0  , $export->medias ) ;
    }
}
