<?php

namespace tests\oihana\api\contact ;

use Imagick ;
use ImagickPixel ;

use oihana\api\contact\ContactImage ;
use oihana\api\exceptions\ContactRefusedException ;
use oihana\files\exceptions\FileException ;
use oihana\medias\enums\MediaScanVerdict ;
use oihana\medias\MediaScan ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\RequiresPhpExtension ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\api\middlewares\RecordingLogger ;

/**
 * What an image must be to leave with a message, and what it becomes.
 *
 * @package tests\oihana\api\contact
 * @author  Marc Alcaraz
 */
#[CoversClass( ContactImage::class )]
#[RequiresPhpExtension( 'imagick' )]
final class ContactImageTest extends TestCase
{
    use ContactPictureTrait ;

    protected function setUp() :void
    {
        $this->logger  = new RecordingLogger() ;
        $this->scanner = new ContactScanner() ;
    }

    private RecordingLogger $logger ;

    private ContactScanner $scanner ;

    public function testEachTypeBecomesAJpegOfTheSameSize() :void
    {
        foreach( [ 'png' , 'jpeg' , 'webp' ] as $format )
        {
            $image = $this->opened( $this->prepare( $this->picture( 300 , 200 , $format ) ) ) ;

            $this->assertSame( [ 'JPEG' , 300 , 200 ] , [ $image->getImageFormat() , $image->getImageWidth() , $image->getImageHeight() ] , $format ) ;
        }

        $this->assertSame( 3 , $this->scanner->examined ) ;
    }

    public function testALargeImageIsMadeSmaller() :void
    {
        $sizes = fn( int $width , int $height ) :array => array_values( $this->opened( $this->prepare( $this->picture( $width , $height ) ) )->getImageGeometry() ) ;

        $this->assertSame( [ 1920 , 1200 ] , $sizes( 2880 , 1800 ) ) ;
        $this->assertSame( [ 1200 , 3900 ] , $sizes( 1200 , 3900 ) , 'a long page keeps its size' ) ;
        $this->assertSame( [ 1000 , 4000 ] , $sizes( 1500 , 6000 ) ) ;
    }

    public function testAPhotoIsTurnedUpright() :void
    {
        $lying = $this->picture( 400 , 300 , 'jpeg' , change : static fn( Imagick $image ) :bool => $image->setImageOrientation( Imagick::ORIENTATION_RIGHTTOP ) ) ;

        // Imagick writes the orientation of a JPEG in its EXIF block alone : without one, there is nothing to turn.
        $exif = "Exif\0\0MM\0*\0\0\0\x08\0\x01\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0" ;
        $jpeg = (string) file_get_contents( $lying ) ;
        $jpeg = substr( $jpeg , 0 , 2 ) . "\xFF\xE1" . pack( 'n' , strlen( $exif ) + 2 ) . $exif . substr( $jpeg , 2 ) ;

        $image = $this->opened( $this->prepare( $this->file( $jpeg ) ) ) ;

        $this->assertSame( [ 300 , 400 ] , [ $image->getImageWidth() , $image->getImageHeight() ] ) ;
        $this->assertSame( [] , $image->getImageProfiles( 'exif' , false ) , 'what the camera wrote is gone' ) ;
    }

    public function testWhatWasTransparentIsWhite() :void
    {
        $image = $this->opened( $this->prepare( $this->picture( 20 , 20 , color : 'transparent' ) ) ) ;

        $this->assertSame( [ 'r' => 255 , 'g' => 255 , 'b' => 255 ] , array_intersect_key( $image->getImagePixelColor( 10 , 10 )->getColor() , [ 'r' => 0 , 'g' => 0 , 'b' => 0 ] ) ) ;
    }

    public function testTheHiddenTextOfAnImageIsRemoved() :void
    {
        $picture = $this->picture( 20 , 20 , change : static fn( Imagick $image ) :bool => $image->setImageProperty( 'comment' , 'taken at 43.6047, 1.4442' ) ) ;

        $this->assertStringContainsString( '43.6047' , (string) file_get_contents( $picture ) ) ;
        $this->assertStringNotContainsString( '43.6047' , $this->prepare( $picture ) ) ;
    }

    public function testTheColorsOfAPrinterBecomeThoseOfAScreen() :void
    {
        $picture = $this->picture( 20 , 20 , 'jpeg' , change : static fn( Imagick $image ) :bool => $image->transformImageColorspace( Imagick::COLORSPACE_CMYK ) ) ;

        $this->assertSame( Imagick::COLORSPACE_SRGB , $this->opened( $this->prepare( $picture ) )->getImageColorspace() ) ;
    }

    public function testTheFirstImageOfAnAnimationIsTaken() :void
    {
        $animation = new Imagick() ;
        $animation->newImage( 30 , 30 , new ImagickPixel( 'blue' ) , 'webp' ) ;
        $animation->newImage( 30 , 30 , new ImagickPixel( 'red'  ) , 'webp' ) ;

        $picture = $this->file( $animation->getImagesBlob() ) ;

        $this->assertSame( 2 , new Imagick( $picture )->getNumberImages() ) ;

        $image = $this->opened( $this->prepare( $picture ) ) ;
        $color = $image->getImagePixelColor( 15 , 15 )->getColor() ;

        $this->assertSame( 1 , $image->getNumberImages() ) ;
        $this->assertGreaterThan( $color[ 'r' ] , $color[ 'b' ] , 'the first one is blue' ) ;
    }

