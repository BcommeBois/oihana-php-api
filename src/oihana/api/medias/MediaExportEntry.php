<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaExifData ;
use oihana\api\medias\enums\MediaManifest ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaPhotoRule ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\enums\MediaSource ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaIsLabel ;
use function oihana\core\date\parseDateTime ;

/**
 * A media of an archive, as its description tells it ({@see MediaManifest}), once every value is checked : an archive may have
 * been written by hand.
 *
 * Only the fields an export writes are read : any other is left aside, and never reaches a record.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaExportEntry
{
    /**
     * Reads what the description tells of a media.
     *
     * @param array<array-key, mixed> $media What it tells.
     *
     * @throws InvalidArgumentException When a value cannot be read.
     */
    public function __construct( array $media )
    {
        $nature = $media[ MediaProp::NATURE ] ?? null ;

        if ( $nature !== MediaNature::HOSTED && $nature !== MediaNature::EMBEDDED )
        {
            throw self::unreadable( MediaProp::NATURE ) ;
        }

        $this->nature     = $nature ;
        $this->address    = self::text( $media , Schema::EMBED_URL       , $nature === MediaNature::EMBEDDED ) ;
        $this->companions = self::companions( $media ) ;
        $this->fields     = self::fields( $media ) ;
        $this->folder     = self::path( $media[ MediaManifest::FOLDER ] ?? [] , MediaManifest::FOLDER ) ;
        $this->mimeType   = self::text( $media , Schema::ENCODING_FORMAT , $nature === MediaNature::HOSTED   ) ;
        $this->photoData  = self::photoData( $media ) ;
        $this->provenance = self::text( $media , MediaProp::PROVENANCE , true ) ;
        $this->published  = ( $media[ MediaManifest::PUBLISHED ] ?? false ) === true ;
        $this->sha256     = $nature === MediaNature::HOSTED ? self::hash( $media[ Schema::SHA256 ] ?? null ) : Char::EMPTY ;
        $this->source     = self::source( $media[ MediaProp::SOURCE ] ?? null , $nature === MediaNature::EMBEDDED ) ;
        $this->usages     = self::usages( $media[ MediaManifest::USAGES ] ?? [] ) ;

        if ( !MediaProvenance::includes( $this->provenance , true ) )
        {
            throw self::unreadable( MediaProp::PROVENANCE ) ;
        }

        // The size of an image is told too, and it is measured again : only what is never measured is read.

        $told = str_starts_with( $this->mimeType , self::IMAGE ) ? [] : array_flip( MediaUploadField::FACT_FIELDS ) ;

        $this->facts = new MediaFacts( array_intersect_key( $media , $told ) ) ;
    }

    /**
     * The pattern of the hash that names a file.
     */
    public const string HASH_PATTERN = '/^[0-9a-f]{64}$/D' ;

    /**
     * The start of the type of an image.
     */
    private const string IMAGE = 'image/' ;

    /**
     * The dates of a record an archive tells.
     */
    private const array DATES = [ Schema::DATE_CREATED , Schema::EXPIRES ] ;

    /**
     * The texts of a record an archive tells : each one a text, or a text by language.
     */
    private const array LABELS =
    [
        Schema::ALTERNATE_NAME   ,
        Schema::CAPTION          ,
        Schema::COPYRIGHT_HOLDER ,
        Schema::CREDIT_TEXT      ,
        Schema::DESCRIPTION      ,
        Schema::IN_LANGUAGE      ,
        Schema::KEYWORDS         ,
        Schema::LICENSE          ,
        Schema::NAME             ,
    ] ;

    /**
     * The address of a media of another site ; empty for a file.
     */
    public string $address ;

    /**
     * Its picture and its subtitles.
     *
     * @var list<MediaCompanion>
     */
    public array $companions ;

    /**
     * What is told of it and never measured : the length of a video, the pages of a document.
     */
    public MediaFacts $facts ;

    /**
     * What its record tells, as it is written : its texts, its dates.
     *
     * @var array<string, mixed>
     */
    public array $fields ;

    /**
     * The names that lead to its folder, from the root ; none at the root.
     *
     * @var list<string>
     */
    public array $folder ;

    /**
     * The type of its file ; empty for a media of another site.
     */
    public string $mimeType ;

    /**
     * Its nature : {@see MediaNature::HOSTED} or {@see MediaNature::EMBEDDED}.
     */
    public string $nature ;

    /**
     * The data of the photo its record shows, `keep`, and those it does not, `drop` : a file holds more than its record tells,
     * and what was left aside once never comes back.
     *
     * @var array<string, string>
     */
    public array $photoData ;

    /**
     * How it came, one of {@see \oihana\api\medias\enums\MediaProvenance}.
     */
    public string $provenance ;

    /**
     * Whether it was published.
     */
    public bool $published ;

    /**
     * The hash of its file ; empty for a media of another site.
     */
    public string $sha256 ;

    /**
     * Its identity where it comes from ; null when it tells none.
     *
     * @var array<string, string>|null
     */
    public ?array $source ;

    /**
     * Where it is used.
     *
     * @var list<array{resource: string, property: string, identifier: int|string, position: int}>
     */
    public array $usages ;

    /**
     * Returns what tells the media from another, whatever the instance : its hash, or its identity on its site.
     *
     * @return string
     */
    public function identity() :string
    {
        return $this->nature === MediaNature::HOSTED ? $this->sha256 : self::identityOf( $this->source ) ;
    }

    /**
     * Returns the identity of a media on its site, as one text.
     *
     * @param mixed $source The `source` of a record : the name of the site, the identifier of the media there.
     *
     * @return string Empty when it tells none.
     */
    public static function identityOf( mixed $source ) :string
    {
        $source     = is_object( $source ) ? get_object_vars( $source ) : ( is_array( $source ) ? $source : [] ) ;
        $name       = $source[ MediaSource::NAME       ] ?? null ;
        $identifier = $source[ MediaSource::IDENTIFIER ] ?? null ;

        return is_string( $name ) && is_string( $identifier ) && trim( $name ) !== Char::EMPTY && trim( $identifier ) !== Char::EMPTY ? $name . Char::SPACE . $identifier : Char::EMPTY ;
    }

    /**
     * Returns the name of the media, for a person to know it : its name, or its identity.
     *
     * 🚨 Never its address : it may hold the key of a media its author did not list.
     *
     * @return string
     */
    public function label() :string
    {
        $name = $this->fields[ Schema::NAME ] ?? null ;

        return is_string( $name ) ? $name : $this->identity() ;
    }

    /**
     * Reads the names that lead to a folder.
     *
     * @param mixed  $value The names.
     * @param string $field The field that holds them, for the refusal.
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException When they are no list of names, without a space around them.
     */
    public static function path( mixed $value , string $field = MediaManifest::PATH ) :array
    {
        $names = is_array( $value ) ? array_filter( $value , static fn( mixed $name ) :bool => is_string( $name ) && $name !== Char::EMPTY && trim( $name ) === $name ) : [] ;

        return $names === $value && array_is_list( $names ) ? $names : throw self::unreadable( $field ) ;
    }

    /**
     * Reads the picture and the subtitles.
     *
     * @param array<array-key, mixed> $media
     *
     * @return list<MediaCompanion>
     *
     * @throws InvalidArgumentException When one has no hash.
     */
    private static function companions( array $media ) :array
    {
        $told       = $media[ MediaProp::COMPANIONS ] ?? [] ;
        $companions = MediaCompanion::of( (object) [ MediaProp::COMPANIONS => $told ] ) ;

        if ( !is_array( $told ) || count( $companions ) !== count( $told ) )
        {
            throw self::unreadable( MediaProp::COMPANIONS ) ;
        }

        foreach ( $companions as $companion )
        {
            self::hash( $companion->sha256 ) ;
        }

        return $companions ;
    }

    /**
     * Reads the texts and the dates.
     *
     * @param array<array-key, mixed> $media
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     */
    private static function fields( array $media ) :array
    {
        $fields = [] ;

        foreach ( self::LABELS as $field )
        {
            $value = $media[ $field ] ?? null ;

            if ( $value !== null )
            {
                $fields[ $field ] = mediaIsLabel( $value ) ? $value : throw self::unreadable( $field ) ;
            }
        }

        foreach ( self::DATES as $field )
        {
            $value = $media[ $field ] ?? null ;

            if ( $value !== null )
            {
                $fields[ $field ] = is_string( $value ) && parseDateTime( $value ) !== null ? $value : throw self::unreadable( $field ) ;
            }
        }

        return $fields ;
    }

    /**
     * Reads a hash.
     *
     * @throws InvalidArgumentException
     */
    private static function hash( mixed $value ) :string
    {
        return is_string( $value ) && preg_match( self::HASH_PATTERN , $value ) === 1 ? $value : throw self::unreadable( Schema::SHA256 ) ;
    }

    /**
     * Tells which data of the photo the record shows.
     *
     * @param array<array-key, mixed> $media
     *
     * @return array<string, string>
     *
     * @throws InvalidArgumentException
     */
    private static function photoData( array $media ) :array
    {
        $exif  = $media[ Schema::EXIF_DATA ] ?? [] ;
        $names = array_filter( array_column( is_array( $exif ) ? $exif : throw self::unreadable( Schema::EXIF_DATA ) , Schema::NAME ) , is_string( ... ) ) ;

        $shown =
        [
            MediaPhotoData::AUTHOR       => array_intersect( [ MediaExifData::AUTHOR , MediaExifData::COPYRIGHT ] , $names ) !== [] ,
            MediaPhotoData::CAMERA       => array_intersect( [ MediaExifData::MAKE   , MediaExifData::MODEL     ] , $names ) !== [] ,
            MediaPhotoData::CAPTION      => isset( $media[ Schema::CAPTION          ] ) ,
            MediaPhotoData::DATE_CREATED => isset( $media[ Schema::DATE_CREATED     ] ) ,
            MediaPhotoData::KEYWORDS     => isset( $media[ Schema::KEYWORDS         ] ) ,
            MediaPhotoData::LOCATION     => isset( $media[ Schema::CONTENT_LOCATION ] ) ,
        ] ;

        return array_map( static fn( bool $kept ) :string => $kept ? MediaPhotoRule::KEEP : MediaPhotoRule::DROP , $shown ) ;
    }

    /**
     * Reads the identity of the media where it comes from.
     *
     * @return array<string, string>|null
     *
     * @throws InvalidArgumentException When it cannot be read, or is missing for a media of another site.
     */
    private static function source( mixed $value , bool $required ) :?array
    {
        if ( $value === null && !$required )
        {
            return null ;
        }

        if ( !is_array( $value ) || self::identityOf( $value ) === Char::EMPTY )
        {
            throw self::unreadable( MediaProp::SOURCE ) ;
        }

        $source = [] ;

        foreach ( [ MediaSource::CHECKSUM , MediaSource::DATE_MODIFIED , MediaSource::IDENTIFIER , MediaSource::NAME ] as $field )
        {
            if ( isset( $value[ $field ] ) )
            {
                $source[ $field ] = self::text( $value , $field , true ) ;
            }
        }

        return $source ;
    }

    /**
     * Reads a text.
     *
     * @param array<array-key, mixed> $media
     *
     * @throws InvalidArgumentException When it is no text, or is missing and required.
     */
    private static function text( array $media , string $field , bool $required ) :string
    {
        $value = $media[ $field ] ?? Char::EMPTY ;

        return is_string( $value ) && ( $value !== Char::EMPTY || !$required ) ? $value : throw self::unreadable( $field ) ;
    }

    /**
     * Returns the refusal of a value.
     */
    private static function unreadable( string $field ) :InvalidArgumentException
    {
        return new InvalidArgumentException( sprintf( 'What the archive tells of a media cannot be read : "%s".' , $field ) ) ;
    }

    /**
     * Reads where the media is used.
     *
     * @return list<array{resource: string, property: string, identifier: int|string, position: int}>
     *
     * @throws InvalidArgumentException
     */
    private static function usages( mixed $value ) :array
    {
        $usages = [] ;

        foreach ( is_array( $value ) ? $value : throw self::unreadable( MediaManifest::USAGES ) as $usage )
        {
            $usage      = is_array( $usage ) ? $usage : [] ;
            $identifier = $usage[ MediaManifest::IDENTIFIER ] ?? null ;
            $position   = $usage[ MediaManifest::POSITION   ] ?? 0 ;

            if ( !is_int( $position ) || ( !is_int( $identifier ) && !is_string( $identifier ) ) )
            {
                throw self::unreadable( MediaManifest::USAGES ) ;
            }

            $usages[] =
            [
                MediaManifest::RESOURCE   => self::text( $usage , MediaManifest::RESOURCE , true ) ,
                MediaManifest::PROPERTY   => self::text( $usage , MediaManifest::PROPERTY , true ) ,
                MediaManifest::IDENTIFIER => $identifier ,
                MediaManifest::POSITION   => $position ,
            ] ;
        }

        return $usages ;
    }
}
