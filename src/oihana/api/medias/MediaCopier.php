<?php

namespace oihana\api\medias ;

use Imagick ;
use ImagickException ;
use InvalidArgumentException ;
use LogicException ;
use Throwable ;

use oihana\api\medias\diagnosis\OrphanFile ;
use oihana\api\medias\enums\MediaCopies ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\enums\HashAlgorithm ;
use oihana\exceptions\BindException ;
use oihana\files\enums\ImageFormat ;
use oihana\files\enums\WriteImageOption ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;
use oihana\files\storage\Storage ;
use oihana\files\storage\StorageInventory ;
use oihana\models\interfaces\StreamModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaPicture ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\strings\key ;
use function oihana\files\formatFileSize ;
use function oihana\files\images\fitImage ;
use function oihana\files\images\imageHasAlpha ;
use function oihana\files\images\orientImage ;
use function oihana\files\images\writeImage ;
use function oihana\http\helpers\negotiation\negotiate ;

/**
 * The copies of the images of the media library : the images made smaller to the named sizes of their catalogue.
 *
 * A copy is made from the original — turned upright, fitted into the box of its size, never larger, written without
 * the data the photo tells of itself but its color profile — and kept in the storage of the copies of the storage of
 * its original ({@see Storages::cache()}), apart from the originals.
 *
 * **Its key is the SHA-256 hash of what made it** : the hash of the original, the name and the box of the size, the
 * format and the quality. A copy is stored like an original, by a hash, without a record ; a setting that changes gives
 * other keys, and the copies of the former setting are left to {@see prune()}. A copy is never lost for good : missing,
 * it is made again.
 *
 * **Its format is the one the reader accepts** (`Accept`), among the formats of the catalogue, in their order ; when
 * the reader accepts none of them, the copy falls back on PNG for an image with transparency, JPEG for another — made
 * only when it is asked for.
 *
 * ```php
 * $copy = $copier->copy( $catalogue , 'disk' , $sha256 , 'image/jpeg' , 'thumb' , 'image/avif,image/webp,*\/*' ) ;
 *
 * $copy->format ; // 'webp'
 * $copy->path ;   // '/srv/library/copies/3f/a2/3fa2…'
 * ```
 *
 * A media that is not an image has copies too when a picture is kept with it ({@see mediaPicture()}) : they are made from
 * that picture, whose hash and type are given in place of those of the media.
 *
 * The room of the copies is guarded as the room of the originals, by the `minFreeBytes` of their storage
 * ({@see Storages::minFreeBytes()}) ; it does not count in the room of a catalogue (`maxTotalBytes`) : a copy is made
 * again, and removed, at will.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final class MediaCopier
{
    /**
     * Creates the copier.
     *
     * @param Catalogues  $catalogues The catalogues.
     * @param Storages    $storages   The storages, of the originals and of the copies.
     * @param StreamModel $model      The model of the collection of the records, read by {@see makeAll()} and
     *                                {@see prune()}.
     * @param string|null $temporary  The directory of the files a copy is written to before it is stored ; the
     *                                temporary directory of the system when null.
     * @param MediaRoomAlerter|null $alerter Told when a copy is refused for want of room, to email the team ; null :
     *                                       only the caller knows.
     *
     * @throws InvalidArgumentException When a catalogue makes copies, and the storage of its originals keeps none.
     */
    public function __construct
    (
        private readonly Catalogues        $catalogues ,
        private readonly Storages          $storages   ,
        private readonly StreamModel       $model      ,
        ?string                            $temporary  = null ,
        private readonly ?MediaRoomAlerter $alerter    = null
    )
    {
        foreach ( $catalogues->keys() as $key )
        {
            $catalogue = $catalogues->get( $key ) ;

            if ( $catalogue === null || !$catalogue->hasCopies() )
            {
                continue ;
            }

            $storage = $storages->keyOf( $catalogue ) ;

            if ( $storages->cache( $storage ) === null )
            {
                throw new InvalidArgumentException
                (
                    sprintf( 'The catalogue "%s" makes copies, and its storage "%s" has no directory for them (cache).' , $key , $storage )
                ) ;
            }
        }

        $this->temporary = $temporary ?? sys_get_temp_dir() ;
    }

    /**
     * The type a reader who sends no `Accept` takes : anything.
     */
    public const string ANY_TYPE = '*/*' ;

    /**
     * The bind variable of the nature, when the records are read.
     */
    public const string BIND_NATURE = 'mediaCopierNature' ;

    /**
     * The format of a copy for a reader who accepts none of the catalogue, when the image has no transparency.
     */
    public const string FALLBACK_OPAQUE = ImageFormat::JPEG ;

    /**
     * The format of a copy for a reader who accepts none of the catalogue, when the image has transparency.
     */
    public const string FALLBACK_TRANSPARENT = ImageFormat::PNG ;

    /**
     * The fields of a record the copies read.
     */
    public const array FIELDS =
    [
        Schema::_KEY            => Filter::DEFAULT ,
        Schema::ENCODING_FORMAT => Filter::DEFAULT ,
        Schema::SHA256          => Filter::DEFAULT ,
        MediaProp::CATALOGUE    => Filter::DEFAULT ,
        MediaProp::COMPANIONS   => Filter::DEFAULT ,
        MediaProp::STORAGE      => Filter::DEFAULT ,
    ] ;

    /**
     * The start of the name of the file a copy is written to before it is stored.
     */
    public const string TEMPORARY_PREFIX = 'media-copy-' ;

    /**
     * The directory of the files a copy is written to before it is stored.
     */
    private string $temporary ;

    /**
     * Returns the bytes of a copy of an image already made, in the first format of its catalogue : the format a reader
     * who accepts it gets, and the one an archive holds. Nothing is made, nor read but its size.
     *
     * ```php
     * $copier->bytesOf( $catalogue , 'disk' , $sha256 , 'image/jpeg' , 'large' ) ; // 119808 ; null before the copy is made
     * ```
     *
     * @param Catalogue $catalogue The catalogue of the media.
     * @param string    $storage   The key of the storage of its original — the storage of its record.
     * @param string    $sha256    The SHA-256 hash of its original.
     * @param string    $mimeType  The MIME type of its original.
     * @param string    $size      The name of the size.
     *
     * @return int|null The bytes ; null when the copy is not made yet, when the media has no copy of that size, or when
     *                  its storage keeps no copies.
     */
    public function bytesOf( Catalogue $catalogue , string $storage , string $sha256 , string $mimeType , string $size ) :?int
    {
        $box    = $catalogue->hasCopies() && mediaHasPixels( $mimeType ) ? $catalogue->size( $size ) : null ;
        $copies = $this->storages->cache( $storage ) ;
        $format = $catalogue->formats[ 0 ] ?? null ;

        if ( $box === null || $copies === null || $format === null )
        {
            return null ;
        }

        try
        {
            return $copies->size( $this->key( $sha256 , $box , $format , $catalogue->quality ) ) ;
        }
        catch ( StorageException )
        {
            return null ;
        }
    }

    /**
     * Returns a copy of an image, made when it is missing.
     *
     * @param Catalogue $catalogue The catalogue of the media.
     * @param string    $storage   The key of the storage of its original — the storage of its record.
     * @param string    $sha256    The SHA-256 hash of its original.
     * @param string    $mimeType  The MIME type of its original.
     * @param string    $size      The name of the size.
     * @param string    $accept    The `Accept` header of the reader ; anything when empty.
     *
     * @return MediaCopy
     *
     * @throws MediaRejectedException When the media has no copy of that size — {@see MediaRejection::UNKNOWN_SIZE} —,
     *                                or the storage of the copies has no room left — {@see MediaRejection::STORAGE_FULL}.
     * @throws ImagickException       When the original cannot be read, or the copy cannot be written.
     * @throws FileException          When the copy cannot be written.
     * @throws StorageException       When the original is missing, or the copy cannot be stored.
     */
    public function copy( Catalogue $catalogue , string $storage , string $sha256 , string $mimeType , string $size , string $accept = Char::EMPTY ) :MediaCopy
    {
        $box = $catalogue->hasCopies() && mediaHasPixels( $mimeType ) ? $catalogue->size( $size ) : null ;

        if ( $box === null )
        {
            throw new MediaRejectedException
            (
                MediaRejection::UNKNOWN_SIZE ,
                $catalogue->key ,
                sprintf( 'The media has no copy of the size "%s" ; the catalogue "%s" makes %s.' , $size , $catalogue->key , $this->sizesOf( $catalogue ) )
            ) ;
        }

        [ $originals , $copies , $minFreeBytes ] = $this->storagesOf( $storage ) ;

        $format = $this->negotiate( $catalogue , $accept ) ?? $this->fallback( $catalogue , $originals , $copies , $sha256 , $box ) ;
        $key    = $this->key( $sha256 , $box , $format , $catalogue->quality ) ;

        if ( !$copies->has( $key ) )
        {
            $this->make( $catalogue->key , $storage , $originals , $copies , $minFreeBytes , $sha256 , $box , $format , $catalogue->quality , $key ) ;
        }

        return new MediaCopy( $storage , $key , $format , Catalogue::COPY_FORMATS[ $format ] , $copies->path( $key ) ) ;
    }

    /**
     * Returns the key of a copy : the SHA-256 hash of its original, of its size, of its format and of its quality.
     *
     * @param string    $sha256  The SHA-256 hash of the original.
     * @param MediaSize $size    The size.
     * @param string    $format  The format.
     * @param int       $quality The quality.
     *
     * @return string
     */
    public function key( string $sha256 , MediaSize $size , string $format , int $quality ) :string
    {
        return hash
        (
            HashAlgorithm::SHA256 ,
            implode( Char::PIPE , [ $sha256 , $size->name , $size->width , $size->height ?? 0 , $size->fit , $format , $quality ] )
        ) ;
    }

    /**
     * Makes the copies that are missing — in every format of their catalogue, not the fallbacks —, for the catalogues
     * whose copies are made after the sending (`upload`), or for one catalogue, whatever its moment.
     *
     * The records in the trash keep their copies, and get the missing ones : restored, they are read at once. A copy
     * that cannot be made is reported, and the others go on.
     *
     * @param string|null $catalogue The key of one catalogue ; null for every catalogue `upload`.
     *
     * @return MediaCopiesRun
     *
     * @throws BindException
     * @throws InvalidArgumentException When the catalogue given is not declared, or makes no copies.
     */
    public function makeAll( ?string $catalogue = null ) :MediaCopiesRun
    {
        $catalogues = $this->catalogues( $catalogue ) ;

        $made     = 0 ;
        $present  = 0 ;
        $failures = [] ;

        foreach ( $this->records() as [ $key , $catalogueKey , $storage , $sha256 ] )
        {
            $rules = $catalogues[ $catalogueKey ] ?? null ;

            if ( $rules === null )
            {
                continue ;
            }

            foreach ( $rules->sizes as $size )
            {
                foreach ( $rules->formats as $format )
                {
                    try
                    {
                        [ $originals , $copies , $minFreeBytes ] = $this->storagesOf( $storage ) ;

                        $copyKey = $this->key( $sha256 , $size , $format , $rules->quality ) ;

                        if ( $copies->has( $copyKey ) )
                        {
                            $present++ ;
                            continue ;
                        }

                        $this->make( $catalogueKey , $storage , $originals , $copies , $minFreeBytes , $sha256 , $size , $format , $rules->quality , $copyKey ) ;
                        $made++ ;
                    }
                    catch ( Throwable $exception )
                    {
                        $failures[] = sprintf( '%s · %s · %s · %s : %s' , $key , $catalogueKey , $size->name , $format , $exception->getMessage() ) ;
                    }
                }
            }
        }

        return new MediaCopiesRun( $made , $present , $failures ) ;
    }

    /**
     * Removes the copies no record and no setting expects any more : the copies of a media purged, of a size or a
     * format removed, of a quality changed. A record in the trash keeps its copies.
     *
     * Every copy a record may be read in is expected — the formats of its catalogue and both fallbacks. Only a storage
     * of copies that lists itself ({@see StorageInventory}) is searched.
     *
     * @param bool $apply Whether to remove them ; false only lists them.
     *
     * @return list<OrphanFile> The copies removed — or that would be —, by the key of the storage of their originals.
     *
     * @throws BindException
     * @throws StorageException When a storage of copies cannot be read, or a copy cannot be removed.
     */
    public function prune( bool $apply = false ) :array
    {
        $expected = [] ;

        foreach ( $this->records() as [ , $catalogueKey , $storage , $sha256 ] )
        {
            $rules = $this->catalogues->get( $catalogueKey ) ;

            if ( $rules === null || !$rules->hasCopies() )
            {
                continue ;
            }

            $formats = array_unique( [ ...$rules->formats , self::FALLBACK_OPAQUE , self::FALLBACK_TRANSPARENT ] ) ;

            foreach ( $rules->sizes as $size )
            {
                foreach ( $formats as $format )
                {
                    $expected[ $storage ][ $this->key( $sha256 , $size , $format , $rules->quality ) ] = true ;
                }
            }
        }

        $stale = [] ;

        foreach ( $this->storages->cacheKeys() as $storage )
        {
            $copies = $this->storages->cache( $storage ) ;

            if ( !$copies instanceof StorageInventory )
            {
                continue ;
            }

            $found = [] ;

            foreach ( $copies->keys() as $key )
            {
                if ( !isset( $expected[ $storage ][ $key ] ) )
                {
                    $found[] = new OrphanFile( $storage , $key , $copies->size( $key ) , $copies->modified( $key ) ) ;
                }
            }

            if ( $apply )
            {
                foreach ( $found as $copy )
                {
                    $copies->delete( $copy->key ) ;
                }
            }

            $stale = [ ...$stale , ...$found ] ;
        }

        return $stale ;
    }

    /**
     * The catalogues a run of the copies covers, by key.
     *
     * @return array<string, Catalogue>
     *
     * @throws InvalidArgumentException When the catalogue given is not declared, or makes no copies.
     */
    private function catalogues( ?string $key ) :array
    {
        if ( $key !== null )
        {
            $catalogue = $this->catalogues->get( $key ) ;

            if ( $catalogue === null || !$catalogue->hasCopies() )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue "%s" is not declared, or makes no copies.' , $key ) ) ;
            }

            return [ $key => $catalogue ] ;
        }

        $catalogues = [] ;

        foreach ( $this->catalogues->keys() as $catalogueKey )
        {
            $catalogue = $this->catalogues->get( $catalogueKey ) ;

            if ( $catalogue !== null && $catalogue->hasCopies() && $catalogue->copies === MediaCopies::UPLOAD )
            {
                $catalogues[ $catalogueKey ] = $catalogue ;
            }
        }

        return $catalogues ;
    }

    /**
     * The format of a copy for a reader who accepts none of the catalogue : the fallback already made, or the one the
     * image asks for — PNG when it has transparency, JPEG otherwise.
     *
     * A copy already made tells the fallback only in a format the catalogue does not make : a JPEG copy of a catalogue
     * that makes JPEG says nothing of the transparency of its image.
     *
     * @throws ImagickException When the original cannot be read.
     * @throws StorageException When the original is missing.
     */
    private function fallback( Catalogue $catalogue , Storage $originals , Storage $copies , string $sha256 , MediaSize $size ) :string
    {
        foreach ( [ self::FALLBACK_TRANSPARENT , self::FALLBACK_OPAQUE ] as $format )
        {
            if ( !in_array( $format , $catalogue->formats , true ) && $copies->has( $this->key( $sha256 , $size , $format , $catalogue->quality ) ) )
            {
                return $format ;
            }
        }

        $image = $this->open( $originals , $sha256 ) ;

        try
        {
            return imageHasAlpha( $image ) ? self::FALLBACK_TRANSPARENT : self::FALLBACK_OPAQUE ;
        }
        finally
        {
            $image->clear() ;
        }
    }

    /**
     * Makes a copy, and stores it.
     *
     * @throws MediaRejectedException When the storage of the copies has no room left.
     * @throws ImagickException       When the original cannot be read, or the copy cannot be written.
     * @throws FileException          When the copy cannot be written.
     * @throws LogicException         When no temporary file can be made.
     * @throws StorageException       When the original is missing, or the copy cannot be stored.
     */
    private function make( string $catalogue , string $storage , Storage $originals , Storage $copies , ?int $minFreeBytes , string $sha256 , MediaSize $size , string $format , int $quality , string $key ) :void
    {
        $temporary = tempnam( $this->temporary , self::TEMPORARY_PREFIX ) ;

        if ( $temporary === false )
        {
            throw new LogicException( 'No temporary file can be made to write a copy.' ) ;
        }

        $image = null ;

        try
        {
            $image = $this->open( $originals , $sha256 ) ;

            orientImage( $image ) ;
            fitImage( $image , $size->width , $size->height , $size->fit ) ;

            writeImage
            (
                $image ,
                $temporary ,
                [
                    WriteImageOption::FORMAT  => $format ,
                    WriteImageOption::QUALITY => $quality ,
                ]
            ) ;

            clearstatcache( true , $temporary ) ;

            $this->guardRoom( $catalogue , $storage , $copies , $minFreeBytes , (int) filesize( $temporary ) ) ;

            $copies->put( $key , $temporary ) ;
        }
        finally
        {
            $image?->clear() ;

            if ( is_file( $temporary ) )
            {
                unlink( $temporary ) ;
            }
        }
    }

    /**
     * Refuses a copy that would leave the storage of the copies with less room than the `minFreeBytes` of its storage.
     *
     * @throws MediaRejectedException When there is no room left.
     */
    private function guardRoom( string $catalogue , string $storage , Storage $copies , ?int $minFreeBytes , int $size ) :void
    {
        if ( $minFreeBytes === null || !$copies instanceof StorageInventory )
        {
            return ;
        }

        $free = $copies->freeBytes() ;

        if ( $free !== null && $free - $size < $minFreeBytes )
        {
            $this->alerter?->refusedStorage( $storage , $free , $minFreeBytes , copies : true ) ;

            throw new MediaRejectedException
            (
                MediaRejection::STORAGE_FULL ,
                $catalogue ,
                sprintf( 'The storage of the copies has %s left, under the %s it keeps free.' , formatFileSize( $free ) , formatFileSize( $minFreeBytes ) )
            ) ;
        }
    }

    /**
     * The format of the catalogue the reader accepts, in the order of the catalogue ; null when it accepts none.
     */
    private function negotiate( Catalogue $catalogue , string $accept ) :?string
    {
        $types = array_map( static fn( string $format ) :string => Catalogue::COPY_FORMATS[ $format ] , $catalogue->formats ) ;
        $type  = negotiate( trim( $accept ) === Char::EMPTY ? self::ANY_TYPE : $accept , $types ) ;

        if ( $type === null )
        {
            return null ;
        }

        $format = array_search( $type , Catalogue::COPY_FORMATS , true ) ;

        return is_string( $format ) ? $format : null ;
    }

    /**
     * Opens the first image of an original.
     *
     * @throws ImagickException When the original cannot be read.
     * @throws StorageException When the original is missing.
     */
    private function open( Storage $originals , string $sha256 ) :Imagick
    {
        $path = $originals->path( $sha256 ) ?? throw new StorageException( sprintf( 'The original "%s" is missing.' , $sha256 ) ) ;

        return new Imagick( $path . Char::LEFT_BRACKET . 0 . Char::RIGHT_BRACKET ) ;
    }

    /**
     * Reads the hosted records that have an image to make copies from ({@see mediaPicture()}), one at a time, with what
     * the copies need — the trash included.
     *
     * @return iterable<array{0: string, 1: string, 2: string, 3: string}> key, catalogue, storage, hash of the image.
     *
     * @throws BindException
     */
    private function records() :iterable
    {
        $binds = [] ;

        $records = $this->model->stream
        ([
            Arango::CONDITIONS   => [ equal( key( MediaProp::NATURE , AQL::DOC ) , aqlBind( MediaNature::HOSTED , $binds , self::BIND_NATURE ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        foreach ( $records as $record )
        {
            if ( !is_object( $record ) )
            {
                continue ;
            }

            $text = static fn( string $property ) :string => is_string( $record->{ $property } ?? null ) ? $record->{ $property } : Char::EMPTY ;

            $picture = mediaPicture( $record ) ;
            $storage = $text( MediaProp::STORAGE ) ;

            if ( $picture === null || $storage === Char::EMPTY )
            {
                continue ;
            }

            yield [ $text( Schema::_KEY ) , $text( MediaProp::CATALOGUE ) , $storage , $picture->sha256 ] ;
        }
    }

    /**
     * The names of the sizes of a catalogue, for a message.
     */
    private function sizesOf( Catalogue $catalogue ) :string
    {
        if ( !$catalogue->hasCopies() )
        {
            return 'no copy' ;
        }

        return implode( ', ' , array_map( static fn( MediaSize $size ) :string => $size->name , $catalogue->sizes ) ) ;
    }

    /**
     * The storage of the originals, the storage of the copies of a key, and the room it keeps free.
     *
     * @return array{0: Storage, 1: Storage, 2: int|null}
     *
     * @throws StorageException When the storage is not declared, or keeps no copies.
     */
    private function storagesOf( string $storage ) :array
    {
        return
        [
            $this->storages->get( $storage )   ?? throw new StorageException( sprintf( 'The storage "%s" is not declared.' , $storage ) ) ,
            $this->storages->cache( $storage ) ?? throw new StorageException( sprintf( 'The storage "%s" keeps no copies.' , $storage ) ) ,
            $this->storages->minFreeBytes( $storage ) ,
        ] ;
    }
}
