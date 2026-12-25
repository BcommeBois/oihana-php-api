<?php

namespace tests\oihana\api\medias ;

use Imagick ;
use ImagickPixel ;
use InvalidArgumentException ;

use oihana\api\enums\Config ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaHistory ;
use oihana\api\medias\MediaRoomAlerter ;
use oihana\api\medias\MediaThumbnailer ;
use oihana\api\medias\MediaTypes ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\files\exceptions\StorageException ;
use oihana\files\storage\DiskStorage ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * The picture sent to show a media that is not an image : checked, written again without what it tells of itself, stored.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaThumbnailer::class )]
final class MediaThumbnailerTest extends TestCase
{
    use PhotoFixtureTrait ;

    /**
     * The files of the test : the storage and the work.
     */
    private string $directory ;

    /**
     * The storage, with the room the test gives it.
     */
    private RoomStorage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-thumbnailer-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;

        $this->storage = new RoomStorage( new DiskStorage( $this->directory . '/storage' ) , free : 1_000_000 , total : 2_000_000 ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Writes a file of the test.
     */
    private function file( string $content ) :string
    {
        $file = $this->directory . '/' . bin2hex( random_bytes( 4 ) ) ;

        file_put_contents( $file , $content ) ;

        return $file ;
    }

    /**
     * The bytes of a PNG that says a size and holds no pixel.
     */
    private static function declaredPng( int $width , int $height ) :string
    {
        $chunk = static fn( string $type , string $data ) :string => pack( 'N' , strlen( $data ) ) . $type . $data . pack( 'N' , crc32( $type . $data ) ) ;

        return "\x89PNG\r\n\x1a\n"
             . $chunk( 'IHDR' , pack( 'NN' , $width , $height ) . "\x08\x02\0\0\0" )
             . $chunk( 'IDAT' , (string) gzcompress( "\0" ) )
             . $chunk( 'IEND' , '' ) ;
    }

    /**
     * The files in the storage.
     *
     * @return list<string>
     */
    private function kept() :array
    {
        return iterator_to_array( $this->storage->keys() , false ) ;
    }

    /**
     * Writes an image of the test.
     */
    private function picture( int $width , int $height , string $format = 'png' , string $color = 'white' ) :string
    {
        $image = new Imagick() ;

        $image->newImage( $width , $height , new ImagickPixel( $color ) ) ;
        $image->setImageFormat( $format ) ;

        return $this->file( $image->getImageBlob() ) ;
    }

    /**
     * Keeps a picture, and returns the refusal.
     */
    private function refusal( string $file , ?MediaThumbnailer $thumbnailer = null ) :MediaRejectedException
    {
        try
        {
            ( $thumbnailer ?? $this->thumbnailer() )->keep( 'files' , 'disk' , $file ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $rejection ;
        }

        $this->fail( 'The picture was kept.' ) ;
    }

    /**
     * The temporary files left behind.
     *
     * @return list<string>
     */
    private static function temporaries() :array
    {
        return glob( sys_get_temp_dir() . '/' . MediaThumbnailer::TEMPORARY_PREFIX . '*' ) ?: [] ;
    }

    /**
     * The keeper of the pictures.
     */
    private function thumbnailer( ?int $minFreeBytes = null , MediaTypes $types = new MediaTypes() , ?MediaRoomAlerter $alerter = null ) :MediaThumbnailer
    {
        return new MediaThumbnailer( new Storages( [ 'disk' => $this->storage ] , minFreeBytes : $minFreeBytes === null ? [] : [ 'disk' => $minFreeBytes ] ) , $types , $alerter ) ;
    }

    /**
     * Opens the picture kept.
     */
    private function opened( MediaCompanion $companion ) :Imagick
    {
        return new Imagick( (string) $this->storage->path( $companion->sha256 ) ) ;
    }

    public function testAPictureIsMadeSmallerAndWrittenAsWebp() :void
    {
        $before    = self::temporaries() ;
        $file      = $this->picture( 2000 , 1000 ) ;
        $companion = $this->thumbnailer()->keep( 'files' , 'disk' , $file ) ;
        $kept      = $this->opened( $companion ) ;
        $path      = (string) $this->storage->path( $companion->sha256 ) ;

        $this->assertSame( [ 'thumbnail' , 'image/webp' , 1280 , 640 ] , [ $companion->role , $companion->encodingFormat , $companion->width , $companion->height ] ) ;
        $this->assertSame( [ 'WEBP' , 1280 , 640 ] , [ $kept->getImageFormat() , $kept->getImageWidth() , $kept->getImageHeight() ] ) ;
        $this->assertSame( [ hash_file( 'sha256' , $path ) , filesize( $path ) ] , [ $companion->sha256 , $companion->contentSize ] ) ;
        $this->assertFileExists( $file , 'the file given is left to the caller' ) ;
        $this->assertSame( $before , self::temporaries() ) ;
    }

    public function testATallPictureIsLimitedByItsHeightAndASmallOneIsNotEnlarged() :void
    {
        $tall  = $this->thumbnailer()->keep( 'files' , 'disk' , $this->picture( 1000 , 2000 ) ) ;
        $small = $this->thumbnailer()->keep( 'files' , 'disk' , $this->picture( 30 , 20 , 'jpeg' ) ) ;

        $this->assertSame( [ [ 640 , 1280 ] , [ 30 , 20 ] ] , [ [ $tall->width , $tall->height ] , [ $small->width , $small->height ] ] ) ;
    }

    public function testNothingThePictureTellsOfItselfIsKept() :void
    {
        $companion = $this->thumbnailer()->keep( 'files' , 'disk' , self::phonePhoto( $this->directory , 6 ) ) ;
        $kept      = $this->opened( $companion ) ;

        $this->assertSame( [ 20 , 40 ] , [ $companion->width , $companion->height ] , 'a photo taken sideways is turned upright' ) ;
        $this->assertSame( [] , $kept->getImageProfiles( 'exif' , false ) ) ;
        $this->assertSame( [] , $kept->getImageProperties( 'exif:*' ) ) ;
        $this->assertStringNotContainsString( 'Fictive' , (string) file_get_contents( (string) $this->storage->path( $companion->sha256 ) ) ) ;
    }

    public function testTheFirstImageOfAnAnimationIsKept() :void
    {
        $animation = new Imagick() ;

        foreach ( [ 'red' , 'blue' ] as $color )
        {
            $animation->newImage( 10 , 10 , new ImagickPixel( $color ) ) ;
            $animation->setImageFormat( 'gif' ) ;
        }

        $kept = $this->opened( $this->thumbnailer()->keep( 'files' , 'disk' , $this->file( $animation->getImagesBlob() ) ) ) ;
        $rgb  = $kept->getImagePixelColor( 5 , 5 )->getColor() ;

        $this->assertSame( 1 , $kept->getNumberImages() ) ;
        $this->assertGreaterThan( $rgb[ 'b' ] , $rgb[ 'r' ] ) ;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unusable() :array
    {
        return
        [
            'nothing'            => [ '' ] ,
            'a PDF'              => [ "%PDF-1.4\n%%EOF\n" ] ,
            'a drawing'          => [ '<svg xmlns="http://www.w3.org/2000/svg" width="4" height="4"/>' ] ,
            'a text'             => [ 'a note' ] ,
            'the start of a PNG' => [ "\x89PNG\r\n\x1a\n\0\0\0\x0dIHDR" ] ,
        ] ;
    }

    #[DataProvider( 'unusable' )]
    public function testAPictureThatCannotBeUsedIsRefusedAndNothingIsKept( string $content ) :void
    {
        $refusal = $this->refusal( $this->file( $content ) ) ;

        $this->assertSame( [ MediaRejection::THUMBNAIL , 'files' ] , [ $refusal->reason , $refusal->catalogue ] ) ;
        $this->assertSame( [] , $this->kept() ) ;
    }

    public function testAPictureDamagedAfterItsHeaderIsRefused() :void
    {
        $png  = (string) file_get_contents( $this->picture( 40 , 20 ) ) ;
        $half = $this->file( substr( $png , 0 , 45 ) ) ;

        $this->assertSame( MediaRejection::THUMBNAIL , $this->refusal( $half )->reason ) ;
        $this->assertSame( [] , $this->kept() ) ;
    }

    public function testAnImageTheMediaLibraryDoesNotTakeIsRefused() :void
    {
        $file = $this->picture( 30 , 20 ) ;

        $this->assertSame( MediaRejection::THUMBNAIL , $this->refusal( $file , $this->thumbnailer( types : new MediaTypes( [ 'image/jpeg' ] ) ) )->reason ) ;
    }

    public function testAPictureTooHeavyOrTooLargeIsRefusedBeforeItIsDecoded() :void
    {
        $heavy = $this->picture( 30 , 20 ) ;
        // No side above 16,000 pixels : ImageMagick refuses to read such a picture on Ubuntu, before its pixels are counted.
        $large = $this->file( self::declaredPng( 10_000 , 5_001 ) ) ;

        file_put_contents( $heavy , str_repeat( "\0" , MediaThumbnailer::MAX_BYTES ) , FILE_APPEND ) ;

        $this->assertStringContainsString( 'weighs' , $this->refusal( $heavy )->getMessage() ) ;
        $this->assertStringContainsString( '10000 × 5001 pixels' , $this->refusal( $large )->getMessage() ) ;
        $this->assertSame( [] , $this->kept() ) ;
    }

    public function testTheStorageKeepsItsRoomAndTheTeamIsTold() :void
    {
        $mailer  = new MediaRoomMailer() ;
        $before  = self::temporaries() ;
        $alerter = new MediaRoomAlerter
        (
            new MediaHistory( new MediaHistoryModel() ) ,
            $mailer ,
            alerts : [ Config::ENABLED => true , Config::ENVIRONMENT => 'test' , Config::EMAILS => [ 'team@example.com' ] ] ,
            sender : [ Config::FROM => 'api@example.com' ]
        ) ;

        $refusal = $this->refusal( $this->picture( 30 , 20 ) , $this->thumbnailer( 1_000_000 , alerter : $alerter ) ) ;

        $this->assertSame( MediaRejection::STORAGE_FULL , $refusal->reason ) ;
        $this->assertCount( 1 , $mailer->subjects ) ;
        $this->assertSame( [] , $this->kept() ) ;
        $this->assertSame( $before , self::temporaries() ) ;
    }

    public function testTheStorageOfACatalogueTakesThePicturesOfTheMediaWithoutAFile() :void
    {
        $storages    = new Storages( [ 'disk' => new DiskStorage( $this->directory ) , 'archive' => new DiskStorage( $this->directory ) ] ) ;
        $thumbnailer = new MediaThumbnailer( $storages ) ;

        $this->assertSame( 'archive' , $thumbnailer->storageOf( new Catalogue( 'videos' , 'Videos' , [ 'video/*' ] , 1024 , storage : 'archive' ) ) ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $thumbnailer->storageOf( new Catalogue( 'sounds' , 'Sounds' , [ 'audio/*' ] , 1024 ) ) ;
    }

    public function testAStorageThatIsNotThereIsAFailure() :void
    {
        $this->expectException( StorageException::class ) ;

        $this->thumbnailer()->keep( 'files' , 'elsewhere' , $this->picture( 30 , 20 ) ) ;
    }
}
