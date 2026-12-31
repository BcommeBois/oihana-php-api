<?php

namespace oihana\api\contact ;

use Imagick ;
use ImagickException ;
use ImagickPixel ;

use oihana\api\exceptions\ContactRefusedException ;
use oihana\enums\Char ;
use oihana\files\enums\ImageFormat ;
use oihana\files\enums\ImageMimeType ;
use oihana\files\exceptions\FileException ;
use oihana\medias\enums\MediaRejection ;
use oihana\medias\enums\MediaScanVerdict ;
use oihana\medias\exceptions\MediaScannerUnavailableException ;
use oihana\medias\MediaScanner ;

use Psr\Log\LoggerInterface ;

use function oihana\files\assertFile ;
use function oihana\files\getMimeType ;
use function oihana\files\images\fitImage ;
use function oihana\files\images\getImageDimensions ;
use function oihana\files\images\orientImage ;
use function oihana\files\images\stripImageMetadata ;
use function oihana\files\normalizeMimeType ;

/**
 * Prepares the image joined to a message : it is checked, examined, then written again as a JPEG that any mail client opens.
 *
 * The checks go from the cheapest to the dearest, and nothing is decoded before the antivirus has read the file :
 *
 * 1. its weight ;
 * 2. its type, read in its content : a program named `capture.png` is refused, and so is a SVG, which may hold code ;
 * 3. its number of pixels, read in its header : a small file may ask for all the memory ;
 * 4. the antivirus, when the application has one.
 *
 * 🚨 The antivirus must have read it whole. The media library takes a file it could not read whole, and may remove it later : a
 * mail that left cannot be taken back.
 *
 * The image is then turned upright, made smaller when it goes past {@see self::MAX_WIDTH} or {@see self::MAX_HEIGHT}, never larger,
 * and written without the data a camera leaves in it — the position, the date. What was transparent is white.
 *
 * ```php
 * $jpeg = new ContactImage( $scanner )->prepare( '/tmp/upload-7f3a' , '4242' ) ;
 * ```
 *
 * It needs the extension `imagick`. The file given is neither moved nor removed, and no other one is written.
 *
 * @package oihana\api\contact
 * @author  Marc Alcaraz
 */
