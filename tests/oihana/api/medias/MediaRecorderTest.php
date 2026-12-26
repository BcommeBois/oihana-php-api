<?php

namespace tests\oihana\api\medias ;

use Imagick ;
use ImagickPixel ;
use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaFacts ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\MediaTypes ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaPhotoRule ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaSource ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\enums\Arango ;
use oihana\files\enums\SvgThreat ;
use oihana\files\exceptions\FileException ;
use oihana\files\storage\DiskStorage ;


use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\AudioObject ;
use xyz\oihana\schema\medias\DocumentObject ;
use xyz\oihana\schema\medias\ImageObject ;
use xyz\oihana\schema\medias\PdfObject ;
use xyz\oihana\schema\medias\VideoObject ;

use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\files\deleteDirectory ;
use function oihana\files\storage\hashPath ;

/**
 * The only way in of a hosted media : its checks in order, the file stored before the record, the record it writes.
 */
#[CoversClass( MediaRecorder::class )]
final class MediaRecorderTest extends TestCase
{
    use MediaTracksTrait ;

    /**
     * The time of the tests, as `now()` writes it.
     */
    private const string NOW = '2027-01-12T08:30:00.000Z' ;

    private string $directory ;

    private string $root ;

    /**
     * The model of the records, in memory.
     */
    private MediaRecordsModel $model ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'oihana-media-recorder-' . bin2hex( random_bytes( 4 ) ) ;
        $this->root      = $this->directory . '/storage' ;

        mkdir( $this->root , 0777 , true ) ;

