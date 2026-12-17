<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaPhotoRule ;
use oihana\files\enums\ImageMimeType ;

/**
 * A catalogue of the media library : the rules a set of media shares, and the line that decides who reads them.
 *
 * Every media belongs to one catalogue, and only one. A catalogue is declared in the configuration and read once,
 * when the application starts ; a declaration it cannot read is refused, it is never guessed :
 *
 * ```php
 * $posters = Catalogue::fromArray
 * ([
 *     MediaConfig::KEY        => 'posters' ,
 *     MediaConfig::NAME       => 'Posters' ,
 *     MediaConfig::MIME_TYPES => [ 'image/*' ] ,
 *     MediaConfig::MAX_BYTES  => 10485760 ,
 *     MediaConfig::MAX_PIXELS => 40000000 ,
 *     MediaConfig::PUBLIC     => true ,
 * ]) ;
 * ```
 *
 * `public` is one of the three conditions of a read without a token : the media must also be published, by an
 * account allowed to publish.
 *
 * `photoData` says what the catalogue keeps of the data a photo tells of itself ({@see MediaPhotoData}), a rule of
 * {@see MediaPhotoRule} by data : a data it does not name follows {@see self::PHOTO_DATA}, where every data is kept but
 * the position, which the sending must ask for.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class Catalogue
{
    /**
     * Creates a catalogue.
     *
     * @param string       $key           The identifier : lowercase letters, digits and underscores, starting with a letter.
     * @param string       $name          The label.
     * @param list<string> $mimeTypes     The types of file it takes (`image/webp`, or `image/*` for every image but SVG).
     * @param int          $maxBytes      The largest file it takes, in bytes.
     * @param bool         $public        Whether its media may be read without a token, once published.
     * @param int|null     $maxPixels     The largest image it takes, in pixels (width × height) ; required when it takes images.
     * @param string       $duplicates    What it does with a file it already holds, one of {@see MediaDuplicates}.
     * @param string|null  $storage       The key of its storage ; null for the only storage declared.
     * @param int          $trashDays     How many days a media stays in its trash before it is purged ; at least one.
     * @param int|null     $maxTotalBytes The room all its files may take, in bytes, its trash included ; null for no limit.
     * @param array<string, string> $photoData What it keeps of the data of a photo : a rule of {@see MediaPhotoRule}
     *                                         by data of {@see MediaPhotoData} ; the others follow {@see self::PHOTO_DATA}.
     *
     * @throws InvalidArgumentException If a value cannot be read.
     */
    public function __construct
    (
        public string  $key ,
        public string  $name ,
        public array   $mimeTypes ,
        public int     $maxBytes ,
        public bool    $public        = false ,
        public ?int    $maxPixels     = null ,
        public string  $duplicates    = MediaDuplicates::ALLOW ,
        public ?string $storage       = null ,
        public int     $trashDays     = self::TRASH_DAYS ,
        public ?int    $maxTotalBytes = null ,
        public array   $photoData     = []
    )
    {
        if ( preg_match( self::KEY_PATTERN , $key ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The key of a catalogue must match %s, "%s" given.' , self::KEY_PATTERN , $key ) ) ;
        }

        if ( trim( $name ) === '' )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" has an empty name.' , $key ) ) ;
        }

        if ( $mimeTypes === [] )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" must take at least one type of file.' , $key ) ) ;
        }

        foreach ( $mimeTypes as $mimeType )
        {
            if ( preg_match( self::MIME_TYPE_PATTERN , $mimeType ) !== 1 )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue "%s" takes a type of file it cannot read : "%s".' , $key , $mimeType ) ) ;
            }
        }

        if ( $maxBytes <= 0 )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" must take files of at least one byte, %d given.' , $key , $maxBytes ) ) ;
        }

        if ( $maxPixels !== null && $maxPixels <= 0 )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" must take images of at least one pixel, %d given.' , $key , $maxPixels ) ) ;
        }

        if ( $maxPixels === null && $this->takesImages() )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" takes images : it must say the largest it takes, in pixels (maxPixels).' , $key ) ) ;
        }

        if ( !MediaDuplicates::includes( $duplicates , true ) )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" does not know what to do with a duplicate : "%s".' , $key , $duplicates ) ) ;
        }

        if ( $storage !== null && preg_match( self::KEY_PATTERN , $storage ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" names a storage it cannot read : "%s".' , $key , $storage ) ) ;
        }

        if ( $trashDays < 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" must keep a media in its trash at least one day, %d given.' , $key , $trashDays ) ) ;
        }

        if ( $maxTotalBytes !== null && $maxTotalBytes < $maxBytes )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" must have room for its largest file : %d bytes in all, %d for one file.' , $key , $maxTotalBytes , $maxBytes ) ) ;
        }

        foreach ( $photoData as $data => $rule )
        {
            if ( !MediaPhotoData::includes( $data , true ) )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue "%s" names a data of a photo it does not know : "%s".' , $key , $data ) ) ;
            }

            if ( !MediaPhotoRule::includes( $rule , true ) )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue "%s" gives the data "%s" a rule it does not know : "%s".' , $key , $data , $rule ) ) ;
            }
        }
    }

    /**
     * The family of the audio types.
     */
    public const string AUDIO_FAMILY = 'audio/' ;

    /**
     * The family of the image types.
     */
    public const string IMAGE_FAMILY = 'image/' ;

    /**
     * The pattern of the key of a catalogue.
     */
    public const string KEY_PATTERN = '/^[a-z][a-z0-9_]*$/' ;

    /**
     * The keys a block of the configuration may hold.
     */
    private const array KEYS =
    [
        MediaConfig::DUPLICATES ,
        MediaConfig::KEY        ,
        MediaConfig::MAX_BYTES  ,
        MediaConfig::MAX_PIXELS ,
        MediaConfig::MAX_TOTAL_BYTES ,
        MediaConfig::MIME_TYPES ,
        MediaConfig::NAME       ,
        MediaConfig::PHOTO_DATA ,
        MediaConfig::PUBLIC     ,
        MediaConfig::STORAGE    ,
        MediaConfig::TRASH_DAYS ,
    ] ;

    /**
     * The pattern of a type of file : `type/subtype`, or `type/*`.
     */
    public const string MIME_TYPE_PATTERN = '/^[a-z]+\/(\*|[a-z0-9][a-z0-9.+-]*)$/' ;

    /**
     * What a catalogue keeps of the data of a photo when it does not say : every data, but the position, which the
     * sending must ask for — no position is kept without wanting it.
     */
    public const array PHOTO_DATA =
    [
        MediaPhotoData::AUTHOR       => MediaPhotoRule::KEEP ,
        MediaPhotoData::CAMERA       => MediaPhotoRule::KEEP ,
        MediaPhotoData::CAPTION      => MediaPhotoRule::KEEP ,
        MediaPhotoData::DATE_CREATED => MediaPhotoRule::KEEP ,
        MediaPhotoData::KEYWORDS     => MediaPhotoRule::KEEP ,
        MediaPhotoData::LOCATION     => MediaPhotoRule::ASK  ,
    ] ;

    /**
     * How many days a media stays in the trash of a catalogue that does not say.
     */
    public const int TRASH_DAYS = 30 ;

    /**
     * The family of the video types.
     */
    public const string VIDEO_FAMILY = 'video/' ;

    /**
     * Creates a catalogue from one block of the configuration.
     *
     * The name falls back on the key, `public` on `false`, `duplicates` on `allow`, `storage` on the only storage
     * declared, `maxTotalBytes` on no limit, `photoData` on {@see self::PHOTO_DATA}, `maxPixels` on nothing — but it
     * is required when the catalogue takes images ; every other key is required, and a key the catalogue does not know
     * is refused — a misspelled rule would otherwise be dropped in silence.
     *
     * @param array<mixed> $definition The block, with the keys of {@see MediaConfig}.
     *
     * @return Catalogue
     *
     * @throws InvalidArgumentException If the block cannot be read.
     */
    public static function fromArray( array $definition ) :Catalogue
    {
        $key = $definition[ MediaConfig::KEY ] ?? null ;

        if ( !is_string( $key ) )
        {
            throw new InvalidArgumentException( 'A catalogue must have a key, as a string.' ) ;
        }

        $unknown = array_diff( array_map( strval( ... ) , array_keys( $definition ) ) , self::KEYS ) ;

        if ( $unknown !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" has keys it does not know : %s.' , $key , implode( ', ' , $unknown ) ) ) ;
        }

        $name      = $definition[ MediaConfig::NAME       ] ?? $key ;
        $mimeTypes = $definition[ MediaConfig::MIME_TYPES ] ?? null ;
        $maxBytes  = $definition[ MediaConfig::MAX_BYTES  ] ?? null ;
        $public     = $definition[ MediaConfig::PUBLIC     ] ?? false ;
        $maxPixels  = $definition[ MediaConfig::MAX_PIXELS ] ?? null ;
        $duplicates = $definition[ MediaConfig::DUPLICATES ] ?? MediaDuplicates::ALLOW ;
        $storage    = $definition[ MediaConfig::STORAGE    ] ?? null ;
        $trashDays  = $definition[ MediaConfig::TRASH_DAYS ] ?? self::TRASH_DAYS ;
        $maxTotal   = $definition[ MediaConfig::MAX_TOTAL_BYTES ] ?? null ;
        $photoData  = $definition[ MediaConfig::PHOTO_DATA ] ?? [] ;

        if ( !is_string( $name ) )
        {
            throw new InvalidArgumentException( sprintf( 'The name of the catalogue "%s" must be a string.' , $key ) ) ;
        }

        if ( !is_array( $mimeTypes ) || array_filter( $mimeTypes , is_string( ... ) ) !== $mimeTypes || !array_is_list( $mimeTypes ) )
        {
            throw new InvalidArgumentException( sprintf( 'The types of file of the catalogue "%s" must be a list of strings.' , $key ) ) ;
        }

        if ( !is_int( $maxBytes ) )
        {
            throw new InvalidArgumentException( sprintf( 'The largest file of the catalogue "%s" must be a number of bytes.' , $key ) ) ;
        }

        if ( !is_bool( $public ) )
        {
            throw new InvalidArgumentException( sprintf( 'The "public" rule of the catalogue "%s" must be true or false.' , $key ) ) ;
        }

        if ( $maxPixels !== null && !is_int( $maxPixels ) )
        {
            throw new InvalidArgumentException( sprintf( 'The largest image of the catalogue "%s" must be a number of pixels.' , $key ) ) ;
        }

        if ( !is_string( $duplicates ) )
        {
            throw new InvalidArgumentException( sprintf( 'The "duplicates" rule of the catalogue "%s" must be a string.' , $key ) ) ;
        }

        if ( $storage !== null && !is_string( $storage ) )
        {
            throw new InvalidArgumentException( sprintf( 'The storage of the catalogue "%s" must be the key of a storage.' , $key ) ) ;
        }

        if ( !is_int( $trashDays ) )
        {
            throw new InvalidArgumentException( sprintf( 'The trash of the catalogue "%s" must keep its media a number of days.' , $key ) ) ;
        }

        if ( $maxTotal !== null && !is_int( $maxTotal ) )
        {
            throw new InvalidArgumentException( sprintf( 'The room of all the files of the catalogue "%s" must be a number of bytes.' , $key ) ) ;
        }

        if ( !is_array( $photoData ) || array_filter( $photoData , is_string( ... ) ) !== $photoData || array_filter( array_keys( $photoData ) , is_string( ... ) ) !== array_keys( $photoData ) )
        {
            throw new InvalidArgumentException( sprintf( 'The "photoData" rule of the catalogue "%s" must give a rule, as a string, by data.' , $key ) ) ;
        }

        /** @var array<string, string> $photoData */
        return new Catalogue( $key , $name , $mimeTypes , $maxBytes , $public , $maxPixels , $duplicates , $storage , $trashDays , $maxTotal , $photoData ) ;
    }

    /**
     * The rule of the catalogue for one data of a photo : the one it gives, or the one of {@see self::PHOTO_DATA}.
     *
     * @param string $data A data of {@see MediaPhotoData}.
     *
     * @return string A rule of {@see MediaPhotoRule} ; `drop` for a data the media library does not know.
     */
    public function photoRule( string $data ) :string
    {
        return $this->photoData[ $data ] ?? self::PHOTO_DATA[ $data ] ?? MediaPhotoRule::DROP ;
    }

    /**
     * Tells whether the catalogue takes images it must measure : a type `image/…` other than SVG, which has no pixels.
     *
     * @return bool
     */
    public function takesImages() :bool
    {
        return array_any
        (
            $this->mimeTypes ,
            fn( string $mimeType ) :bool => str_starts_with( $mimeType , self::IMAGE_FAMILY ) && $mimeType !== ImageMimeType::SVG
        ) ;
    }
}
