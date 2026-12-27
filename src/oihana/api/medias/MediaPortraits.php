<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;
use LogicException ;
use Throwable ;

use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaThumbnail ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * The photo of each person : one media, sent for this person only, and read through the person.
 *
 * It is a media like another, in a catalogue of its own, linked by a property of one media ({@see MediaAttacher}). Two things
 * set it apart :
 *
 * - **no right on the catalogue is asked**, neither to send a photo nor to read one : what a caller may do is decided by the
 *   route. So a person changes his own photo and sees those of the others, while the catalogue — every photo at once — stays
 *   closed to him ;
 * - its address is the one of the person, `https://api.example.org/users/12/image`, never one of the media library.
 *
 * A photo belongs to one person : the same file sent for two persons makes two media, so that erasing one never takes the
 * other away. What becomes of the photo replaced is the rule of the property, `onRemove` ({@see MediaReleaser}). The copies a
 * purge leaves on the storage are read no more, and go with {@see MediaCopier::prune()}.
 *
 * ```php
 * $portraits = new MediaPortraits( $attacher , $recorder , $releaser , $purger , $medias , $catalogues , $users , 'https://api.example.org/users' ) ;
 *
 * $portraits->replace( '12' , '/tmp/upload-7f3a' , 'u42' ) ;
 * $portraits->show( $user ) ; // $user->image : [ '_key' => '1048576' , 'encodingFormat' => 'image/jpeg' , 'contentUrl' => '…/users/12/image' , 'thumbnail' => [ … ] ]
 * $portraits->clear( '12' , 'u42' ) ;
 * ```
 *
 * A person without a photo here may have one elsewhere : {@see MediaPortraitFallback} gives its address. It is shown as
 * `[ 'contentUrl' => '…' ]` alone, without a key nor copies, so that a reader tells it from a photo of the media library, and
 * {@see find()} never gives it.
 *
 * The persons are read apart, once they are : their model holds nothing of the photo, so what reads a person to check his
 * rights reads no media.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaPortraits
{
    /**
     * Creates the service.
     *
     * @param MediaAttacher              $attacher   The links between the persons and their photo.
     * @param MediaRecorder              $recorder   The way in of a photo.
     * @param MediaReleaser              $releaser   What becomes of a photo replaced or taken out.
     * @param MediaPurger                $purger     The way out, for a photo its property refuses.
     * @param ListModel                  $medias     The model of the records of the media.
     * @param Catalogues                 $catalogues The register of the catalogues, for the copies.
     * @param MediaResource              $resource   The type of the persons.
     * @param string                     $url        The absolute address of the persons, without its trailing slash.
     * @param string                     $property   The property that holds the photo : one media.
     * @param MediaPortraitFallback|null $fallback   Where the photo of a person without one here is found ; null for nowhere.
     */
    public function __construct
    (
        private MediaAttacher          $attacher ,
        private MediaRecorder          $recorder ,
        private MediaReleaser          $releaser ,
        private MediaPurger            $purger ,
        private ListModel              $medias ,
        private Catalogues             $catalogues ,
        private MediaResource          $resource ,
        private string                 $url ,
        private string                 $property = Schema::IMAGE ,
        private ?MediaPortraitFallback $fallback = null
    )
    {
    }

    /**
     * The bind variable of the keys of the media.
     */
    public const string BIND_KEYS = 'mediaPortraitsKeys' ;

    /**
     * The fields of a photo read : what its address, its copies and its file need.
     */
    public const array FIELDS =
    [
        Schema::_KEY            => Filter::DEFAULT ,
        Schema::ENCODING_FORMAT => Filter::DEFAULT ,
        Schema::HEIGHT          => Filter::DEFAULT ,
        Schema::NAME            => Filter::DEFAULT ,
        Schema::SHA256          => Filter::DEFAULT ,
        Schema::WIDTH           => Filter::DEFAULT ,
        MediaProp::CATALOGUE    => Filter::DEFAULT ,
        MediaProp::NATURE       => Filter::DEFAULT ,
        MediaProp::STORAGE      => Filter::DEFAULT ,
    ] ;

    /**
     * Takes out the photo of a person. Without one, nothing changes.
     *
     * @param string      $person  The key of the person.
     * @param string|null $account The key of the user who takes it out ; null for a service.
     *
     * @return void
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the person cannot be read.
     * @throws MediaRejectedException   When the property needs its media, or is not there.
     */
    public function clear( string $person , ?string $account = null ) :void
    {
        $this->releaser->release( $this->attacher->clear( $this->resource , $person , $this->property ) , $account ) ;
    }

    /**
     * Returns the photo of a person, with the fields of {@see self::FIELDS}.
     *
     * @param string $person The key of the person.
     *
     * @return object|null Null without a photo, or when it lies in the trash.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the person cannot be read.
     */
    public function find( string $person ) :?object
    {
        return $this->read( [ $person ] )[ $person ] ?? null ;
    }

    /**
     * Returns the photo to show for a person, as {@see show()} gives it.
     *
     * @param string $person The key of the person.
     *
     * @return array<string, mixed>|null Null without a photo.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of the person cannot be read.
     */
    public function of( string $person ) :?array
    {
        return $this->images( [ $person ] )[ $person ] ?? null ;
    }

    /**
     * Gives a person a photo, in place of the one there.
     *
     * The file enters the catalogue of the property, under its rules and those of the property, then is linked. A photo the
     * property refuses leaves at once, and the one there stays.
     *
     * @param string      $person  The key of the person.
     * @param string      $file    The path of the file.
     * @param string|null $account The key of the user who sends it ; null for a service.
     * @param string|null $service The key of the service (M2M) that sends it ; null for a user.
     *
     * @return void
     *
     * @throws BindException
     * @throws FileException            When the file cannot be read.
     * @throws InvalidArgumentException When the key of the person cannot be read.
     * @throws LogicException           When the property has no catalogue, or the way in writes no record.
     * @throws MediaRejectedException   When the file or the media is refused.
     * @throws StorageException         When the file cannot be stored.
     * @throws Throwable
     */
    public function replace( string $person , string $file , ?string $account = null , ?string $service = null ) :void
    {
        $rules     = $this->attacher->property( $this->resource , $this->property ) ;
        $catalogue = $rules->catalogues[ 0 ] ?? throw new LogicException( sprintf( 'The property "%s" has no catalogue to receive a photo.' , $this->property ) ) ;

        $media = $this->recorder->record
        (
            catalogue  : $catalogue ,
            file       : $file ,
            provenance : MediaProvenance::UPLOADED ,
            fields     :
            [
                Schema::OWNER        => $person ,
                Schema::AUTHOR       => $account ,
                MediaProp::SERVICE   => $service ,
                MediaProp::ANCESTORS => [] ,
            ] ,
            photoRules : $rules->photoData ,
            reusable   : static fn() :bool => false , // a photo never shares its record with that of someone else
            mimeTypes  : $rules->mimeTypes
        ) ;

        $key = is_object( $media ) ? ( $media->{ Schema::_KEY } ?? null ) : null ;

        if ( !is_object( $media ) || !is_string( $key ) )
        {
            throw new LogicException( 'The way in wrote no record.' ) ;
        }

        $removed = [] ;

        try
        {
            $this->attacher->replace( $this->resource , $person , $this->property , $key , author : $account , own : true , removed : $removed ) ;
        }
        catch ( Throwable $refusal )
        {
            $this->purger->purge( $media ) ;

            throw $refusal ;
        }
        finally
        {
            // Asked after a refusal too : when two photos are sent at once, the one there may be out already.
            $this->releaser->release( $removed , $account ) ;
        }
    }

    /**
     * Gives a person, or each person of a list, the photo to show, under the name of the property : its key, its format, its
     * address and its copies ; its address alone when it comes from elsewhere ; null without one. The whole list is read at once.
     *
     * @param mixed $result A person, a list of persons, or anything else, left as it is (by reference).
     *
     * @return void
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of a person cannot be read.
     */
    public function show( mixed &$result ) :void
    {
        $persons = is_array( $result ) && array_is_list( $result ) ? $result : [ $result ] ;
        $keys    = array_filter( array_map( self::keyOf( ... ) , $persons ) , is_string( ... ) ) ;

        if ( $keys === [] )
        {
            return ;
        }

        $images = $this->images( array_values( $keys ) ) ;

        if ( !is_array( $result ) || !array_is_list( $result ) )
        {
            $this->give( $result , $images ) ;

            return ;
        }

        foreach ( $result as &$person )
        {
            $this->give( $person , $images ) ;
        }

        unset( $person ) ;
    }

    /**
     * Writes the photo of a person in his record.
     *
     * @param mixed                                  $person The person, an object or an array ; anything else is left as it is (by reference).
     * @param array<array-key, array<string, mixed>> $images The photos to show, by the key of the person.
     */
    private function give( mixed &$person , array $images ) :void
    {
        $key = self::keyOf( $person ) ;

        if ( $key === null )
        {
            return ;
        }

        $image = $images[ $key ] ?? null ;

        if ( is_object( $person ) )
        {
            $person->{ $this->property } = $image ;
        }
        elseif ( is_array( $person ) )
        {
            $person[ $this->property ] = $image ;
        }
    }

    /**
     * Returns the photo to show for several persons : that of the media library, or the one found elsewhere.
     *
     * @param list<string> $persons The keys of the persons.
     *
     * @return array<array-key, array<string, mixed>> The photos, by the key of the person ; one without a photo is left out.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of a person cannot be read.
     */
    private function images( array $persons ) :array
    {
        $photos  = $this->read( $persons ) ;
        $images  = [] ;
        $without = [] ;

        foreach ( $persons as $person )
        {
            if ( isset( $photos[ $person ] ) )
            {
                $images[ $person ] = $this->shown( $person , $photos[ $person ] ) ;
            }
            else
            {
                $without[] = $person ;
            }
        }

        if ( $without === [] || $this->fallback === null )
        {
            return $images ;
        }

        foreach ( $this->fallback->addresses( $without ) as $person => $address )
        {
            $images[ $person ] = [ Schema::CONTENT_URL => $address ] ;
        }

        return $images ;
    }

    /**
     * Returns the key of a person ; null for anything that is not a record.
     */
    private static function keyOf( mixed $person ) :?string
    {
        $key = is_object( $person ) ? ( $person->{ Schema::_KEY } ?? null ) : ( is_array( $person ) ? ( $person[ Schema::_KEY ] ?? null ) : null ) ;

        return is_string( $key ) && $key !== Char::EMPTY ? $key : null ;
    }

    /**
     * Reads the photos of several persons, in two readings : their links, then the media out of the trash.
     *
     * @param list<string> $persons The keys of the persons.
     *
     * @return array<array-key, object> The photos, by the key of the person.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the key of a person cannot be read.
     */
    private function read( array $persons ) :array
    {
        $medias = $this->attacher->medias( $this->resource , $persons , $this->property ) ;

        if ( $medias === [] )
        {
            return [] ;
        }

        $binds   = [] ;
        $keys    = array_values( array_unique( $medias ) ) ;
        $records = [] ;

        $found = $this->medias->list
        ([
            Arango::CONDITIONS   => [ in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $keys , $binds , self::BIND_KEYS ) ) , mediaTrashCondition() ] ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => count( $keys ) ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        foreach ( $found as $record )
        {
            $key = self::keyOf( $record ) ;

            if ( is_object( $record ) && $key !== null && ( $record->{ MediaProp::NATURE } ?? null ) === MediaNature::HOSTED )
            {
                $records[ $key ] = $record ;
            }
        }

        return array_filter( array_map( static fn( string $media ) :?object => $records[ $media ] ?? null , $medias ) ) ;
    }

    /**
     * Returns what a reader needs to show a photo.
     *
     * @param string $person The key of the person.
     * @param object $photo  The photo, with the fields of {@see self::FIELDS}.
     *
     * @return array<string, mixed>
     */
    private function shown( string $person , object $photo ) :array
    {
        $address   = implode( Char::SLASH , [ $this->url , rawurlencode( $person ) , $this->property ] ) ;
        $catalogue = $photo->{ MediaProp::CATALOGUE } ?? null ;
        $rules     = is_string( $catalogue ) ? $this->catalogues->get( $catalogue ) : null ;
        $sha256    = $photo->{ Schema::SHA256 } ?? null ;
        $width     = $photo->{ Schema::WIDTH  } ?? null ;
        $height    = $photo->{ Schema::HEIGHT } ?? null ;

        $image =
        [
            Schema::_KEY            => $photo->{ Schema::_KEY            } ?? null ,
            Schema::ENCODING_FORMAT => $photo->{ Schema::ENCODING_FORMAT } ?? null ,
            Schema::CONTENT_URL     => $address ,
        ] ;

        if ( $rules?->hasCopies() === true && is_int( $width ) && is_int( $height ) && $width > 0 && $height > 0 )
        {
            $image[ Schema::THUMBNAIL ] = mediaThumbnail( $rules , $address , $width , $height , is_string( $sha256 ) ? $sha256 : null ) ;
        }

        return $image ;
    }
}
