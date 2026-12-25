<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;
use LogicException ;

use oihana\api\medias\embeds\MediaEmbedRecorder ;
use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaExifData ;
use oihana\api\medias\enums\MediaLinkField ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaPhotoRule ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\api\medias\enums\MediaSource ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\StorageException ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaAssertSafeRecord ;
use function oihana\api\medias\helpers\mediaAutoPublication ;
use function oihana\api\medias\helpers\mediaExisting ;
use function oihana\api\medias\helpers\mediaFormat ;
use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\numerics\sum ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\strings\key ;
use function oihana\files\formatFileSize ;
use function oihana\files\matchesMimeType ;

/**
 * Moves a media from its catalogue to another one : the same record, the same key, the same file.
 *
 * The target is checked as a sending would check the file, with what the record already tells — only a SVG is read
 * again —, in this order, and the first that fails refuses the move with a {@see MediaRejectedException} :
 *
 * 1. the media is there, out of the trash ;
 * 2. the target exists, and takes new media — the catalogue it leaves may be archived ;
 * 3. the target is not the catalogue it is in ;
 * 4. its type, its weight and its pixels are ones the target takes — and its type one the media library takes
 *    ({@see MediaTypes}), as when a file comes in ; for a media of another site, that has no file, the target takes the
 *    media of this site, and so does the media library ({@see MediaEmbeds}) ;
 * 5. the `duplicates` rule of the target : `allow` lets it in ; `refuse` and `reuse` refuse it, naming the record that
 *    already holds the file, or the media of another site (`details.media`) — two records are never merged ;
 * 6. the files of the target, its trash included, stay within its `maxTotalBytes` ;
 * 7. the folder given is one of the target — else an {@see InvalidArgumentException} ;
 * 8. every property the media is linked to takes the target — else the links, in `details.usages` ;
 * 9. a SVG does no more than draw ({@see mediaAssertSafeRecord()}) — else what was found, in `details.threats` : it may have
 *    come in before the way in looked into it, and the target may be public ;
 * 10. a media the resources use stays shown there : a move that ends its publication, or puts it in a closed folder, is
 *     confirmed first, and refused when a property needs the media ({@see MediaAttacher::assertReleasable()}).
 *
 * Then the record is written once : its catalogue ; its folder, the root of the target when none is given ; the data
 * of the photo the target drops (`contentLocation`, `dateCreated`, the author and the camera of `exifData`) — never
 * `caption` nor `keywords`, which a person may have written ; a data the target asks for (`ask`) stays, the question was
 * answered when the file came in ; its publication, ended when the target is not public, and begun when the target publishes
 * its files as soon as they enter ({@see mediaAutoPublication()}).
 *
 * **The file does not move** : it stays on its storage, and the record keeps its `storage`. The copies are those of
 * the target, made when they are asked for ; the former ones go with the prune of the copies.
 *
 * ```php
 * $mover->move( '100042' , 'library' ) ;                  // at the root of library
 * $mover->move( '100042' , 'library' , folder : '2201' ) ; // in a folder of library
 * $mover->check( '100042' , 'files' ) ;                   // throws : typeNotAllowed, nothing written
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaMover
{
    /**
     * Creates the move.
     *
     * @param Catalogues            $catalogues The catalogues.
     * @param ListModel&UpdateModel $model      The model of the collection of the records.
     * @param MediaFolders|null     $folders    The folders ; needed to move a media into a folder.
     * @param MediaAttacher|null    $attacher   The links between the media and the resources ; null checks none.
     * @param MediaProperties|null  $properties The properties of the types of resource, which name their catalogues ;
     *                                          needed with the links.
     * @param MediaTypes            $types      The types of file the media library takes : a media of any other does
     *                                          not move, whatever the target says.
     * @param MediaShares|null      $shares     The shares of the media library : those of a media that moves are
     *                                          removed ; null removes none.
     * @param MediaShareLinks|null  $links      The share links : those of a media that moves are removed ; null removes
     *                                          none.
     * @param MediaEmbeds           $embeds     The sites whose media the instance takes : a media of any other does not
     *                                          move, whatever the target says.
     * @param Storages|null         $storages   The storages, to read a SVG again ; null reads none, and lets it move.
     */
    public function __construct
    (
        private Catalogues            $catalogues ,
        private ListModel&UpdateModel $model ,
        private ?MediaFolders         $folders    = null ,
        private ?MediaAttacher        $attacher   = null ,
        private ?MediaProperties      $properties = null ,
        private MediaTypes            $types      = new MediaTypes() ,
        private ?MediaShares          $shares     = null ,
        private ?MediaShareLinks      $links      = null ,
        private MediaEmbeds           $embeds     = new MediaEmbeds() ,
        private ?Storages             $storages   = null
    )
    {
    }

    /**
     * The bind variable of the catalogue, when its room or a duplicate is looked for.
     */
    public const string BIND_CATALOGUE = 'mediaMoverCatalogue' ;

    /**
     * The bind variable of the closed folder the media goes to, when a duplicate is looked for.
     */
    public const string BIND_CLOSED_IN = 'mediaMoverClosedIn' ;

    /**
     * The bind variable of the key of the media read.
     */
    public const string BIND_KEY = 'mediaMoverKey' ;

    /**
     * The bind variable of the hash, when a duplicate is looked for.
     */
    public const string BIND_SHA256 = 'mediaMoverSha256' ;

    /**
     * The variable of the sum of the sizes of the files of a catalogue.
     */
    public const string BYTES = 'bytes' ;

    /**
     * The fields of the record a move reads.
     */
    public const array FIELDS =
    [
        Schema::_KEY             => Filter::DEFAULT ,
        Schema::ADDITIONAL_TYPE  => Filter::DEFAULT ,
        Schema::CONTENT_LOCATION => Filter::DEFAULT ,
        Schema::CONTENT_SIZE     => Filter::NUMBER  ,
        Schema::DATE_CREATED     => Filter::DEFAULT ,
        Schema::DATE_PUBLISHED   => Filter::DEFAULT ,
        Schema::ENCODING_FORMAT  => Filter::DEFAULT ,
        Schema::EXIF_DATA        => Filter::DEFAULT ,
        Schema::EXPIRES          => Filter::DEFAULT ,
        Schema::HEIGHT           => Filter::NUMBER  ,
        Schema::IS_PART_OF       => Filter::DEFAULT ,
        Schema::SHA256           => Filter::DEFAULT ,
        Schema::WIDTH            => Filter::NUMBER  ,
        MediaProp::CATALOGUE     => Filter::DEFAULT ,
        MediaProp::CLOSED_IN     => Filter::DEFAULT ,
        MediaProp::NATURE        => Filter::DEFAULT ,
        MediaProp::SOURCE        => Filter::DEFAULT ,
        MediaProp::STORAGE       => Filter::DEFAULT ,
    ] ;

    /**
     * The detail of a refusal that names the record already holding the file, in the target.
     */
    public const string MEDIA = 'media' ;

    /**
     * The entries of `exifData` each data of the photo writes.
     */
    public const array PHOTO_EXIF =
    [
        MediaPhotoData::AUTHOR => [ MediaExifData::AUTHOR , MediaExifData::COPYRIGHT ] ,
        MediaPhotoData::CAMERA => [ MediaExifData::MAKE   , MediaExifData::MODEL     ] ,
    ] ;

    /**
     * The field each data of the photo writes alone ; `caption` and `keywords`, which a person may write too, are not.
     */
    public const array PHOTO_FIELDS =
    [
        MediaPhotoData::DATE_CREATED => Schema::DATE_CREATED     ,
        MediaPhotoData::LOCATION     => Schema::CONTENT_LOCATION ,
    ] ;

    /**
     * The detail of a refusal that lists the links whose property does not take the target.
     */
    public const string USAGES = 'usages' ;

    /**
     * Checks that a media may move to a catalogue, and writes nothing.
     *
     * @param string      $key       The key of the media.
     * @param string      $catalogue The key of the target.
     * @param string|null $folder    The key of a folder of the target ; null for its root.
     * @param bool        $confirmed Whether the caller confirms that the resources that use the media no longer show it.
     *
     * @return object The record, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the folder is not one of the target.
     * @throws LogicException           When no temporary file can be made to read a SVG.
     * @throws MediaRejectedException   When the move is refused.
     * @throws StorageException         When the storage of a SVG cannot be read.
     */
    public function check( string $key , string $catalogue , ?string $folder = null , bool $confirmed = false ) :object
    {
        $media = $this->read( $key ) ?? throw new MediaRejectedException
        (
            MediaRejection::UNKNOWN_MEDIA ,
            $catalogue ,
            sprintf( 'No media "%s" out of the trash can be moved.' , $key )
        ) ;

        $rules = $this->catalogues->open( $catalogue ) ;

        if ( self::text( $media->{ MediaProp::CATALOGUE } ?? null ) === $catalogue )
        {
            throw new MediaRejectedException( MediaRejection::SAME_CATALOGUE , $catalogue , sprintf( 'The media "%s" is already in the catalogue "%s".' , $key , $catalogue ) ) ;
        }

        if ( self::isEmbedded( $media ) )
        {
            $this->assertEmbed( $media , $rules ) ;
        }
        else
        {
            $this->assertFile( $media , $rules ) ;
        }

        $closedIn = $this->folders?->closedInOf( $folder ) ;

        $this->assertNoDuplicate( $media , $rules , $closedIn ) ;
        $this->assertRoom( $media , $rules ) ;

        if ( $folder !== null && $this->folders?->belongsTo( $folder , $catalogue ) !== true )
        {
            throw new InvalidArgumentException( 'The folder must be a folder of the catalogue.' ) ;
        }

        $this->assertLinks( $key , $catalogue ) ;
        $this->assertSvg( $media , $rules ) ;

        $unpublished = !$rules->public && ( $media->{ Schema::DATE_PUBLISHED } ?? null ) !== null ;
        $hidden      = $closedIn !== null && ( $media->{ MediaProp::CLOSED_IN } ?? null ) === null ;

        if ( $unpublished || $hidden )
        {
            $this->attacher?->assertReleasable( [ $key ] , $confirmed ) ;
        }

        return $media ;
    }

    /**
     * Returns the keys of the media of a catalogue out of the trash, of the types given — all when none is. `video/*` takes
     * the videos of another site too, `audio/*` its sounds ({@see mediaFormat()}).
     *
     * @param string       $catalogue The key of the catalogue.
     * @param list<string> $mimeTypes The types : `image/png`, `image/*`… ; empty for all.
     *
     * @return list<string>
     *
     * @throws BindException
     */
    public function keys( string $catalogue , array $mimeTypes = [] ) :array
    {
        $binds = [] ;

        $records = $this->model->list
        ([
            Arango::CONDITIONS   =>
            [
                equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $catalogue , $binds , self::BIND_CATALOGUE ) ) ,
                mediaTrashCondition() ,
            ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT , Schema::ADDITIONAL_TYPE => Filter::DEFAULT , Schema::ENCODING_FORMAT => Filter::DEFAULT ] ,
        ]) ;

        $keys = [] ;

        foreach ( $records as $record )
        {
            $key = is_object( $record ) ? self::text( $record->{ Schema::_KEY } ?? null ) : '' ;

            if ( is_object( $record ) && $key !== '' && ( $mimeTypes === [] || matchesMimeType( mediaFormat( $record ) , $mimeTypes ) ) )
            {
                $keys[] = $key ;
            }
        }

        return $keys ;
    }

    /**
     * Moves a media to a catalogue, once {@see check()} lets it — with the path of its folder, `ancestors`, and the closed
     * folder it lies in, `closedIn`. Its shares and its share links are removed : those who govern the target decide who
     * sees it.
     *
     * @param string      $key       The key of the media.
     * @param string      $catalogue The key of the target.
     * @param string|null $folder    The key of a folder of the target ; null for its root.
     * @param string|null $account   The key of the user who moves it, who publishes it when the target does so at once ;
     *                               null for a service, or from the console.
     * @param bool        $confirmed Whether the caller confirms that the resources that use the media no longer show it.
     *
     * @return array<string, mixed> The fields written.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the folder is not one of the target.
     * @throws LogicException           When no temporary file can be made to read a SVG.
     * @throws MediaRejectedException   When the move is refused.
     * @throws StorageException         When the storage of a SVG cannot be read.
     */
    public function move( string $key , string $catalogue , ?string $folder = null , ?string $account = null , bool $confirmed = false ) :array
    {
        $media    = $this->check( $key , $catalogue , $folder , $confirmed ) ;
        $rules    = $this->catalogues->get( $catalogue ) ;
        $closedIn = $this->folders?->closedInOf( $folder ) ;

        $fields =
        [
            MediaProp::CATALOGUE => $catalogue ,
            Schema::IS_PART_OF   => $folder ,
            MediaProp::ANCESTORS => $folder === null ? [] : ( $this->folders?->ancestorsOf( $folder ) ?? [ $folder ] ) ,
            ...( $rules === null ? [] : $this->dropped( $media , $rules ) ) ,
        ] ;

        if ( $closedIn !== ( $media->{ MediaProp::CLOSED_IN } ?? null ) )
        {
            $fields[ MediaProp::CLOSED_IN ] = $closedIn ;
        }

        if ( $rules?->public !== true )
        {
            $fields[ Schema::DATE_PUBLISHED   ] = null ;
            $fields[ MediaProp::PUBLISHED_BY ] = null ;
        }

        $fields = [ ...$fields , ...mediaAutoPublication( $rules , [ ...get_object_vars( $media ) , MediaProp::CLOSED_IN => $closedIn ] , $account ) ] ;

        $this->model->update( [ Arango::DOC => $fields , Arango::VALUE => $key ] ) ;

        $this->folders?->settle( MediaShareObject::MEDIA , $key , $folder , $closedIn ) ;

        $this->shares?->removeOf( MediaShareObject::MEDIA , $key ) ;
        $this->links?->removeOf( MediaShareObject::MEDIA , $key ) ;

        return $fields ;
    }

    /**
     * Refuses a media of another site the target does not take, or the media library no longer does.
     *
     * @throws MediaRejectedException
     */
    private function assertEmbed( object $media , Catalogue $rules ) :void
    {
        [ $site ] = self::sourceOf( $media ) ;

        if ( !$rules->takes( $media ) )
        {
            throw new MediaRejectedException( MediaRejection::EMBED_NOT_ALLOWED , $rules->key , sprintf( 'The catalogue "%s" does not take the media of the site "%s".' , $rules->key , $site ) ) ;
        }

        if ( !$this->embeds->knows( $site ) )
        {
            throw new MediaRejectedException( MediaRejection::EMBED_NOT_ALLOWED , $rules->key , sprintf( 'The media library does not take the media of the site "%s".' , $site ) ) ;
        }
    }

    /**
     * Refuses a file the target does not take : its type, its weight, its pixels ; or a type the media library does
     * not take.
     *
     * @throws MediaRejectedException
     */
    private function assertFile( object $media , Catalogue $rules ) :void
    {
        $mimeType = self::text( $media->{ Schema::ENCODING_FORMAT } ?? null ) ;
        $size     = self::number( $media->{ Schema::CONTENT_SIZE    } ?? null ) ;

        if ( !matchesMimeType( $mimeType , $rules->mimeTypes ) )
        {
            throw new MediaRejectedException( MediaRejection::TYPE_NOT_ALLOWED , $rules->key , sprintf( 'The catalogue "%s" does not take the type "%s".' , $rules->key , $mimeType ) ) ;
        }

        if ( !$this->types->admits( $mimeType ) )
        {
            throw new MediaRejectedException( MediaRejection::TYPE_NOT_ALLOWED , $rules->key , sprintf( 'The media library does not take the type "%s".' , $mimeType ) ) ;
        }

        if ( $size > $rules->maxBytes )
        {
            throw new MediaRejectedException( MediaRejection::TOO_LARGE , $rules->key , sprintf( 'The file weighs %d bytes, the catalogue "%s" takes %d at most.' , $size , $rules->key , $rules->maxBytes ) ) ;
        }

        $width  = self::number( $media->{ Schema::WIDTH  } ?? null ) ;
        $height = self::number( $media->{ Schema::HEIGHT } ?? null ) ;

        if ( mediaHasPixels( $mimeType ) && $rules->maxPixels !== null && $width * $height > $rules->maxPixels )
        {
            throw new MediaRejectedException
            (
                MediaRejection::TOO_MANY_PIXELS ,
                $rules->key ,
                sprintf( 'The image has %d × %d pixels, the catalogue "%s" takes %d at most.' , $width , $height , $rules->key , $rules->maxPixels )
            ) ;
        }
    }

    /**
     * Refuses a move the links of the media do not allow : a property that does not take the target.
     *
     * @throws BindException
     * @throws MediaRejectedException
     */
    private function assertLinks( string $key , string $catalogue ) :void
    {
        if ( $this->attacher === null || $this->properties === null )
        {
            return ;
        }

        $refused = [] ;

        foreach ( $this->attacher->usages( $key ) as $link )
        {
            $property = $this->properties->get
            (
                self::text( $link->{ Schema::ADDITIONAL_TYPE   } ?? null ) ,
                self::text( $link->{ MediaLinkField::PROPERTY } ?? null )
            ) ;

            if ( $property !== null && !in_array( $catalogue , $property->catalogues , true ) )
            {
                $refused[] = $link ;
            }
        }

        if ( $refused !== [] )
        {
            throw new MediaRejectedException
            (
                MediaRejection::NOT_ADMITTED ,
                $catalogue ,
                sprintf( 'The media "%s" is linked to %d properties that do not take the catalogue "%s" : detach it first.' , $key , count( $refused ) , $catalogue ) ,
                details : [ self::USAGES => $refused ]
            ) ;
        }
    }

    /**
     * Refuses a media the target already holds, unless it allows duplicates. A closed folder counts apart : its records
     * for a media that goes there, none of them for any other.
     *
     * @throws BindException
     * @throws MediaRejectedException
     */
    private function assertNoDuplicate( object $media , Catalogue $rules , ?string $closedIn ) :void
    {
        $binds    = [] ;
        $identity = self::identity( $media , $binds ) ;

        if ( $rules->duplicates === MediaDuplicates::ALLOW || $identity === [] )
        {
            return ;
        }

        $conditions =
        [
            equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $rules->key , $binds , self::BIND_CATALOGUE ) ) ,
            ...$identity ,
            equal( key( MediaProp::CLOSED_IN , AQL::DOC ) , $closedIn === null ? AQL::NULL : aqlBind( $closedIn , $binds , self::BIND_CLOSED_IN ) ) ,
        ] ;

        $existing = mediaExisting( $this->model , $conditions , $binds , fields : [ Schema::_KEY => Filter::DEFAULT ] ) ;

        if ( $existing !== null )
        {
            $other = self::text( $existing->{ Schema::_KEY } ?? null ) ;

            throw new MediaRejectedException
            (
                MediaRejection::DUPLICATE ,
                $rules->key ,
                sprintf( 'The catalogue "%s" already holds this %s, in the media "%s".' , $rules->key , self::isEmbedded( $media ) ? 'media of another site' : 'file' , $other ) ,
                details : [ self::MEDIA => $other ]
            ) ;
        }
    }

    /**
     * Refuses a file the target has no room for : its files, its trash included, within its `maxTotalBytes`. The file
     * does not move, its storage takes nothing more. A media of another site takes no room.
     *
     * @throws BindException
     * @throws MediaRejectedException
     */
    private function assertRoom( object $media , Catalogue $rules ) :void
    {
        if ( $rules->maxTotalBytes === null || self::isEmbedded( $media ) )
        {
            return ;
        }

        $binds = [] ;

        $row = $this->model->list
        ([
            Arango::CONDITIONS => [ equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $rules->key , $binds , self::BIND_CATALOGUE ) ) ] ,
            Arango::BINDS      => $binds ,
            Arango::COLLECT    => [ AQL::AGGREGATE => [ self::BYTES => sum( key( Schema::CONTENT_SIZE , AQL::DOC ) ) ] ] ,
        ])[ 0 ] ?? null ;

        $used = is_object( $row ) ? self::number( $row->{ self::BYTES } ?? 0 ) : 0 ;
        $size = self::number( $media->{ Schema::CONTENT_SIZE } ?? null ) ;

        if ( $used + $size > $rules->maxTotalBytes )
        {
            throw new MediaRejectedException
            (
                MediaRejection::CATALOGUE_FULL ,
                $rules->key ,
                sprintf
                (
                    'The files of the catalogue "%s" take %s of the %s it has room for : the file of %s does not fit.' ,
                    $rules->key ,
                    formatFileSize( $used ) ,
                    formatFileSize( $rules->maxTotalBytes ) ,
                    formatFileSize( $size )
                )
            ) ;
        }
    }

    /**
     * Refuses a SVG that does more than draw. It is the only check that opens the file, so it comes last.
     *
     * @throws LogicException         When no temporary file can be made.
     * @throws MediaRejectedException
     * @throws StorageException       When the storage cannot be read.
     */
    private function assertSvg( object $media , Catalogue $rules ) :void
    {
        if ( $this->storages !== null )
        {
            mediaAssertSafeRecord( $rules->key , $media , $this->storages ) ;
        }
    }

    /**
     * The data of the photo the target drops, as the fields that clear them.
     *
     * @return array<string, mixed>
     */
    private function dropped( object $media , Catalogue $rules ) :array
    {
        $fields = [] ;

        foreach ( self::PHOTO_FIELDS as $data => $field )
        {
            if ( $rules->photoRule( $data ) === MediaPhotoRule::DROP && ( $media->{ $field } ?? null ) !== null )
            {
                $fields[ $field ] = null ;
            }
        }

        $exif = $media->{ Schema::EXIF_DATA } ?? null ;

        if ( !is_array( $exif ) || $exif === [] )
        {
            return $fields ;
        }

        $gone = [] ;

        foreach ( self::PHOTO_EXIF as $data => $names )
        {
            if ( $rules->photoRule( $data ) === MediaPhotoRule::DROP )
            {
                $gone = [ ...$gone , ...$names ] ;
            }
        }

        if ( $gone === [] )
        {
            return $fields ;
        }

        $kept = array_values( array_filter
        (
            $exif ,
            static fn( mixed $entry ) :bool => !in_array( self::text( ( (array) $entry )[ Schema::NAME ] ?? null ) , $gone , true )
        )) ;

        if ( count( $kept ) !== count( $exif ) )
        {
            $fields[ Schema::EXIF_DATA ] = $kept === [] ? null : $kept ;
        }

        return $fields ;
    }

    /**
     * Returns the conditions of the records of the same media : the same file, or the same media of another site. Empty when
     * nothing tells it.
     *
     * @param object       $media The record.
     * @param array<mixed> $binds The bind variables of the query, by reference.
     *
     * @return list<string>
     *
     * @throws BindException
     */
    private static function identity( object $media , array &$binds ) :array
    {
        if ( self::isEmbedded( $media ) )
        {
            [ $site , $identifier ] = self::sourceOf( $media ) ;

            return MediaEmbedRecorder::conditions( $site , $identifier , $binds ) ;
        }

        $sha256 = self::text( $media->{ Schema::SHA256 } ?? null ) ;

        return $sha256 === '' ? [] : [ equal( key( Schema::SHA256 , AQL::DOC ) , aqlBind( $sha256 , $binds , self::BIND_SHA256 ) ) ] ;
    }

    /**
     * Whether the media lives on another site, without a file here.
     */
    private static function isEmbedded( object $media ) :bool
    {
        return ( $media->{ MediaProp::NATURE } ?? null ) === MediaNature::EMBEDDED ;
    }

    /**
     * A number read on a record ; 0 when it is none.
     */
    private static function number( mixed $value ) :int
    {
        return is_numeric( $value ) ? (int) $value : 0 ;
    }

    /**
     * Reads the record of a media out of the trash, or null.
     *
     * @throws BindException
     */
    private function read( string $key ) :?object
    {
        $binds = [] ;

        $record = $this->model->list
        ([
            Arango::CONDITIONS   =>
            [
                equal( key( Schema::_KEY , AQL::DOC ) , aqlBind( $key , $binds , self::BIND_KEY ) ) ,
                mediaTrashCondition() ,
            ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
            Arango::LIMIT        => 1 ,
        ])[ 0 ] ?? null ;

        return is_object( $record ) ? $record : null ;
    }

    /**
     * The name of the site of a media, and its identifier there.
     *
     * @return array{0: string, 1: string}
     */
    private static function sourceOf( object $media ) :array
    {
        $source = (array) ( $media->{ MediaProp::SOURCE } ?? [] ) ;

        return [ self::text( $source[ MediaSource::NAME ] ?? null ) , self::text( $source[ MediaSource::IDENTIFIER ] ?? null ) ] ;
    }

    /**
     * A text read on a record ; empty when it is none.
     */
    private static function text( mixed $value ) :string
    {
        return is_string( $value ) ? $value : '' ;
    }
}
