<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaExifData ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaPhotoRule ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * What the way in keeps of the data a photo tells of itself : as its catalogue and the sending say, never in a file
 * that is not a photo, never over what the caller gives ; and the dimensions of the photo turned upright.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaRecorder::class )]
final class MediaRecorderPhotoDataTest extends TestCase
{
    use PhotoFixtureTrait ;

    private string $directory ;

    private MediaRecordsModel $model ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/oihana-media-photo-' . bin2hex( random_bytes( 4 ) ) ;

        mkdir( $this->directory . '/storage' , 0777 , true ) ;

        $this->model = new MediaRecordsModel() ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Sends a file into a catalogue of photos, and returns the record written.
     *
     * @param array<string, string> $rules    The `photoData` of the catalogue.
     * @param array<mixed, mixed>   $choices  The choices of the sending.
     * @param array<string, mixed>  $fields   The properties the caller gives.
     * @param string|null           $timezone The timezone of the way in ; the one of PHP when null.
     * @param array<string, string> $property The `photoData` of the property the file is sent through.
     *
     * @return array<string, mixed>
     */
    private function record( string $file , array $rules = [] , array $choices = [] , array $fields = [] , ?string $timezone = null , array $property = [] ) :array
    {
        $recorder = new MediaRecorder
        (
            new Catalogues
            ([
                new Catalogue( 'sites' , 'Sites' , [ 'image/*' , 'image/svg+xml' ] , 1048576 , maxPixels : 1000000 , photoData : $rules ) ,
            ]) ,
            new Storages( [ 'disk' => new DiskStorage( $this->directory . '/storage' ) ] ) ,
            $this->model ,
            timezone : $timezone
        ) ;

        $recorder->record( catalogue : 'sites' , file : $file , provenance : MediaProvenance::UPLOADED , fields : $fields , photoData : $choices , photoRules : $property ) ;

        $record = end( $this->model->records ) ;

        $this->assertIsArray( $record ) ;

        return $record ;
    }

    public function testACatalogueThatSaysNothingKeepsEverythingButThePosition() :void
    {
        $record = $this->record( self::phonePhoto( $this->directory ) ) ;

        $this->assertSame( '2026-05-14T10:32:07+02:00' , $record[ Schema::DATE_CREATED ] ) ;
        $this->assertSame( 'Façade nord'     , $record[ Schema::CAPTION  ] ) ;
        $this->assertSame( 'cladding, larch' , $record[ Schema::KEYWORDS ] ) ;
        $this->assertSame
        (
            [
                [ Schema::NAME => MediaExifData::AUTHOR    , Schema::VALUE => 'Élise Martin' ] ,
                [ Schema::NAME => MediaExifData::COPYRIGHT , Schema::VALUE => '© Example'    ] ,
                [ Schema::NAME => MediaExifData::MAKE      , Schema::VALUE => 'Fictive'      ] ,
                [ Schema::NAME => MediaExifData::MODEL     , Schema::VALUE => 'Model One'    ] ,
            ] ,
            $record[ Schema::EXIF_DATA ]
        ) ;
        $this->assertArrayNotHasKey( Schema::CONTENT_LOCATION , $record ) ;
    }

    public function testADateWithoutOffsetIsReadInTheTimezoneOfTheWayIn() :void
    {
        $record = $this->record( self::phonePhoto( $this->directory , offset : null ) , timezone : 'Europe/Paris' ) ;

        $this->assertSame( '2026-05-14T10:32:07+02:00' , $record[ Schema::DATE_CREATED ] ) ;
    }

    public function testADateWithItsOffsetKeepsIt() :void
    {
        $record = $this->record( self::phonePhoto( $this->directory , offset : '-05:00' ) , timezone : 'Europe/Paris' ) ;

        $this->assertSame( '2026-05-14T10:32:07-05:00' , $record[ Schema::DATE_CREATED ] ) ;
    }

    public function testWithoutATimezoneTheOneOfPhpIsUsed() :void
    {
        $default = date_default_timezone_get() ;

        date_default_timezone_set( 'Asia/Tokyo' ) ;

        try
        {
            $record = $this->record( self::phonePhoto( $this->directory , offset : null ) ) ;
        }
        finally
        {
            date_default_timezone_set( $default ) ;
        }

        $this->assertSame( '2026-05-14T10:32:07+09:00' , $record[ Schema::DATE_CREATED ] ) ;
    }

    public function testATimezonePhpDoesNotKnowIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaRecorder( new Catalogues( [] ) , new Storages( [] ) , $this->model , timezone : 'Mars/Olympus' ) ;
    }

    public function testTheSendingKeepsThePositionTheCatalogueAsksFor() :void
    {
        $record = $this->record( self::phonePhoto( $this->directory ) , choices : [ MediaPhotoData::LOCATION => MediaPhotoRule::KEEP ] ) ;

        $this->assertSame
        (
            [ Schema::GEO => [ Schema::LATITUDE => 43.6 , Schema::LONGITUDE => 1.45 , Schema::ELEVATION => 146.0 ] ] ,
            $record[ Schema::CONTENT_LOCATION ]
        ) ;
    }

    public function testTheSendingNeverKeepsWhatTheCatalogueDrops() :void
    {
        $record = $this->record
        (
            self::phonePhoto( $this->directory ) ,
            [ MediaPhotoData::LOCATION => MediaPhotoRule::DROP , MediaPhotoData::AUTHOR => MediaPhotoRule::DROP ] ,
            [ MediaPhotoData::LOCATION => MediaPhotoRule::KEEP , MediaPhotoData::CAMERA => MediaPhotoRule::DROP ]
        ) ;

        $this->assertArrayNotHasKey( Schema::CONTENT_LOCATION , $record ) ;
        $this->assertArrayNotHasKey( Schema::EXIF_DATA , $record , 'the author dropped by the catalogue, the camera by the sending' ) ;
        $this->assertSame( 'Façade nord' , $record[ Schema::CAPTION ] ) ;
    }

    public function testThePropertyNarrowsTheCatalogueBeforeTheSendingChooses() :void
    {
        $record = $this->record
        (
            self::phonePhoto( $this->directory ) ,
            [ MediaPhotoData::LOCATION => MediaPhotoRule::KEEP ] ,
            [ MediaPhotoData::LOCATION => MediaPhotoRule::KEEP , MediaPhotoData::KEYWORDS => MediaPhotoRule::KEEP ] ,
            property : [ MediaPhotoData::LOCATION => MediaPhotoRule::DROP , MediaPhotoData::KEYWORDS => MediaPhotoRule::ASK ]
        ) ;

        $this->assertArrayNotHasKey( Schema::CONTENT_LOCATION , $record , 'the property drops what the catalogue keeps' ) ;
        $this->assertSame( 'cladding, larch' , $record[ Schema::KEYWORDS ] , 'the property asks, the sending keeps' ) ;
    }

    public function testThePropertyNeverKeepsWhatTheCatalogueDrops() :void
    {
        $record = $this->record
        (
            self::phonePhoto( $this->directory ) ,
            [ MediaPhotoData::LOCATION => MediaPhotoRule::DROP ] ,
            [ MediaPhotoData::LOCATION => MediaPhotoRule::KEEP ] ,
            property : [ MediaPhotoData::LOCATION => MediaPhotoRule::KEEP ]
        ) ;

        $this->assertArrayNotHasKey( Schema::CONTENT_LOCATION , $record ) ;
    }

    public function testWhatTheCallerGivesIsNeverReplaced() :void
    {
        $record = $this->record( self::phonePhoto( $this->directory ) , fields : [ Schema::CAPTION => 'North front' , Schema::DATE_CREATED => '2026-05-01' ] ) ;

        $this->assertSame( 'North front' , $record[ Schema::CAPTION      ] ) ;
        $this->assertSame( '2026-05-01'  , $record[ Schema::DATE_CREATED ] ) ;
        $this->assertSame( 'cladding, larch' , $record[ Schema::KEYWORDS ] ) ;
    }

    public function testAPhotoTakenSidewaysIsMeasuredUpright() :void
    {
        $record = $this->record( self::phonePhoto( $this->directory , 6 ) ) ;

        $this->assertSame( 20 , $record[ Schema::WIDTH  ] ) ;
        $this->assertSame( 40 , $record[ Schema::HEIGHT ] ) ;
    }

    public function testAnImageThatTellsNothingFillsNothing() :void
    {
        $file = $this->directory . '/plain.svg' ;
        file_put_contents( $file , '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>' ) ;

        $record = $this->record( $file , choices : [ MediaPhotoData::LOCATION => MediaPhotoRule::KEEP ] ) ;

        foreach ( [ Schema::CONTENT_LOCATION , Schema::EXIF_DATA , Schema::DATE_CREATED , Schema::CAPTION , Schema::KEYWORDS ] as $property )
        {
            $this->assertArrayNotHasKey( $property , $record , $property ) ;
        }
    }

    public function testTheFileStoredKeepsItsDataAsItCame() :void
    {
        $file   = self::phonePhoto( $this->directory ) ;
        $record = $this->record( $file , [ MediaPhotoData::LOCATION => MediaPhotoRule::DROP ] ) ;
        $sha256 = $record[ Schema::SHA256 ] ;

        $this->assertIsString( $sha256 ) ;
        $this->assertSame( hash_file( 'sha256' , $file ) , $sha256 ) ;
    }

    public function testAnUnreadableChoiceIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->record( self::phonePhoto( $this->directory ) , choices : [ MediaPhotoData::LOCATION => MediaPhotoRule::ASK ] ) ;
    }
}