        $this->model = new MediaRecordsModel() ;
    }

    protected function tearDown() :void
    {
        if ( is_dir( $this->directory ) )
        {
            deleteDirectory( $this->directory ) ;
        }
    }

    /**
     * The way in, with three catalogues — posters (images), datasheets (PDF and SVG), logos (refuses duplicates) —
     * and one storage on a disk.
     */
    private function recorder( string $duplicates = MediaDuplicates::ALLOW ) :MediaRecorder
    {
        return new MediaRecorder
        (
            new Catalogues
            ([
                new Catalogue( 'posters'    , 'Posters'    , [ 'image/*' ]                           , 4096 , maxPixels : 1000 , duplicates : $duplicates ) ,
                new Catalogue( 'datasheets' , 'Datasheets' , [ 'application/pdf' , 'image/svg+xml' ] , 4096 ) ,
                new Catalogue( 'drafts'     , 'Drafts'     , [ 'application/pdf' ]                   , 4096 , active : false ) ,
            ]) ,
            new Storages( [ 'disk' => new DiskStorage( $this->root ) ] ) ,
            $this->model ,
            fn() => self::NOW
        ) ;
    }

    /**
     * A PNG of the test.
     */
    private function png( int $width = 20 , int $height = 10 , string $name = 'poster.png' , string $color = 'white' ) :string
    {
        $file  = $this->directory . '/' . $name ;
        $image = new Imagick() ;

        $image->newImage( $width , $height , new ImagickPixel( $color ) ) ;
        $image->setImageFormat( 'png' ) ;
        $image->writeImage( $file ) ;

        return $file ;
    }

    /**
     * The SHA-256 hash of a file of the test.
     */
    private static function hash( string $file ) :string
    {
        $hash = hash_file( 'sha256' , $file ) ;

        self::assertIsString( $hash ) ;

        return $hash ;
    }

    /**
     * A file of the test, with a content.
     */
    private function file( string $content , string $name ) :string
    {
        $file = $this->directory . '/' . $name ;
        file_put_contents( $file , $content ) ;

        return $file ;
    }

    /**
     * A small but valid PDF.
     */
    private function pdf() :string
    {
        return $this->file( "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n" , 'sheet.pdf' ) ;
    }

    /**
     * Runs the way in, and returns the reason it refuses the file.
     *
     * @param array<string, mixed> $fields
     */
    private function rejection( string $catalogue , string $file , array $fields = [] ) :string
    {
        try
        {
            $this->recorder()->record( $catalogue , $file , MediaProvenance::UPLOADED , $fields ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            $this->assertSame( $catalogue , $exception->catalogue ) ;
            return $exception->reason ;
        }

        $this->fail( 'The file was not refused.' ) ;
    }

    public function testAnImageEntersWithItsRecord() :void
    {
        $file = $this->png() ;
        $hash = self::hash( $file ) ;

        $reused = true ;

        $media = $this->recorder()->record( 'posters' , $file , MediaProvenance::UPLOADED , [ Schema::NAME => 'Spring fair' ] , reused : $reused ) ;

        $this->assertIsObject( $media ) ;
        $this->assertFalse( $reused , 'a record is written' ) ;

        $record = $this->model->records[ 0 ] ;

        $this->assertSame( 'Spring fair'            , $record[ Schema::NAME            ] ) ;
        $this->assertSame( 'posters'                , $record[ MediaProp::CATALOGUE    ] ) ;
        $this->assertSame( MediaNature::HOSTED      , $record[ MediaProp::NATURE       ] ) ;
        $this->assertSame( MediaProvenance::UPLOADED , $record[ MediaProp::PROVENANCE  ] ) ;
        $this->assertSame( 'disk'                   , $record[ MediaProp::STORAGE      ] ) ;
        $this->assertSame( ImageObject::getSchemaType() , $record[ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( 'image/png'              , $record[ Schema::ENCODING_FORMAT ] ) ;
        $this->assertSame( filesize( $file )        , $record[ Schema::CONTENT_SIZE    ] ) ;
        $this->assertSame( $hash                    , $record[ Schema::SHA256          ] ) ;
        $this->assertSame( 20                       , $record[ Schema::WIDTH           ] ) ;
        $this->assertSame( 10                       , $record[ Schema::HEIGHT          ] ) ;
        $this->assertSame( self::NOW                , $record[ Schema::UPLOAD_DATE     ] ) ;
        $this->assertArrayNotHasKey( Schema::CREATED  , $record , 'the model dates the record' ) ;
        $this->assertArrayNotHasKey( Schema::MODIFIED , $record , 'the model dates the record' ) ;
        $this->assertArrayNotHasKey( MediaProp::SOURCE , $record ) ;

        $this->assertFileEquals( $file , $this->root . '/' . hashPath( $hash ) ) ;
        $this->assertFileExists( $file , 'the file given is left where it was' ) ;
    }

    public function testAPictureEntersWithAFileThatIsNotAnImage() :void
    {
        $file = $this->pdf() ;

        $this->recorder()->record( 'datasheets' , $file , MediaProvenance::GENERATED , thumbnail : $this->png() ) ;

        $record     = $this->model->records[ 0 ] ;
        $companions = $record[ MediaProp::COMPANIONS ] ?? null ;

        $this->assertIsArray( $companions ) ;
        $this->assertCount( 1 , $companions ) ;
        $this->assertIsArray( $companions[ 0 ] ) ;
        $this->assertSame( [ 'thumbnail' , 'image/webp' , 20 , 10 ] , [ $companions[ 0 ][ 'role' ] , $companions[ 0 ][ 'encodingFormat' ] , $companions[ 0 ][ 'width' ] , $companions[ 0 ][ 'height' ] ] ) ;
        $this->assertIsString( $companions[ 0 ][ 'sha256' ] ) ;
        $this->assertFileExists( $this->root . '/' . hashPath( $companions[ 0 ][ 'sha256' ] ) ) ;
        $this->assertSame( [ self::hash( $file ) , filesize( $file ) , 'application/pdf' ] , [ $record[ Schema::SHA256 ] , $record[ Schema::CONTENT_SIZE ] , $record[ Schema::ENCODING_FORMAT ] ] , 'the record is that of the file' ) ;
        $this->assertArrayNotHasKey( Schema::WIDTH , $record ) ;
    }

    public function testThePictureSentWithAnImageIsNotRead() :void
    {
        $this->recorder()->record( 'posters' , $this->png() , MediaProvenance::UPLOADED , thumbnail : $this->pdf() ) ;

        $this->assertArrayNotHasKey( MediaProp::COMPANIONS , $this->model->records[ 0 ] ) ;
    }

    public function testAPictureThatCannotBeUsedLeavesNothing() :void
    {
        try
        {
            $this->recorder()->record( 'datasheets' , $this->pdf() , MediaProvenance::UPLOADED , thumbnail : $this->file( 'a note' , 'note.txt' ) ) ;
            $this->fail( 'The file was not refused.' ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            $this->assertSame( [ MediaRejection::THUMBNAIL , 'datasheets' ] , [ $exception->reason , $exception->catalogue ] ) ;
        }

        $this->assertSame( [] , $this->model->records ) ;
        $this->assertSame( [] , iterator_to_array( new DiskStorage( $this->root )->keys() , false ) ) ;
    }

    public function testWithoutAClockTheUploadDateIsWrittenAsTheModelWritesItsDates() :void
    {
        $recorder = new MediaRecorder
        (
            new Catalogues( [ new Catalogue( 'datasheets' , 'Datasheets' , [ 'application/pdf' ] , 4096 ) ] ) ,
            new Storages( [ 'disk' => new DiskStorage( $this->root ) ] ) ,
            $this->model
        ) ;

        $recorder->record( 'datasheets' , $this->pdf() , MediaProvenance::GENERATED ) ;

        $uploadDate = $this->model->records[ 0 ][ Schema::UPLOAD_DATE ] ;

        $this->assertIsString( $uploadDate ) ;
        $this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/' , $uploadDate ) ;
    }

    public function testADocumentEntersWithoutDimensions() :void
    {
        $this->recorder()->record( 'datasheets' , $this->pdf() , MediaProvenance::GENERATED ) ;

        $record = $this->model->records[ 0 ] ;

        $this->assertSame( 'application/pdf' , $record[ Schema::ENCODING_FORMAT ] ) ;
        $this->assertSame( PdfObject::getSchemaType() , $record[ Schema::ADDITIONAL_TYPE ] , 'a pdf is never called an image' ) ;
        $this->assertSame( MediaProvenance::GENERATED , $record[ MediaProp::PROVENANCE ] ) ;
        $this->assertArrayNotHasKey( Schema::WIDTH  , $record ) ;
        $this->assertArrayNotHasKey( Schema::HEIGHT , $record ) ;
    }

    public function testAnSvgNamedInFullEntersWithTheDimensionsItsFileTells() :void
    {
        $svg = $this->file( '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>' , 'icon.svg' ) ;

        $this->recorder()->record( 'datasheets' , $svg , MediaProvenance::UPLOADED ) ;

        $this->assertSame( 'image/svg+xml' , $this->model->records[ 0 ][ Schema::ENCODING_FORMAT ] ) ;
        $this->assertSame( ImageObject::getSchemaType() , $this->model->records[ 0 ][ Schema::ADDITIONAL_TYPE ] ) ;
        $this->assertSame( 10 , $this->model->records[ 0 ][ Schema::WIDTH  ] ) ;
        $this->assertSame( 10 , $this->model->records[ 0 ][ Schema::HEIGHT ] ) ;
    }

    public function testAnSvgGivesItsShapeAndNothingElseOfAPhoto() :void
    {
        $svg = $this->file( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 246 80"><path d="M0 0h246v80z"/></svg>' , 'logo.svg' ) ;

        // The limit of pixels of the catalogue is far below 246 × 80.
        $recorder = new MediaRecorder
        (
            new Catalogues( [ new Catalogue( 'logos' , 'Logos' , [ 'image/*' , 'image/svg+xml' ] , 4096 , maxPixels : 100 ) ] ) ,
            new Storages( [ 'disk' => new DiskStorage( $this->root ) ] ) ,
            $this->model ,
            fn() => self::NOW
        ) ;

        $recorder->record( 'logos' , $svg , MediaProvenance::UPLOADED , [] , photoData : [ MediaPhotoData::LOCATION => MediaPhotoRule::KEEP , MediaPhotoData::CAMERA => MediaPhotoRule::KEEP ] ) ;

        $record = $this->model->records[ 0 ] ;

        $this->assertSame( [ 246 , 80 ] , [ $record[ Schema::WIDTH ] , $record[ Schema::HEIGHT ] ] ) ;
        $this->assertArrayNotHasKey( Schema::EXIF_DATA        , $record ) ;
        $this->assertArrayNotHasKey( Schema::CONTENT_LOCATION , $record ) ;
    }

    public function testAnSvgThatTellsNoDimensionsEntersWithoutAny() :void
    {
        $svg = $this->file( '<svg xmlns="http://www.w3.org/2000/svg" width="100%" height="100%"><path d="M0 0h9v9z"/></svg>' , 'icon.svg' ) ;

        $this->recorder()->record( 'datasheets' , $svg , MediaProvenance::UPLOADED ) ;

        $this->assertSame( 'image/svg+xml' , $this->model->records[ 0 ][ Schema::ENCODING_FORMAT ] ) ;
        $this->assertArrayNotHasKey( Schema::WIDTH  , $this->model->records[ 0 ] ) ;
        $this->assertArrayNotHasKey( Schema::HEIGHT , $this->model->records[ 0 ] ) ;
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function unsafeDrawings() :array
    {
        return
        [
            'a script'                 => [ '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'                                        , [ SvgThreat::SCRIPT ] ] ,
            'an event and a picture'   => [ '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><image href="https://example.org/a.png"/></svg>'        , [ SvgThreat::EVENT , SvgThreat::EXTERNAL_REFERENCE ] ] ,
            'a drawing cut in the way' => [ '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/>'                    , [ SvgThreat::UNREADABLE ] ] ,
        ] ;
    }

    /**
     * @param list<string> $threats
     */
    #[DataProvider( 'unsafeDrawings' )]
    public function testAnSvgThatDoesMoreThanDrawIsRefusedWithEveryReason( string $content , array $threats ) :void
    {
        try
        {
            $this->recorder()->record( 'datasheets' , $this->file( $content , 'icon.svg' ) , MediaProvenance::UPLOADED ) ;
            $this->fail( 'The file was not refused.' ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            $this->assertSame( MediaRejection::UNSAFE_SVG              , $exception->reason    ) ;
            $this->assertSame( 'datasheets'                            , $exception->catalogue ) ;
            $this->assertSame( [ MediaRecorder::THREATS => $threats ] , $exception->details   ) ;
            $this->assertStringContainsString( implode( ', ' , $threats ) , $exception->getMessage() ) ;
        }

        $this->assertSame( [] , $this->model->records , 'no record is written' ) ;
        $this->assertDirectoryDoesNotExist( $this->root . '/' . dirname( hashPath( hash( 'sha256' , $content ) ) ) , 'nothing is stored' ) ;
    }

    public function testASafeSvgIsStoredAsItCame() :void
    {
        $content = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><style>.a { fill : #22C55E }</style><rect class="a" width="10" height="10"/></svg>' ;

        $this->recorder()->record( 'datasheets' , $this->file( $content , 'icon.svg' ) , MediaProvenance::UPLOADED ) ;

        $this->assertSame( $content , file_get_contents( $this->root . '/' . hashPath( hash( 'sha256' , $content ) ) ) ) ;
    }

    /**
     * The way in of a library that takes texts : docs takes the four of them, notes the plain texts, papers the PDF, the
     * RTF and the Markdown.
     */
    private function texts( ?MediaTypes $types = null ) :MediaRecorder
    {
        return new MediaRecorder
        (
            new Catalogues
            ([
                new Catalogue( 'docs'   , 'Docs'   , [ 'application/json' , 'text/csv' , 'text/markdown' , 'text/plain' ] , 4096 ) ,
                new Catalogue( 'notes'  , 'Notes'  , [ 'text/plain' ]                                                     , 4096 ) ,
                new Catalogue( 'papers' , 'Papers' , [ 'application/pdf' , 'application/rtf' , 'text/markdown' ]          , 4096 ) ,
            ]) ,
            new Storages( [ 'disk' => new DiskStorage( $this->root ) ] ) ,
            $this->model ,
            fn() => self::NOW ,
            types : $types ?? new MediaTypes()
        ) ;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string|null, 3: string|null, 4: string|null}>
     */
    public static function textFiles() :array
    {
        $script = "# Notes\n\n```js\nimport { a } from 'b' ;\nconst x = () => 1 ;\nexport default x ;\n```\n" ;
        $page   = "Example :\n<!DOCTYPE html>\n<html><body><script>alert(1)</script></body></html>\n" ;
        $cities = "name;city\nPaul;Lyon\nAnne;Brest\n" ;

        return
        [
            'a Markdown that holds a script'            => [ 'docs'   , $script                , 'README.md'  , null       , 'text/markdown'    ] ,
            'a Markdown that holds a page'              => [ 'docs'   , $page                  , 'README.md'  , null       , 'text/markdown'    ] ,
            'a note that holds a script'                => [ 'docs'   , $script                , 'notes.txt'  , null       , 'text/plain'       ] ,
            'a note with commas'                        => [ 'docs'   , "a,b,c\nd,e,f\ng,h,i\n" , 'notes.txt'  , null       , 'text/plain'       ] ,
            'a CSV with semicolons'                     => [ 'docs'   , $cities                , 'cities.csv' , null       , 'text/csv'         ] ,
            'a CSV in UTF-16'                           => [ 'docs'   , "\xFF\xFE" . mb_convert_encoding( $cities , 'UTF-16LE' , 'UTF-8' ) , 'cities.csv' , null , 'text/csv' ] ,
            'a JSON cut short'                          => [ 'docs'   , "{ \"a\" : 1 , \n"     , 'data.json'  , null       , 'application/json' ] ,
            'the name of the record, without an extension' => [ 'docs' , $script               , 'README.md'  , 'README'   , 'text/markdown'    ] ,
            'the name of the record, for a file without a name' => [ 'docs' , $script          , null         , 'notes.md' , 'text/markdown'    ] ,
            'the name of the record, for a file without an extension' => [ 'docs' , $script    , 'blob'       , 'notes.md' , 'text/markdown'    ] ,
            'a catalogue of plain texts'                => [ 'notes'  , "# Notes\n"            , 'notes.md'   , null       , 'text/plain'       ] ,
            'a script in a catalogue of plain texts'    => [ 'notes'  , $script                , 'README.md'  , null       , null               ] ,
            'a script without a name'                   => [ 'docs'   , $script                , null         , null       , null               ] ,
            'a script under its own name'               => [ 'docs'   , $script                , 'index.js'   , null       , null               ] ,
            'a page under its own name'                 => [ 'docs'   , $page                  , 'page.html'  , null       , null               ] ,
            'a page named as a CSV'                     => [ 'docs'   , $page                  , 'cities.csv' , null       , null               ] ,
            'bytes named as a Markdown'                 => [ 'docs'   , "# Notes\n\x00\x01\x02" , 'notes.md'  , null       , null               ] ,
            'an RTF'                                    => [ 'papers' , "{\\rtf1\\ansi Hello}\n" , 'letter.rtf' , null      , 'application/rtf'  ] ,
            'an RTF named as a Markdown'                => [ 'papers' , "{\\rtf1\\ansi Hello}\n" , 'letter.md'  , null      , 'application/rtf'  ] ,
            'a PDF named as a Markdown'                 => [ 'papers' , "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer<<>>\n%%EOF\n" , 'sheet.md' , null , 'application/pdf' ] ,
        ] ;
    }

    /**
     * @param string|null $filename The name of the file where it comes from.
     * @param string|null $name     The name of the record.
     * @param string|null $expected The type of the record ; null for a file refused for its type.
     */
    #[DataProvider( 'textFiles' )]
    public function testTheNameOfATextTellsItsTypeWhenItsCatalogueTakesIt( string $catalogue , string $content , ?string $filename , ?string $name , ?string $expected ) :void
    {
        $fields = $name === null ? [] : [ Schema::NAME => $name ] ;
        $reason = null ;

        try
        {
            $this->texts()->record( $catalogue , $this->file( $content , 'upload' ) , MediaProvenance::UPLOADED , $fields , filename : $filename ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            $reason = $exception->reason ;
        }

        $this->assertSame( $expected === null ? MediaRejection::TYPE_NOT_ALLOWED : null , $reason ) ;
        $this->assertSame( $expected , $this->model->records[ 0 ][ Schema::ENCODING_FORMAT ] ?? null ) ;
        $this->assertSame( $expected === null ? null : $name , $this->model->records[ 0 ][ Schema::NAME ] ?? null , 'the name of the file is not kept' ) ;

        if ( $expected !== null && $expected !== 'application/pdf' )
        {
            $this->assertSame( DocumentObject::getSchemaType() , $this->model->records[ 0 ][ Schema::ADDITIONAL_TYPE ] ?? null ) ;
        }
    }

    public function testTheNameTellsATypeOnlyWhenTheMediaLibraryAndThePropertyTakeIt() :void
    {
        $file   = $this->file( "# Notes\n" , 'upload' ) ;
        $typeOf = fn( MediaRecorder $recorder , array $mimeTypes ) :mixed => $recorder->record( 'docs' , $file , MediaProvenance::UPLOADED , filename : 'notes.md' , mimeTypes : $mimeTypes )->{ Schema::ENCODING_FORMAT } ;

        $this->assertSame( 'text/markdown' , $typeOf( $this->texts() , [] ) ) ;
        $this->assertSame( 'text/markdown' , $typeOf( $this->texts() , [ 'text/plain' , 'text/markdown' ] ) ) ;
        $this->assertSame( 'text/plain'    , $typeOf( $this->texts() , [ 'text/plain' ] ) , 'the property takes no Markdown' ) ;
        $this->assertSame( 'text/plain'    , $typeOf( $this->texts( MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'text/plain' ] ] , [] ) ) , [] ) , 'the instance neither' ) ;
    }

    /**
     * The way in of a library that takes sounds and videos : both, each alone, and pictures.
     */
    private function films( ?MediaTypes $types = null ) :MediaRecorder
    {
        return new MediaRecorder
        (
            new Catalogues
            ([
                new Catalogue( 'films'  , 'Films'  , [ 'audio/*' , 'video/*' ] , 4096 ) ,
                new Catalogue( 'sounds' , 'Sounds' , [ 'audio/*' ]             , 4096 ) ,
                new Catalogue( 'videos' , 'Videos' , [ 'video/*' ]             , 4096 ) ,
                new Catalogue( 'photos' , 'Photos' , [ 'image/*' ]             , 4096 , maxPixels : 1000 ) ,
            ]) ,
            new Storages( [ 'disk' => new DiskStorage( $this->root ) ] ) ,
            $this->model ,
            fn() => self::NOW ,
            types : $types ?? new MediaTypes()
        ) ;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string|null}>
     */
    public static function trackFiles() :array
    {
        return
        [
            'a voice in an MP4'                           => [ 'films'  , self::mp4File( 'isom' , 'soun' )                    , 'audio/mp4'  ] ,
            'a voice in an MP4 in pieces'                 => [ 'films'  , self::mp4File( 'iso5' , 'soun' )                    , 'audio/mp4'  ] ,
            'a voice in a WebM'                           => [ 'films'  , self::webmFile( 2 )                                 , 'audio/webm' ] ,
            'an M4A of Apple'                             => [ 'films'  , self::mp4File( 'M4A ' , 'soun' )                    , 'audio/mp4'  ] ,
            'an M4V of Apple'                             => [ 'films'  , self::mp4File( 'M4V ' , 'vide' , 'soun' )           , 'video/mp4'  ] ,
            'a film in an MP4'                            => [ 'films'  , self::mp4File( 'isom' , 'vide' , 'soun' )           , 'video/mp4'  ] ,
            'a film in a WebM'                            => [ 'films'  , self::webmFile( 1 , 2 )                             , 'video/webm' ] ,
            'an MP4 that is cut'                          => [ 'films'  , substr( self::mp4File( 'isom' , 'soun' ) , 0 , -4 ) , 'video/mp4'  ] ,
            'a voice in an MP4, in a catalogue of sounds' => [ 'sounds' , self::mp4File( 'isom' , 'soun' )                    , 'audio/mp4'  ] ,
            'a voice in a WebM, in a catalogue of sounds' => [ 'sounds' , self::webmFile( 2 )                                 , 'audio/webm' ] ,
            'a film in an MP4, in a catalogue of sounds'  => [ 'sounds' , self::mp4File( 'isom' , 'vide' , 'soun' )           , null         ] ,
            'a film in a WebM, in a catalogue of sounds'  => [ 'sounds' , self::webmFile( 1 , 2 )                             , null         ] ,
            'a voice in an MP4, in a catalogue of videos' => [ 'videos' , self::mp4File( 'isom' , 'soun' )                    , 'video/mp4'  ] ,
            'a voice in a WebM, in a catalogue of videos' => [ 'videos' , self::webmFile( 2 )                                 , 'video/webm' ] ,
            'an M4A, in a catalogue of videos'            => [ 'videos' , self::mp4File( 'M4A ' , 'soun' )                    , null         ] ,
            'a voice, in a catalogue of pictures'         => [ 'photos' , self::webmFile( 2 )                                 , null         ] ,
        ] ;
    }

    /**
     * @param string|null $expected The type of the record ; null for a file refused for its type.
     */
    #[DataProvider( 'trackFiles' )]
    public function testTheTracksOfAFileTellASoundWhenItsCatalogueTakesIt( string $catalogue , string $content , ?string $expected ) :void
    {
        $reason = null ;

        try
        {
            $this->films()->record( $catalogue , $this->file( $content , 'upload' ) , MediaProvenance::UPLOADED , filename : 'film.mp4' ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            $reason = $exception->reason ;
        }

        $class = match ( true )
        {
            $expected === null                        => null ,
            str_starts_with( $expected , 'audio/' )   => AudioObject::getSchemaType() ,
            default                                   => VideoObject::getSchemaType() ,
        } ;

        $this->assertSame( $expected === null ? MediaRejection::TYPE_NOT_ALLOWED : null , $reason ) ;
        $this->assertSame( $expected , $this->model->records[ 0 ][ Schema::ENCODING_FORMAT ] ?? null ) ;
        $this->assertSame( $class , $this->model->records[ 0 ][ Schema::ADDITIONAL_TYPE ] ?? null ) ;
    }

    public function testTheTracksTellATypeOnlyWhenTheMediaLibraryAndThePropertyTakeIt() :void
    {
        $file = $this->file( self::webmFile( 2 ) , 'upload' ) ;

        $typeOf = function( MediaRecorder $recorder , string ...$mimeTypes ) use ( $file ) :mixed
        {
            $recorder->record( 'films' , $file , MediaProvenance::UPLOADED , mimeTypes : array_values( $mimeTypes ) ) ;

            return $this->model->records[ array_key_last( $this->model->records ) ][ Schema::ENCODING_FORMAT ] ?? null ;
        } ;

        $this->assertSame( 'audio/webm' , $typeOf( $this->films() ) ) ;
        $this->assertSame( 'audio/webm' , $typeOf( $this->films() , 'audio/*' ) ) ;
        $this->assertSame( 'video/webm' , $typeOf( $this->films() , 'video/*' ) , 'the property takes no sound' ) ;
        $this->assertSame( 'video/webm' , $typeOf( $this->films( MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'video/*' ] ] , [] ) ) ) , 'the instance neither' ) ;
    }

    /**
     * A sound has no size : what the sender tells of one is left aside, as for any sound.
     */
    public function testAVoiceKeepsWhatIsToldOfASound() :void
    {
        $facts = new MediaFacts( [ Schema::DURATION => 14.2 , Schema::WIDTH => 640 , Schema::HEIGHT => 480 ] ) ;

        $this->films()->record( 'films' , $this->file( self::mp4File( 'isom' , 'soun' ) , 'upload' ) , MediaProvenance::UPLOADED , facts : $facts ) ;

        $this->assertSame( 14.2 , $this->model->records[ 0 ][ Schema::DURATION ] ?? null ) ;
        $this->assertArrayNotHasKey( Schema::WIDTH , $this->model->records[ 0 ] ) ;
    }

    public function testTheIdentityAtTheSourceIsKept() :void
    {
        $source =
        [
            MediaSource::NAME          => 'old-library' ,
            MediaSource::IDENTIFIER    => 'a-12' ,
            MediaSource::DATE_MODIFIED => '2026-12-01T10:00:00+00:00' ,
            MediaSource::CHECKSUM      => 'abc' ,
        ] ;

        $this->recorder()->record( 'posters' , $this->png() , MediaProvenance::HARVESTED , source : $source ) ;

        $this->assertSame( $source , $this->model->records[ 0 ][ MediaProp::SOURCE ] ) ;
    }

    public function testAnUnknownCatalogueIsRefused() :void
    {
        $this->assertSame( MediaRejection::UNKNOWN_CATALOGUE , $this->rejection( 'invoices' , $this->pdf() ) ) ;
    }

    public function testAnArchivedCatalogueTakesNoNewMedia() :void
    {
        $this->assertSame( MediaRejection::ARCHIVED_CATALOGUE , $this->rejection( 'drafts' , $this->pdf() ) ) ;
        $this->assertSame( [] , $this->model->records ) ;
    }

    public function testAnEmptyFileIsRefused() :void
    {
        $this->assertSame( MediaRejection::EMPTY , $this->rejection( 'datasheets' , $this->file( '' , 'empty.pdf' ) ) ) ;
    }

    public function testAFileTooLargeIsRefusedBeforeBeingRead() :void
    {
        $this->assertSame( MediaRejection::TOO_LARGE , $this->rejection( 'datasheets' , $this->file( str_repeat( 'a' , 4097 ) , 'large.pdf' ) ) ) ;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function typesNotAllowed() :array
    {
        return
        [
            'text named as a pdf'         => [ 'datasheets' , 'just some text'                                                               , 'sheet.pdf'  ] ,
            'html named as a png'         => [ 'posters'    , '<!DOCTYPE html><html><body>hi</body></html>'                                   , 'poster.png' ] ,
            'an svg in a catalogue image/*' => [ 'posters'  , '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>'           , 'poster.svg' ] ,
        ] ;
    }

    public function testATypeTheMediaLibraryNoLongerTakesIsRefusedWhateverTheCatalogueSays() :void
    {
        $recorder = new MediaRecorder
        (
            new Catalogues( [ new Catalogue( 'datasheets' , 'Datasheets' , [ 'application/pdf' , 'text/plain' ] , 4096 ) ] ) ,
            new Storages( [ 'disk' => new DiskStorage( $this->root ) ] ) ,
            $this->model ,
            types : MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'application/pdf' ] ] , [] )
        ) ;

        try
        {
            $recorder->record( 'datasheets' , $this->file( 'just some text' , 'notes.txt' ) , MediaProvenance::UPLOADED ) ;
            $this->fail( 'The file was not refused.' ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            $this->assertSame( MediaRejection::TYPE_NOT_ALLOWED , $exception->reason ) ;
            $this->assertStringContainsString( 'media library' , $exception->getMessage() ) ;
        }

        $this->assertSame( 'application/pdf' , $recorder->record( 'datasheets' , $this->pdf() , MediaProvenance::UPLOADED )->{ Schema::ENCODING_FORMAT } ) ;
    }

    #[DataProvider( 'typesNotAllowed' )]
    public function testATypeTheCatalogueDoesNotTakeIsRefused( string $catalogue , string $content , string $name ) :void
    {
        $this->assertSame( MediaRejection::TYPE_NOT_ALLOWED , $this->rejection( $catalogue , $this->file( $content , $name ) ) ) ;
    }

    public function testAnImageWithTooManyPixelsIsRefused() :void
    {
        $this->assertSame( MediaRejection::TOO_MANY_PIXELS , $this->rejection( 'posters' , $this->png( 40 , 30 ) ) ) ;
    }

    /**
     * A PNG of 0 × 0 pixel : its content says an image, its dimensions cannot be read.
     */
    public function testAnImageThatCannotBeMeasuredIsRefused() :void
    {
        $header = 'IHDR' . pack( 'N' , 0 ) . pack( 'N' , 0 ) . "\x08\x02\x00\x00\x00" ;
        $empty  = "\x89PNG\r\n\x1a\n" . pack( 'N' , 13 ) . $header . pack( 'N' , crc32( $header ) ) ;

        $this->assertSame( MediaRejection::UNREADABLE_IMAGE , $this->rejection( 'posters' , $this->file( $empty , 'empty.png' ) ) ) ;
    }

    public function testAFileIsCheckedWithoutBeingWritten() :void
    {
        $file  = $this->png() ;
        $entry = $this->recorder()->check( 'posters' , $file ) ;

        $this->assertSame
        (
            [ 'image/png' , filesize( $file ) , self::hash( $file ) , [ 20 , 10 ] , null ] ,
            [ $entry->mimeType , $entry->size , $entry->sha256 , $entry->dimensions , $entry->existing ]
        ) ;
        $this->assertSame( [] , $this->model->records ) ;
        $this->assertSame( [] , array_diff( scandir( $this->root ) ?: [] , [ '.' , '..' ] ) , 'nothing is stored' ) ;
        $this->assertNull( $this->recorder()->check( 'datasheets' , $this->pdf() )->dimensions ) ;
    }

    public function testTheCheckRefusesWhatTheWayInRefuses() :void
    {
        $files =
        [
            'empty'     => [ 'posters'    , $this->file( '' , 'empty.png' ) ] ,
            'heavy'     => [ 'posters'    , $this->file( str_repeat( 'a' , 5000 ) , 'heavy.png' ) ] ,
            'type'      => [ 'posters'    , $this->pdf() ] ,
            'pixels'    => [ 'posters'    , $this->png( 200 , 100 , 'large.png' ) ] ,
            'unsafe'    => [ 'datasheets' , $this->file( '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>' , 'unsafe.svg' ) ] ,
            'archived'  => [ 'drafts'     , $this->pdf() ] ,
            'catalogue' => [ 'unknown'    , $this->pdf() ] ,
        ] ;

        foreach ( $files as $case => [ $catalogue , $file ] )
        {
            try
            {
                $this->recorder()->check( $catalogue , $file ) ;
                $this->fail( sprintf( 'The check lets in "%s".' , $case ) ) ;
            }
            catch ( MediaRejectedException $exception )
            {
                $this->assertSame( $this->rejection( $catalogue , $file ) , $exception->reason , $case ) ;
            }
        }
    }

    public function testTheCheckFollowsTheRuleOfTheDuplicates() :void
    {
        $file = $this->png() ;

        $this->recorder()->record( 'posters' , $file , MediaProvenance::UPLOADED ) ;

        $this->assertNull( $this->recorder()->check( 'posters' , $file )->existing , 'allow : a second record' ) ;
        $this->assertNotNull( $this->recorder( MediaDuplicates::REUSE )->check( 'posters' , $file )->existing ) ;
        $this->assertNull( $this->recorder( MediaDuplicates::REUSE )->check( 'posters' , $file , closedIn : '100' )->existing , 'a closed folder has its own' ) ;

        try
        {
            $this->recorder( MediaDuplicates::REFUSE )->check( 'posters' , $file ) ;
            $this->fail( 'A duplicate is refused.' ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            $this->assertSame( MediaRejection::DUPLICATE , $exception->reason ) ;
        }

        $this->assertCount( 1 , $this->model->records ) ;
    }

    public function testTheCheckReadsThePictureOfAFileThatIsNotAnImage() :void
    {
        $broken = $this->file( 'no picture' , 'broken.png' ) ;

        $this->assertSame( 'image/png'       , $this->recorder()->check( 'posters'    , $this->png() , thumbnail : $broken )->mimeType , 'an image needs none' ) ;
        $this->assertSame( 'application/pdf' , $this->recorder()->check( 'datasheets' , $this->pdf() , thumbnail : $this->png() )->mimeType ) ;
        $this->assertSame( [] , array_diff( scandir( $this->root ) ?: [] , [ '.' , '..' ] ) , 'nothing is stored' ) ;

        try
        {
            $this->recorder()->check( 'datasheets' , $this->pdf() , thumbnail : $broken ) ;
            $this->fail( 'A picture that cannot be used refuses the file.' ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            $this->assertSame( MediaRejection::THUMBNAIL , $exception->reason ) ;
        }
    }

    public function testTheCheckReadsTheNameOfAText() :void
    {
        $file = $this->file( "# Title\n\nA text.\n" , 'upload' ) ;

        $this->assertSame( 'text/markdown' , $this->texts()->check( 'docs' , $file , 'readme.md' )->mimeType ) ;
    }

    public function testNothingIsStoredWhenAFileIsRefused() :void
    {
        $this->rejection( 'posters' , $this->png( 40 , 30 ) ) ;

        $this->assertSame( [] , $this->model->records ) ;
        $this->assertSame( [ '.' , '..' ] , scandir( $this->root ) ) ;
    }

    public function testTheFileIsStoredOnceForTwoRecords() :void
    {
        $file = $this->png() ;

        $this->recorder()->record( 'posters' , $file , MediaProvenance::UPLOADED ) ;
        $this->recorder()->record( 'posters' , $file , MediaProvenance::UPLOADED ) ;

        $this->assertCount( 2 , $this->model->records ) ;
        $this->assertSame( $this->model->records[ 0 ][ Schema::SHA256 ] , $this->model->records[ 1 ][ Schema::SHA256 ] ) ;
        $this->assertSame( [] , $this->model->lists , 'the rule allow looks for nothing' ) ;
    }

    public function testTheRuleReuseReturnsTheRecordThatHoldsTheFile() :void
    {
        $file = $this->png() ;

        $firstReused  = true ;
        $secondReused = false ;

        $first  = $this->recorder( MediaDuplicates::REUSE )->record( 'posters' , $file , MediaProvenance::UPLOADED , reused : $firstReused  ) ;
        $second = $this->recorder( MediaDuplicates::REUSE )->record( 'posters' , $file , MediaProvenance::UPLOADED , reused : $secondReused ) ;

        $this->assertCount( 1 , $this->model->records ) ;
        $this->assertEquals( $first , $second ) ;
        $this->assertFalse( $firstReused ) ;
        $this->assertTrue( $secondReused ) ;
    }

    public function testTheRuleReuseReturnsOnlyARecordThatMayBeReused() :void
    {
        $file     = $this->png() ;
        $recorder = $this->recorder( MediaDuplicates::REUSE ) ;
        $reused   = true ;
        $first    = $recorder->record( 'posters' , $file , MediaProvenance::UPLOADED ) ;
        $second   = $recorder->record( 'posters' , $file , MediaProvenance::UPLOADED , reused : $reused , reusable : static fn( string $key ) :bool => false ) ;

        $this->assertIsObject( $first ) ;
        $this->assertIsObject( $second ) ;
        $this->assertFalse( $reused , 'a new record' ) ;
        $this->assertNotSame( $first->_key , $second->_key ) ;
        $this->assertSame( $first->sha256 , $second->sha256 , 'the same file' ) ;

        $third = $recorder->record( 'posters' , $file , MediaProvenance::UPLOADED , reused : $reused , reusable : static fn( string $key ) :bool => $key === $second->_key ) ;

        $this->assertIsObject( $third ) ;
        $this->assertTrue( $reused ) ;
        $this->assertSame( $second->_key , $third->_key , 'the one that may be, whatever its place' ) ;
        $this->assertCount( 2 , $this->model->records ) ;
    }

    public function testTheRuleReuseStoresAgainAFileThatWentMissing() :void
    {
        $file = $this->png() ;
        $hash = self::hash( $file ) ;

        $this->recorder( MediaDuplicates::REUSE )->record( 'posters' , $file , MediaProvenance::UPLOADED ) ;

        new DiskStorage( $this->root )->delete( $hash ) ;

        $this->recorder( MediaDuplicates::REUSE )->record( 'posters' , $file , MediaProvenance::UPLOADED ) ;

        $this->assertFileExists( $this->root . '/' . hashPath( $hash ) ) ;
    }

    public function testTheRuleRefuseRefusesTheSecondEntry() :void
    {
        $file = $this->png() ;

        $this->recorder( MediaDuplicates::REFUSE )->record( 'posters' , $file , MediaProvenance::UPLOADED ) ;

        $this->expectException( MediaRejectedException::class ) ;

        try
        {
            $this->recorder( MediaDuplicates::REFUSE )->record( 'posters' , $file , MediaProvenance::UPLOADED ) ;
        }
        catch ( MediaRejectedException $exception )
        {
            $this->assertSame( MediaRejection::DUPLICATE , $exception->reason ) ;
            $this->assertCount( 1 , $this->model->records ) ;
            throw $exception ;
        }
    }

    public function testADuplicateIsLookedForInItsCatalogueByItsHash() :void
    {
        $file = $this->png() ;

        $this->recorder( MediaDuplicates::REUSE )->record( 'posters' , $file , MediaProvenance::UPLOADED ) ;

        $binds = (array) $this->model->lists[ 0 ][ Arango::BINDS ] ;

        $this->assertSame( 'posters' , $binds[ MediaRecorder::BIND_CATALOGUE ] ) ;
        $this->assertSame( self::hash( $file ) , $binds[ MediaRecorder::BIND_SHA256 ] ) ;
        $this->assertSame( 1 , $this->model->lists[ 0 ][ Arango::LIMIT ] ) ;
    }

    public function testARecordInTheTrashIsNotADuplicate() :void
    {
        $file = $this->png() ;

        $this->recorder( MediaDuplicates::REFUSE )->record( 'posters' , $file , MediaProvenance::UPLOADED ) ;

        $this->model->records[ 0 ][ MediaProp::TRASHED ] = '2027-01-12T09:30:00.000Z' ;

        $reused = true ;

        $this->recorder( MediaDuplicates::REFUSE )->record( 'posters' , $file , MediaProvenance::UPLOADED , reused : $reused ) ;

        $this->assertCount( 2 , $this->model->records ) ;
        $this->assertFalse( $reused ) ;
        $this->assertContains( mediaTrashCondition() , (array) $this->model->lists[ 0 ][ Arango::CONDITIONS ] ) ;
    }

    public function testTheFileStaysStoredWhenTheRecordFails() :void
    {
        $file = $this->png() ;

        $this->model->fails = true ;

        try
        {
            $this->recorder()->record( 'posters' , $file , MediaProvenance::UPLOADED ) ;
            $this->fail( 'The record was written.' ) ;
        }
        catch ( \RuntimeException $exception )
        {
            $this->assertSame( 'The database is down.' , $exception->getMessage() ) ;
        }

        $this->assertFileExists( $this->root . '/' . hashPath( self::hash( $file ) ) ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function computedFields() :array
    {
        return
        [
            'the hash'       => [ [ Schema::SHA256 => 'abc' ] ] ,
            'the catalogue'  => [ [ MediaProp::CATALOGUE => 'datasheets' ] ] ,
            'the companions' => [ [ MediaProp::COMPANIONS => [ [ Schema::SHA256 => 'abc' ] ] ] ] ,
            'the storage'    => [ [ MediaProp::STORAGE => 'elsewhere' ] ] ,
            'the width'      => [ [ Schema::WIDTH => 1 ] ] ,
            'the duration'   => [ [ Schema::DURATION => 12.5 ] ] ,
            'the pages'      => [ [ Schema::NUMBER_OF_PAGES => 3 ] ] ,
            'the waveform'   => [ [ MediaProp::PEAKS => [ 0.5 ] ] ] ,
            'the key'        => [ [ Schema::_KEY => '42' ] ] ,
            'the type'       => [ [ Schema::ADDITIONAL_TYPE => 'https://schema.oihana.xyz/ImageObject' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'computedFields' )]
    public function testTheFieldsCannotWriteWhatIsMeasured( array $fields ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->recorder()->record( 'posters' , $this->png() , MediaProvenance::UPLOADED , $fields ) ;
    }

    /**
     * What the sender tells is written for the type read in the file, and never over the size measured in an image.
     */
    public function testWhatIsToldOfAFileIsWrittenForItsType() :void
    {
        $facts = new MediaFacts( [ 'duration' => 12.5 , 'height' => 9999 , 'numberOfPages' => 3 , 'peaks' => [ 0.5 ] , 'width' => 9999 ] ) ;

        $this->recorder()->record( 'posters'    , $this->png() , MediaProvenance::UPLOADED , facts : $facts ) ;
        $this->recorder()->record( 'datasheets' , $this->pdf() , MediaProvenance::UPLOADED , facts : $facts ) ;

        [ $poster , $sheet ] = $this->model->records ;

        $this->assertSame( [ 20 , 10 ] , [ $poster[ Schema::WIDTH ] ?? null , $poster[ Schema::HEIGHT ] ?? null ] , 'measured' ) ;
        $this->assertSame( [] , array_intersect( [ 'duration' , 'numberOfPages' , 'peaks' ] , array_keys( $poster ) ) ) ;
        $this->assertSame( 3 , $sheet[ Schema::NUMBER_OF_PAGES ] ?? null ) ;
        $this->assertSame( [] , array_intersect( [ 'duration' , 'height' , 'peaks' , 'width' ] , array_keys( $sheet ) ) ) ;
    }

    public function testAnUnknownProvenanceIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->recorder()->record( 'posters' , $this->png() , 'copied' ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreadableSources() :array
    {
        return
        [
            'no name'        => [ [ MediaSource::IDENTIFIER => 'a-12' ] ] ,
            'no identifier'  => [ [ MediaSource::NAME => 'old-library' ] ] ,
            'an empty name'  => [ [ MediaSource::NAME => ' ' , MediaSource::IDENTIFIER => 'a-12' ] ] ,
            'an unknown key' => [ [ MediaSource::NAME => 'old-library' , MediaSource::IDENTIFIER => 'a-12' , 'url' => 'x' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $source
     */
    #[DataProvider( 'unreadableSources' )]
    public function testAnUnreadableSourceIsRefused( array $source ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->recorder()->record( 'posters' , $this->png() , MediaProvenance::HARVESTED , source : $source ) ;
    }

    public function testAMissingFileThrows() :void
    {
        $this->expectException( FileException::class ) ;

        $this->recorder()->record( 'posters' , $this->directory . '/missing.png' , MediaProvenance::UPLOADED ) ;
    }

    public function testACatalogueWithoutStorageIsRefusedBeforeTheFileIsRead() :void
    {
        $recorder = new MediaRecorder
        (
            new Catalogues( [ new Catalogue( 'datasheets' , 'Datasheets' , [ 'application/pdf' ] , 4096 ) ] ) ,
            new Storages() ,
            $this->model
        ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $recorder->record( 'datasheets' , $this->directory . '/missing.pdf' , MediaProvenance::UPLOADED ) ;
    }

    /**
     * Lets a PDF in a catalogue that publishes its files at once, and returns what is written of its publication.
     *
     * @param array<string, mixed> $fields
     *
     * @return array{0: mixed, 1: mixed}
     */
    private function publishedAtOnce( string $provenance , array $fields = [] ) :array
    {
        $recorder = new MediaRecorder
        (
            new Catalogues( [ new Catalogue( 'leaflets' , 'Leaflets' , [ 'application/pdf' ] , 4096 , public : true , autoPublish : true ) ] ) ,
            new Storages( [ 'disk' => new DiskStorage( $this->root ) ] ) ,
            $this->model ,
            fn() => self::NOW
        ) ;

        $media = $recorder->record( 'leaflets' , $this->pdf() , $provenance , $fields ) ;

        $this->assertIsObject( $media ) ;

        return [ $media->{ Schema::DATE_PUBLISHED } ?? null , $media->{ MediaProp::PUBLISHED_BY } ?? null ] ;
    }

    public function testAFileIsPublishedAsItEntersByItsAuthor() :void
    {
        $this->assertSame( [ self::NOW , '73012' ] , $this->publishedAtOnce( MediaProvenance::UPLOADED  , [ Schema::AUTHOR => '73012' ] ) ) ;
        $this->assertSame( [ self::NOW , null    ] , $this->publishedAtOnce( MediaProvenance::HARVESTED ) , 'a service' ) ;
    }

    /**
     * It comes from someone without an account : a person publishes it after having seen it.
     */
    public function testAFileReceivedByAShareLinkIsNeverPublishedAsItEnters() :void
    {
        $this->assertSame( [ null , null ] , $this->publishedAtOnce( MediaProvenance::DEPOSITED , [ Schema::AUTHOR => '73012' ] ) ) ;
    }

    public function testAFileThatCannotBePublishedEntersUnpublished() :void
    {
        $this->assertSame( [ null , null ] , $this->publishedAtOnce( MediaProvenance::UPLOADED , [ MediaProp::CLOSED_IN => '100'        ] ) , 'a closed folder' ) ;
        $this->assertSame( [ null , null ] , $this->publishedAtOnce( MediaProvenance::UPLOADED , [ Schema::EXPIRES      => '2001-01-01' ] ) , 'its rights have ended' ) ;
    }

    public function testACallerNeverTellsThePublication() :void
    {
        foreach ( [ Schema::DATE_PUBLISHED , MediaProp::PUBLISHED_BY ] as $field )
        {
            try
            {
                $this->recorder()->record( 'datasheets' , $this->pdf() , MediaProvenance::UPLOADED , [ $field => self::NOW ] ) ;
                $this->fail( $field ) ;
            }
            catch ( InvalidArgumentException $exception )
            {
                $this->assertStringContainsString( $field , $exception->getMessage() ) ;
            }
        }

        $this->assertSame( [] , $this->model->records ) ;
    }
}