    /**
     * The name of a file tells nothing : its content does. The antivirus is not even asked.
     */
    public function testAFileThatIsNotSuchAnImageIsRefused() :void
    {
        $files =
        [
            '<?php echo 1 ;' ,
            "MZ\x90\0\x03\0\0\0\x04\0\0\0\xFF\xFF\0\0" ,
            '<svg xmlns="http://www.w3.org/2000/svg" width="9" height="9"><script>alert(1)</script></svg>' ,
            "%PDF-1.7\n1 0 obj\n" ,
            (string) file_get_contents( $this->picture( 10 , 10 , 'gif' ) ) ,
        ] ;

        foreach( $files as $content )
        {
            $this->assertSame( [ 'typeNotAllowed' , 415 ] , $this->refused( $this->file( $content ) ) , substr( $content , 0 , 12 ) ) ;
        }

        $this->assertSame( 0 , $this->scanner->examined ) ;
    }

    public function testAnImageTooHeavyEmptyOrTooLargeIsRefused() :void
    {
        $picture = $this->picture( 100 , 100 ) ;

        $this->assertSame( [ 'tooLarge'        , 413 ] , $this->refused( $picture , maxBytes : (int) filesize( $picture ) - 1 ) ) ;
        $this->assertSame( [ 'tooManyPixels'   , 422 ] , $this->refused( $picture , maxPixels : 9999 ) ) ;
        $this->assertSame( [ 'empty'           , 422 ] , $this->refused( $this->file( '' ) ) ) ;
        $this->assertSame( 0 , $this->scanner->examined ) ;

        $this->assertNull( $this->refused( $picture , maxBytes : (int) filesize( $picture ) , maxPixels : 10000 ) ) ;
    }

    /**
     * A small file that says it holds 30 000 × 30 000 pixels is refused before anything decodes it.
     */
    public function testAnImageThatAsksForAllTheMemoryIsNotDecoded() :void
    {
        $header = pack( 'NNC5' , 30000 , 30000 , 8 , 2 , 0 , 0 , 0 ) ;
        $chunk  = static fn( string $type , string $data ) :string => pack( 'N' , strlen( $data ) ) . $type . $data . pack( 'N' , crc32( $type . $data ) ) ;
        $bomb   = "\x89PNG\r\n\x1A\n" . $chunk( 'IHDR' , $header ) . $chunk( 'IDAT' , (string) gzcompress( str_repeat( "\0" , 1000 ) ) ) . $chunk( 'IEND' , '' ) ;

        $this->assertContains( $this->refused( $this->file( $bomb ) )[ 0 ] ?? null , [ 'tooManyPixels' , 'unreadableImage' ] ) ;
        $this->assertSame( 0 , $this->scanner->examined ) ;
    }

    public function testADamagedImageIsRefused() :void
    {
        $content = (string) file_get_contents( $this->picture( 200 , 200 ) ) ;

        $this->assertSame( [ 'unreadableImage' , 422 ] , $this->refused( $this->file( substr( $content , 0 , 20 ) ) ) ) ;
    }

    public function testTheAntivirusHasTheLastWord() :void
    {
        $picture = $this->picture( 20 , 20 ) ;

        $this->scanner->says = new MediaScan( MediaScanVerdict::INFECTED , 'Win.Test.Sample-1' ) ;
        $this->assertSame( [ 'infected' , 422 ] , $this->refused( $picture ) ) ;

        $this->scanner->says = new MediaScan( MediaScanVerdict::UNEXAMINED , 'Heuristics.Limits.Exceeded' ) ;
        $this->assertSame( [ 'unreadableImage' , 422 ] , $this->refused( $picture ) , 'a mail that left cannot be taken back' ) ;

        $this->scanner->works = false ;
        $this->assertSame( [ 'scannerUnavailable' , 503 ] , $this->refused( $picture ) ) ;

        $this->assertSame( [ 'warning' , 'warning' , 'error' ] , array_column( $this->logger->lines , 'level' ) ) ;
        $this->assertStringContainsString( 'Win.Test.Sample-1' , $this->logger->lines[ 0 ][ 'message' ] ) ;
        $this->assertSame( [ [ 'sender' => '4242' ] , [ 'sender' => '4242' ] , [ 'sender' => '4242' ] ] , array_column( $this->logger->lines , 'context' ) ) ;
    }

    public function testWithoutAnAntivirusTheOtherChecksStay() :void
    {
        $image = new ContactImage() ;

        $this->assertSame( 'JPEG' , $this->opened( $image->prepare( $this->picture( 20 , 20 ) ) )->getImageFormat() ) ;

        $this->expectException( ContactRefusedException::class ) ;

        $image->prepare( $this->file( 'not an image' ) ) ;
    }

    public function testTheFileReceivedIsLeftAsItIs() :void
    {
        $picture = $this->picture( 20 , 20 ) ;
        $before  = md5_file( $picture ) ;

        $this->prepare( $picture ) ;

        $this->assertSame( $before , md5_file( $picture ) ) ;
    }

    public function testAFileThatIsMissingIsNotARefusal() :void
    {
        $this->expectException( FileException::class ) ;

        $this->prepare( '/nowhere/capture.png' ) ;
    }

    private function prepare( string $file ) :string
    {
        return new ContactImage( $this->scanner , $this->logger )->prepare( $file , '4242' ) ;
    }

    /**
     * Returns why an image is refused, and the status ; null when it is taken.
     *
     * @return array{string, int}|null
     */
    private function refused( string $file , int $maxBytes = ContactImage::MAX_BYTES , int $maxPixels = ContactImage::MAX_PIXELS ) :?array
    {
        try
        {
            new ContactImage( $this->scanner , $this->logger , $maxBytes , $maxPixels )->prepare( $file , '4242' ) ;
        }
        catch( ContactRefusedException $exception )
        {
            return [ $exception->reason , $exception->status ] ;
        }

        return null ;
    }
}
