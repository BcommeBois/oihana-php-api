<?php

namespace oihana\api\medias ;

use Closure ;
use InvalidArgumentException ;

use oihana\api\medias\enums\MediaArchiveField ;
use oihana\api\medias\enums\MediaProp ;
use oihana\enums\Char ;
use oihana\files\archive\zip\ZipStream ;
use oihana\files\exceptions\FileException ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaArchivePaths ;
use function oihana\api\medias\helpers\mediaCopyName ;
use function oihana\api\medias\helpers\mediaFileName ;
use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaLargestSize ;

/**
 * Puts the media of a folder in a zip archive, each in the folders it lies in, sent while it is made ({@see ZipStream}).
 *
 * **An image goes as its largest copy** when its catalogue makes copies : its original may tell the place and the camera of
 * the shot. A copy that is missing is made when its turn comes, so the archive starts at once ; its size is then not known
 * beforehand. Any other media goes as it is.
 *
 * Which media and which folders are given is decided before : nothing here asks who the reader is.
 *
 * ```php
 * $archiver = new MediaArchiver( $catalogues , $storages , $copier , 524288000 , 1000 ) ;
 *
 * if ( $archiver->measure( $medias , $total )[ 'allowed' ] && $archiver->missing( $medias ) === null )
 * {
 *     $zip = $archiver->zip( '200' , $folders , $medias ) ;
 * }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaArchiver
{
    /**
     * Creates the archiver.
     *
     * @param Catalogues  $catalogues The register of the catalogues.
     * @param Storages    $storages   The storages.
     * @param MediaCopier $copier     The copier.
     * @param int         $maxBytes   The most bytes of an archive.
     * @param int         $maxFiles   The most files of an archive.
     *
     * @throws InvalidArgumentException If a limit is not positive, or is beyond what an archive holds.
     */
    public function __construct
    (
        private Catalogues  $catalogues ,
        private Storages    $storages ,
        private MediaCopier $copier ,
        public  int         $maxBytes = self::MAX_BYTES ,
        public  int         $maxFiles = self::MAX_FILES
    )
    {
        if ( $maxBytes < 1 || $maxBytes > ZipStream::MAX_BYTES || $maxFiles < 1 || $maxFiles > ZipStream::MAX_ENTRIES )
        {
            throw new InvalidArgumentException
            (
                sprintf( 'An archive holds from 1 to %d bytes and from 1 to %d files : %d and %d given.' , ZipStream::MAX_BYTES , ZipStream::MAX_ENTRIES , $maxBytes , $maxFiles )
            ) ;
        }
    }

    /**
     * The most bytes of an archive, by default : 500 MiB.
     */
    public const int MAX_BYTES = 524288000 ;

    /**
     * The most files of an archive, by default.
     */
    public const int MAX_FILES = 1000 ;

    /**
     * Says what an archive would be, without reading a file.
     *
     * ```json
     * { "files" : 12 , "bytes" : 48000000 , "allowed" : true }
     * ```
     *
     * `bytes` is the most it should weigh, and what it weighs when every copy it holds is made : an image that goes as a
     * copy counts for the bytes of this copy once it is made ({@see MediaCopier::bytesOf()}) ; before, for one byte by
     * pixel of the copy, or for its original when it is lighter — a photo weighs less, once compressed.
     *
     * @param list<object> $medias The media, {@see self::$maxFiles} at least when there are more.
     * @param int          $files  How many there are in all.
     *
     * @return array{files: int, bytes: int|null, allowed: bool} With the keys of {@see MediaArchiveField}.
     */
    public function measure( array $medias , int $files ) :array
    {
        $bytes = $files > $this->maxFiles ? null : array_sum( array_map( $this->bytesOf( ... ) , $medias ) ) ;

        return
        [
            MediaArchiveField::FILES   => $files ,
            MediaArchiveField::BYTES   => $bytes ,
            MediaArchiveField::ALLOWED => $files > 0 && $bytes !== null && $bytes <= $this->maxBytes ,
        ] ;
    }

    /**
     * Returns the first media whose file is not where it should be : an archive cannot say so once it has started.
     *
     * @param list<object> $medias The media.
     *
     * @return object|null Null when they are all there.
     */
    public function missing( array $medias ) :?object
    {
        return array_find( $medias , fn( object $media ) :bool => $this->pathOf( $media ) === null ) ;
    }

    /**
     * Makes the archive : nothing is read before its pieces are ({@see ZipStream::chunks()}).
     *
     * @param string       $root    The key of the folder ; its name is not written in the archive.
     * @param list<object> $folders The folders under it, at any depth, with their `name` and their `ancestors`.
     * @param list<object> $medias  The media under it, at any depth, with their `ancestors` too.
     *
     * @return ZipStream
     *
     * @throws FileException            When they do not fit in an archive.
     * @throws InvalidArgumentException When a name is refused.
     */
    public function zip( string $root , array $folders , array $medias ) :ZipStream
    {
        $branches = [] ;
        $files    = [] ;
        $contents = [] ;

        foreach ( $folders as $folder )
        {
            $branches[ self::text( $folder , Schema::_KEY ) ] = [ self::folderOf( $folder ) , self::text( $folder , Schema::NAME ) ] ;
        }

        foreach ( $medias as $media )
        {
            $key  = self::text( $media , Schema::_KEY ) ;
            $size = $this->sizeOf( $media ) ;

            [ $name , $contents[ $key ] ] = $size === null ? $this->original( $media ) : $this->copy( $media , ...$size ) ;

            $files[ $key ] = [ self::folderOf( $media ) , $name ] ;
        }

        $zip = new ZipStream() ;

        foreach ( mediaArchivePaths( $root , $branches , $files ) as $key => $path )
        {
            $zip->addFile( $path , ...$contents[ $key ] ) ;
        }

        return $zip ;
    }

    /**
     * Returns the most bytes a media should take : those of its copy once it is made.
     *
     * @param object $media The media.
     *
     * @return int
     */
    private function bytesOf( object $media ) :int
    {
        $bytes  = $media->{ Schema::CONTENT_SIZE } ?? null ;
        $bytes  = is_int( $bytes ) ? $bytes : 0 ;
        $copied = $this->sizeOf( $media ) ;

        if ( $copied === null )
        {
            return $bytes ;
        }

        [ $rules , $size ] = $copied ;

        $made   = $this->copier->bytesOf( $rules , self::text( $media , MediaProp::STORAGE ) , self::text( $media , Schema::SHA256 ) , self::text( $media , Schema::ENCODING_FORMAT ) , $size->name ) ;
        $width  = $media->{ Schema::WIDTH  } ?? null ;
        $height = $media->{ Schema::HEIGHT } ?? null ;

        return match ( true )
        {
            $made !== null                                                       => $made ,
            !is_int( $width ) || !is_int( $height ) || $width < 1 || $height < 1 => $bytes ,
            default                                                              => min( $bytes , (int) array_product( $size->dimensions( $width , $height ) ) ) ,
        } ;
    }

    /**
     * Returns the name of the copy of an image, and what opens it : the copy is made then, when it is missing.
     *
     * @param object    $media The image.
     * @param Catalogue $rules Its catalogue.
     * @param MediaSize $size  The size of the copy.
     *
     * @return array{0: string, 1: array{0: Closure():mixed}}
     */
    private function copy( object $media , Catalogue $rules , MediaSize $size ) :array
    {
        $mimeType = self::text( $media , Schema::ENCODING_FORMAT ) ;
        $written  = Catalogue::COPY_FORMATS[ $rules->formats[ 0 ] ] ;

        $open = function() use ( $media , $mimeType , $rules , $size , $written ) :mixed
        {
            self::restartTimer() ;

            $copy = $this->copier->copy( $rules , self::text( $media , MediaProp::STORAGE ) , self::text( $media , Schema::SHA256 ) , $mimeType , $size->name , $written ) ;

            return $copy->path === null ? null : fopen( $copy->path , 'rb' ) ;
        } ;

        return [ mediaFileName( $written , mediaCopyName( self::text( $media , Schema::NAME ) , $mimeType ) , self::text( $media , Schema::_KEY ) ) , [ $open ] ] ;
    }

    /**
     * Returns the key of the folder a document lies in : the last of its ancestors.
     *
     * @param object $document The document.
     *
     * @return string Empty at the root of a catalogue.
     */
    private static function folderOf( object $document ) :string
    {
        $ancestors = $document->{ MediaProp::ANCESTORS } ?? null ;
        $last      = is_array( $ancestors ) && $ancestors !== [] ? $ancestors[ array_key_last( $ancestors ) ] : null ;

        return is_string( $last ) ? $last : Char::EMPTY ;
    }

    /**
     * Returns the name of the file of a media, what opens it, and its size.
     *
     * @param object $media The media.
     *
     * @return array{0: string, 1: array{0: Closure():mixed, 1: int|null}}
     */
    private function original( object $media ) :array
    {
        $path = $this->pathOf( $media ) ;
        $size = $path === null ? false : filesize( $path ) ;
        $open = static function() use ( $path ) :mixed
        {
            self::restartTimer() ;

            return $path === null ? null : fopen( $path , 'rb' ) ;
        } ;

        return
        [
            mediaFileName( self::text( $media , Schema::ENCODING_FORMAT ) , self::text( $media , Schema::NAME ) , self::text( $media , Schema::_KEY ) ) ,
            [ $open , $size === false ? null : $size ] ,
        ] ;
    }

    /**
     * Returns the path of the original of a media.
     *
     * @param object $media The media.
     *
     * @return string|null Null when its file is not there, or its storage cannot be read.
     */
    private function pathOf( object $media ) :?string
    {
        $storage = $this->storages->get( self::text( $media , MediaProp::STORAGE ) ) ;
        $sha256  = self::text( $media , Schema::SHA256 ) ;

        return $storage === null || $sha256 === Char::EMPTY ? null : $storage->path( $sha256 ) ;
    }

    /**
     * Gives each file the time PHP lets a request run : an archive of many files takes more than one of them.
     *
     * @return void
     */
    private static function restartTimer() :void
    {
        $seconds = (int) ini_get( 'max_execution_time' ) ;

        if ( $seconds > 0 )
        {
            set_time_limit( $seconds ) ;
        }
    }

    /**
     * Returns the copy an image goes as.
     *
     * @param object $media The media.
     *
     * @return array{0: Catalogue, 1: MediaSize}|null Its catalogue and the size ; null for a media that goes as it is.
     */
    private function sizeOf( object $media ) :?array
    {
        $rules = $this->catalogues->get( self::text( $media , MediaProp::CATALOGUE ) ) ;
        $size  = $rules !== null && $rules->hasCopies() && mediaHasPixels( self::text( $media , Schema::ENCODING_FORMAT ) ) ? mediaLargestSize( $rules , $media ) : null ;

        return $rules === null || $size === null ? null : [ $rules , $size ] ;
    }

    /**
     * A property of a document, as a text.
     *
     * @param object $document The document.
     * @param string $property The property.
     *
     * @return string Empty when it is missing.
     */
    private static function text( object $document , string $property ) :string
    {
        $value = $document->{ $property } ?? null ;

        return is_string( $value ) ? $value : Char::EMPTY ;
    }
}
