<?php

namespace oihana\api\medias ;

use Imagick ;
use ImagickException ;
use InvalidArgumentException ;
use LogicException ;

use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\enums\Char ;
use oihana\files\enums\ImageFormat ;
use oihana\files\enums\ImageMimeType ;
use oihana\files\enums\WriteImageOption ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;

use function oihana\api\medias\helpers\mediaAssertStorageRoom ;
use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\files\assertFile ;
use function oihana\files\fileChecksum ;
use function oihana\files\formatFileSize ;
use function oihana\files\getMimeType ;
use function oihana\files\images\fitImage ;
use function oihana\files\images\getImageDimensions ;
use function oihana\files\images\orientImage ;
use function oihana\files\images\writeImage ;
use function oihana\files\normalizeMimeType ;

/**
 * Keeps the picture sent to show a media that is not an image : the first page of a PDF, an image of a video, here or on
 * another site.
 *
 * The API opens neither a PDF nor a video, and asks no other site for a picture : the sender gives it. It is never kept as
 * it came : it is turned upright, made smaller to fit in {@see self::MAX_SIDE} pixels, and written again without the data it
 * tells of itself — the camera, the position. The copies of the media are made from it, as from an image
 * ({@see MediaCopier}).
 *
 * A picture that cannot be used is refused with one reason, {@see MediaRejection::THUMBNAIL}, whatever is wrong with it —
 * its message says what : a sender knows then that the file itself is not at fault.
 *
 * It is stored by its hash, in the storage of the media — the one of its catalogue for a media of another site, which has
 * none ({@see storageOf()}). Its weight does not count in the room of the catalogue, as that of the copies ; the storage
 * keeps its `minFreeBytes` free ({@see mediaAssertStorageRoom()}).
 *
 * ```php
 * $companion = $thumbnailer->keep( 'files' , 'disk' , '/tmp/upload-7f3a' ) ;
 *
 * $companion->toArray() ; // [ 'role' => 'thumbnail' , 'sha256' => '…' , 'encodingFormat' => 'image/webp' , … ]
 * ```
 *
 * The file given is neither moved nor removed : the caller created it, the caller removes it.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaThumbnailer
{
    /**
     * Creates the keeper of the pictures.
     *
     * @param Storages              $storages The storages of the media.
     * @param MediaTypes            $types    The types of file the media library takes : a picture is one of its images.
     * @param MediaRoomAlerter|null $alerter  Told when a picture is refused for want of room, to email the team ;
     *                                        null : only the caller knows.
     */
    public function __construct
    (
        private Storages          $storages ,
        private MediaTypes        $types   = new MediaTypes() ,
        private ?MediaRoomAlerter $alerter = null
    )
    {
    }

    /**
     * The heaviest picture taken, in bytes : 10 MiB.
     */
    public const int MAX_BYTES = 10485760 ;

    /**
     * The largest picture taken, in pixels.
     */
    public const int MAX_PIXELS = 50000000 ;

    /**
     * The longest side of the picture kept, in pixels.
     */
    public const int MAX_SIDE = 1280 ;

    /**
     * The start of the name of the file a picture is written to before it is stored.
     */
    public const string TEMPORARY_PREFIX = 'media-thumbnail-' ;

    /**
     * Refuses a picture that is too heavy, is not an image the media library takes, or has too many pixels — before
     * anything decodes it. Nothing is written.
     *
     * @param string $catalogue The key of the catalogue of the media.
     * @param string $file      The path of the picture.
     *
     * @return void
     *
     * @throws FileException          When the picture does not exist or cannot be read.
     * @throws MediaRejectedException When the picture cannot be used.
     */
    public function check( string $catalogue , string $file ) :void
    {
        assertFile( $file ) ;

        clearstatcache( true , $file ) ;

        $bytes = (int) filesize( $file ) ;

        if ( $bytes > self::MAX_BYTES )
        {
            throw self::refusal( $catalogue , sprintf( 'The thumbnail weighs %s, %s at most is taken.' , formatFileSize( $bytes ) , formatFileSize( self::MAX_BYTES ) ) ) ;
        }

        $mimeType = $bytes === 0 ? Char::EMPTY : normalizeMimeType( getMimeType( $file ) ?? Char::EMPTY ) ;

        if ( !mediaHasPixels( $mimeType ) || !$this->types->admits( $mimeType ) )
        {
            throw self::refusal( $catalogue , sprintf( 'The thumbnail must be an image made of pixels, "%s" given.' , $mimeType ) ) ;
        }

        [ $width , $height ] = getImageDimensions( $file ) ?? throw self::refusal( $catalogue , 'The thumbnail cannot be read.' ) ;

        if ( $width * $height > self::MAX_PIXELS )
        {
            throw self::refusal( $catalogue , sprintf( 'The thumbnail has %d × %d pixels, %d at most are taken.' , $width , $height , self::MAX_PIXELS ) ) ;
        }
    }

    /**
     * Checks a picture, writes it again and stores it.
     *
     * @param string $catalogue The key of the catalogue of the media, for the refusals.
     * @param string $storage   The key of the storage of the media.
     * @param string $file      The path of the picture.
     *
     * @return MediaCompanion The picture kept, to name in the record of the media.
     *
     * @throws FileException          When the picture does not exist, or cannot be written again.
     * @throws ImagickException       When the picture cannot be written again.
     * @throws LogicException         When no temporary file can be made.
     * @throws MediaRejectedException When the picture cannot be used — {@see MediaRejection::THUMBNAIL} —, or the storage has
     *                                no room for it — {@see MediaRejection::STORAGE_FULL} : nothing is stored.
     * @throws StorageException       When the picture cannot be stored.
     */
    public function keep( string $catalogue , string $storage , string $file ) :MediaCompanion
    {
        $this->check( $catalogue , $file ) ;

        $target    = $this->storages->get( $storage ) ?? throw new StorageException( sprintf( 'The storage "%s" is not declared.' , $storage ) ) ;
        $image     = $this->open( $catalogue , $file ) ;
        $temporary = null ;

        try
        {
            $temporary = tempnam( sys_get_temp_dir() , self::TEMPORARY_PREFIX ) ;

            if ( $temporary === false )
            {
                throw new LogicException( 'No temporary file can be made to write a thumbnail.' ) ;
            }

            writeImage( $image , $temporary , [ WriteImageOption::FORMAT => ImageFormat::WEBP ] ) ;

            clearstatcache( true , $temporary ) ;

            $sha256 = fileChecksum( $temporary ) ;
            $size   = (int) filesize( $temporary ) ;

            mediaAssertStorageRoom( $this->storages , $storage , $catalogue , $sha256 , $size , $this->alerter ) ;

            $target->put( $sha256 , $temporary ) ;

            return new MediaCompanion
            (
                role           : MediaCompanionRole::THUMBNAIL ,
                sha256         : $sha256 ,
                encodingFormat : ImageMimeType::WEBP ,
                contentSize    : $size ,
                width          : $image->getImageWidth() ,
                height         : $image->getImageHeight()
            ) ;
        }
        finally
        {
            $image->clear() ;

            if ( is_string( $temporary ) && is_file( $temporary ) )
            {
                unlink( $temporary ) ;
            }
        }
    }

    /**
     * Returns the key of the storage that takes the picture of a media without a file here : the one of its catalogue.
     *
     * @param Catalogue $catalogue The catalogue of the media.
     *
     * @return string
     *
     * @throws InvalidArgumentException When the catalogue has no storage ({@see Storages::keyOf()}).
     */
    public function storageOf( Catalogue $catalogue ) :string
    {
        return $this->storages->keyOf( $catalogue ) ;
    }

    /**
     * Opens the first image of a picture, upright and small enough to be kept.
     *
     * @param string $catalogue The key of the catalogue of the media.
     * @param string $file      The path of the picture.
     *
     * @return Imagick
     *
     * @throws MediaRejectedException When the picture cannot be read.
     */
    private function open( string $catalogue , string $file ) :Imagick
    {
        try
        {
            $image = new Imagick( $file . Char::LEFT_BRACKET . 0 . Char::RIGHT_BRACKET ) ;

            return fitImage( orientImage( $image ) , self::MAX_SIDE , self::MAX_SIDE ) ;
        }
        catch ( ImagickException )
        {
            throw self::refusal( $catalogue , 'The thumbnail cannot be read.' ) ;
        }
    }

    /**
     * Returns the refusal of a picture that cannot be used.
     *
     * @param string $catalogue The key of the catalogue of the media.
     * @param string $message   What is wrong with it.
     *
     * @return MediaRejectedException
     */
    private static function refusal( string $catalogue , string $message ) :MediaRejectedException
    {
        return new MediaRejectedException( MediaRejection::THUMBNAIL , $catalogue , $message ) ;
    }
}