final readonly class ContactImage
{
    /**
     * Creates what prepares the images.
     *
     * @param MediaScanner|null    $scanner   The antivirus ; null : the image is not examined. The sender waits for it : keep the
     *                                        time it is given short.
     * @param LoggerInterface|null $logger    Where what the antivirus says is told, with the key of the sender.
     * @param int                  $maxBytes  The heaviest image taken, in bytes.
     * @param int                  $maxPixels The largest image taken, in pixels.
     */
    public function __construct
    (
        private ?MediaScanner    $scanner   = null ,
        private ?LoggerInterface $logger    = null ,
        private int              $maxBytes  = self::MAX_BYTES ,
        private int              $maxPixels = self::MAX_PIXELS
    )
    {
    }

    /**
     * The heaviest image taken, in bytes, when nothing says otherwise : 1.5 MiB. With the rest of the form, it stays under the
     * 2 MiB many servers take.
     */
    public const int MAX_BYTES = 1572864 ;

    /**
     * The height an image is made smaller to, in pixels : higher than the width, for a long page to stay legible.
     */
    public const int MAX_HEIGHT = 4000 ;

    /**
     * The largest image taken, in pixels, when nothing says otherwise.
     */
    public const int MAX_PIXELS = 40000000 ;

    /**
     * The width an image is made smaller to, in pixels.
     */
    public const int MAX_WIDTH = 1920 ;

    /**
     * The types of image taken.
     */
    public const array MIME_TYPES = [ ImageMimeType::JPEG , ImageMimeType::PNG , ImageMimeType::WEBP ] ;

    /**
     * The quality of the JPEG : a text stays sharp.
     */
    public const int QUALITY = 85 ;

    /**
     * What is behind a transparent image.
     */
    private const string BACKGROUND = 'white' ;

    /**
     * Checks an image, and writes it again.
     *
     * @param string      $file   The path of the image received.
     * @param string|null $sender The key of the account that sends it, for the log.
     *
     * @return string The JPEG.
     *
     * @throws ContactRefusedException When the image cannot be used.
     * @throws FileException           When the file does not exist or cannot be read.
     */
    public function prepare( string $file , ?string $sender = null ) :string
    {
        $this->check( $file ) ;
        $this->examine( $file , $sender ) ;

        return self::write( $file ) ;
    }

    /**
     * Refuses an image that is empty, too heavy, of another type, or that has too many pixels. Nothing is decoded.
     *
     * @param string $file The path of the image.
     *
     * @return void
     *
     * @throws ContactRefusedException When the image is refused.
     * @throws FileException           When the file does not exist or cannot be read.
     */
    private function check( string $file ) :void
    {
        assertFile( $file ) ;

        clearstatcache( true , $file ) ;

        $bytes = (int) filesize( $file ) ;

        if( $bytes === 0 )
        {
            throw new ContactRefusedException( MediaRejection::EMPTY ) ;
        }

        if( $bytes > $this->maxBytes )
        {
            throw new ContactRefusedException( MediaRejection::TOO_LARGE ) ;
        }

        if( !in_array( normalizeMimeType( getMimeType( $file ) ?? Char::EMPTY ) , self::MIME_TYPES , true ) )
        {
            throw new ContactRefusedException( MediaRejection::TYPE_NOT_ALLOWED ) ;
        }

        $dimensions = getImageDimensions( $file ) ?? throw new ContactRefusedException( MediaRejection::UNREADABLE_IMAGE ) ;

        [ $width , $height ] = $dimensions ;

        if( $width * $height > $this->maxPixels )
        {
            throw new ContactRefusedException( MediaRejection::TOO_MANY_PIXELS ) ;
        }
    }

    /**
     * Has the antivirus examine an image, when there is one.
     *
     * @param string      $file   The path of the image.
     * @param string|null $sender The key of the account that sends it, for the log.
     *
     * @return void
     *
     * @throws ContactRefusedException When the antivirus finds something, does not read the image whole, or does not answer.
     * @throws FileException           When the file cannot be read whole.
     */
    private function examine( string $file , ?string $sender ) :void
    {
        if( $this->scanner === null )
        {
            return ;
        }

        $context = [ 'sender' => $sender ] ;

        try
        {
            $scan = $this->scanner->scan( $file ) ;
        }
        catch( MediaScannerUnavailableException $exception )
        {
            $this->logger?->error( 'The antivirus does not answer for a message : ' . $exception->getMessage() , $context ) ;

            throw new ContactRefusedException( MediaRejection::SCANNER_UNAVAILABLE , $exception ) ;
        }

        if( $scan->isClean() )
        {
            return ;
        }

        $this->logger?->warning( sprintf( 'The antivirus refuses the image of a message : "%s".' , $scan->threat ) , $context ) ;

        $infected = $scan->verdict === MediaScanVerdict::INFECTED ;

        throw new ContactRefusedException( $infected ? MediaRejection::INFECTED : MediaRejection::UNREADABLE_IMAGE ) ;
    }

    /**
     * Writes an image as a JPEG : upright, small enough, on white, without what a camera left in it.
     *
     * @param string $file The path of the image. Its first image is taken, when it holds several.
     *
     * @return string The JPEG.
     *
     * @throws ContactRefusedException When the image cannot be read.
     */
    private static function write( string $file ) :string
    {
        $image = new Imagick() ;

        try
        {
            $image->readImage( $file . Char::LEFT_BRACKET . 0 . Char::RIGHT_BRACKET ) ;

            fitImage( orientImage( $image ) , self::MAX_WIDTH , self::MAX_HEIGHT ) ;

            if( $image->getImageColorspace() === Imagick::COLORSPACE_CMYK )
            {
                $image->transformImageColorspace( Imagick::COLORSPACE_SRGB ) ; // the colors of a printer
            }

            if( $image->getImageAlphaChannel() )
            {
                $image->setImageBackgroundColor( new ImagickPixel( self::BACKGROUND ) ) ;
                $image->setImageAlphaChannel( Imagick::ALPHACHANNEL_REMOVE ) ;
            }

            stripImageMetadata( $image ) ;

            $image->setImageFormat( ImageFormat::JPEG ) ;
            $image->setImageCompressionQuality( self::QUALITY ) ;

            return $image->getImageBlob() ;
        }
        catch( ImagickException $exception )
        {
            throw new ContactRefusedException( MediaRejection::UNREADABLE_IMAGE , $exception ) ;
        }
        finally
        {
            $image->clear() ;
        }
    }
}
