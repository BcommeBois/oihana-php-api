<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaCopies ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaPhotoRule ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaSource ;
use oihana\files\enums\ImageFormat ;
use oihana\files\enums\ImageMimeType ;
use oihana\files\enums\WriteImageOption ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\api\medias\helpers\mediaIsLabel ;
use function oihana\files\matchesMimeType ;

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
 * account allowed to publish. `autoPublish` publishes a file as soon as it enters the catalogue, which must be public
 * ({@see \oihana\api\medias\helpers\mediaAutoPublication()}) : who sends it must then be allowed to publish too.
 *
 * `photoData` says what the catalogue keeps of the data a photo tells of itself ({@see MediaPhotoData}), a rule of
 * {@see MediaPhotoRule} by data : a data it does not name follows {@see self::PHOTO_DATA}, where every data is kept but
 * the position, which the sending must ask for.
 *
 * `sizes` names the copies of its images — the images made smaller, never larger, to fit a box ({@see MediaSize}) —,
 * `formats` their formats in the order the catalogue prefers them, `quality` their quality, and `copies` when they are
 * made ({@see MediaCopies}) :
 *
 * ```php
 * $products = Catalogue::fromArray
 * ([
 *     MediaConfig::KEY        => 'products' ,
 *     MediaConfig::MIME_TYPES => [ 'image/*' ] ,
 *     MediaConfig::MAX_BYTES  => 20971520 ,
 *     MediaConfig::MAX_PIXELS => 50000000 ,
 *     MediaConfig::SIZES      =>
 *     [
 *         [ MediaConfig::NAME => 'thumb'  , MediaConfig::WIDTH => 160 , MediaConfig::HEIGHT => 160 , MediaConfig::FIT => 'cover' ] ,
 *         [ MediaConfig::NAME => 'medium' , MediaConfig::WIDTH => 640 ] ,
 *     ] ,
 * ]) ;
 * ```
 *
 * A catalogue with sizes makes copies unless `copies` is `none` ({@see self::hasCopies()}) : of its images, and of the
 * picture kept with any other media ({@see MediaThumbnailer}) — one that takes no image may name sizes too. A catalogue
 * that takes images and names no size, without saying it makes none, lacks them ({@see self::lacksSizes()}) : it is still
 * read, but no longer made so.
 *
 * `name` is the handle of the catalogue — its key when it gives none —, `alternateName` the label a reader sees, a text
 * or a text by language ({@see self::labels()}), `description` a text of the same kind, `order` its rank among the
 * others, `color` the color a reader sees it in (`#RRGGBB`, {@see self::COLOR_PATTERN}). `active` is false for an archived
 * catalogue : its media are still read, it takes no new one. `system` keeps it from being archived or destroyed,
 * `protected` freezes its rules through a route. `security` says what of it may reach someone without an account
 * ({@see MediaSecurity}) : nothing by default. `captures` lists what an application offers to make on the spot in it — a
 * voice, a film, a photo ({@see MediaCapture}) — : nothing by default, and never a reason to refuse a file. `embeds`
 * names the sites whose media it takes without their file, a video of YouTube
 * ({@see \oihana\api\medias\embeds\MediaEmbeds}) : none by default.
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
     * @param list<MediaSize> $sizes   The named sizes of the copies of its images ; none for no copy.
     * @param string          $copies  When the copies are made, one of {@see MediaCopies}.
     * @param list<string>    $formats The formats of the copies, in the order it prefers them : some of {@see self::COPY_FORMATS}.
     * @param int             $quality The quality of the copies, from 1 to 100.
     * @param array<string, string>|string|null $alternateName The label a reader sees : a text, or a text by language ;
     *                                                         null for its name.
     * @param array<string, string>|string|null $description   What it holds : a text, or a text by language.
     * @param int|null        $order     Its rank among the catalogues ; null to come after those that have one.
     * @param bool            $active    Whether it takes new media ; false for an archived catalogue.
     * @param bool            $system    Whether it is a catalogue of the system : it is never archived nor destroyed.
     * @param bool            $protected Whether its rules are frozen through a route.
     * @param string|null     $color     The color a reader sees it in, `#RRGGBB` ; null for none.
     * @param MediaSecurity   $security  What of it may reach someone without an account ; nothing by default.
     * @param list<MediaCapture> $captures What an application offers to make on the spot, in the order it shows them,
     *                                     each type once ; none by default.
     * @param list<string>    $embeds    The names of the sites whose media it takes without their file, each once ; none by
     *                                   default.
     * @param bool            $autoPublish Whether a file is published as soon as it enters ; only in a public catalogue, and
     *                                     never by default.
     *
     * @throws InvalidArgumentException If a value cannot be read.
     */
    public function __construct
    (
        public string            $key ,
        public string            $name ,
        public array             $mimeTypes ,
        public int               $maxBytes ,
        public bool              $public        = false ,
        public ?int              $maxPixels     = null ,
        public string            $duplicates    = MediaDuplicates::ALLOW ,
        public ?string           $storage       = null ,
        public int               $trashDays     = self::TRASH_DAYS ,
        public ?int              $maxTotalBytes = null ,
        public array             $photoData     = [] ,
        public array             $sizes         = [] ,
        public string            $copies        = MediaCopies::DEMAND ,
        public array             $formats       = self::FORMATS ,
        public int               $quality       = WriteImageOption::DEFAULT_QUALITY ,
        public array|string|null $alternateName = null ,
        public array|string|null $description   = null ,
        public ?int              $order         = null ,
        public bool              $active        = true ,
        public bool              $system        = false ,
        public bool              $protected     = false ,
        public ?string           $color         = null ,
        public MediaSecurity     $security      = new MediaSecurity() ,
        public array             $captures      = [] ,
        public array             $embeds        = [] ,
        public bool              $autoPublish   = false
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

        if ( $color !== null && preg_match( self::COLOR_PATTERN , $color ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The color of the catalogue "%s" must be written #RRGGBB, "%s" given.' , $key , $color ) ) ;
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

        if ( $autoPublish && !$public )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" publishes its files as soon as they enter (autoPublish) : it must be public.' , $key ) ) ;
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

        $made = array_map( static fn( MediaCapture $capture ) :string => $capture->additionalType , $captures ) ;

        if ( array_unique( $made ) !== $made )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" names a capture twice : %s.' , $key , implode( ', ' , $made ) ) ) ;
        }

        if ( array_unique( $embeds ) !== $embeds )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" names a site twice : %s.' , $key , implode( ', ' , $embeds ) ) ) ;
        }

        foreach ( $embeds as $site )
        {
            if ( preg_match( self::KEY_PATTERN , $site ) !== 1 )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue "%s" names a site it cannot read : "%s".' , $key , $site ) ) ;
            }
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

        $names = [] ;

        foreach ( $sizes as $size )
        {
            if ( isset( $names[ $size->name ] ) )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue "%s" declares the size "%s" twice.' , $key , $size->name ) ) ;
            }

            $names[ $size->name ] = true ;
        }

        if ( !MediaCopies::includes( $copies , true ) )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" does not know when to make its copies : "%s".' , $key , $copies ) ) ;
        }

        if ( $formats === [] || count( array_unique( $formats ) ) !== count( $formats ) )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" must name the formats of its copies, each once.' , $key ) ) ;
        }

        foreach ( $formats as $format )
        {
            if ( !array_key_exists( $format , self::COPY_FORMATS ) )
            {
                throw new InvalidArgumentException
                (
                    sprintf( 'The catalogue "%s" names a format of copy it cannot make : "%s" ; it may name %s.' , $key , $format , implode( ', ' , array_keys( self::COPY_FORMATS ) ) )
                ) ;
            }
        }

        if ( $quality < 1 || $quality > 100 )
        {
            throw new InvalidArgumentException( sprintf( 'The quality of the copies of the catalogue "%s" must be from 1 to 100, %d given.' , $key , $quality ) ) ;
        }

        foreach ( [ Schema::ALTERNATE_NAME => $alternateName , Schema::DESCRIPTION => $description ] as $field => $label )
        {
            if ( $label !== null && !mediaIsLabel( $label ) )
            {
                throw new InvalidArgumentException( sprintf( 'The field "%s" of the catalogue "%s" is a text, or a text by language.' , $field , $key ) ) ;
            }
        }
    }

    /**
     * The family of the audio types.
     */
    public const string AUDIO_FAMILY = 'audio/' ;

    /**
     * The pattern of a color : `#RRGGBB`, in capitals or not.
     */
    public const string COLOR_PATTERN = '/^#[a-fA-F0-9]{6}$/' ;

    /**
     * The formats a copy may be written in, and the type of each.
     */
    public const array COPY_FORMATS =
    [
        ImageFormat::JPEG => ImageMimeType::JPEG ,
        ImageFormat::PNG  => ImageMimeType::PNG  ,
        ImageFormat::WEBP => ImageMimeType::WEBP ,
    ] ;

    /**
     * The formats of the copies of a catalogue that does not say.
     */
    public const array FORMATS = [ ImageFormat::WEBP ] ;

    /**
     * The family of the image types.
     */
    public const string IMAGE_FAMILY = 'image/' ;

    /**
     * The pattern of the key of a catalogue.
     */
    public const string KEY_PATTERN = '/^[a-z][a-z0-9_]*$/' ;

    /**
     * The keys a block of the configuration may hold — those of a document of the base, its key aside.
     */
    public const array KEYS =
    [
        Schema::ACTIVE               ,
        Schema::ALTERNATE_NAME       ,
        MediaCatalogue::AUTO_PUBLISH ,
        MediaCatalogue::CAPTURES     ,
        MediaCatalogue::COLOR        ,
        MediaConfig::COPIES          ,
        Schema::DESCRIPTION          ,
        MediaConfig::DUPLICATES      ,
        MediaCatalogue::EMBEDS       ,
        MediaConfig::FORMATS         ,
        MediaConfig::KEY             ,
        MediaConfig::MAX_BYTES       ,
        MediaConfig::MAX_PIXELS      ,
        MediaConfig::MAX_TOTAL_BYTES ,
        MediaConfig::MIME_TYPES      ,
        MediaConfig::NAME            ,
        MediaCatalogue::ORDER        ,
        MediaConfig::PHOTO_DATA      ,
        MediaCatalogue::PROTECTED    ,
        MediaConfig::PUBLIC          ,
        MediaConfig::QUALITY         ,
        MediaConfig::SECURITY        ,
        MediaConfig::SIZES           ,
        MediaConfig::STORAGE         ,
        MediaCatalogue::SYSTEM       ,
        MediaConfig::TRASH_DAYS      ,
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
     * The name falls back on the key, `public` and `autoPublish` on `false`, `duplicates` on `allow`, `storage` on the
     * only storage declared, `maxTotalBytes` on no limit, `photoData` on {@see self::PHOTO_DATA}, `sizes` on none, `copies` on
     * `demand`, `formats` on {@see self::FORMATS}, `quality` on 80, `alternateName`, `description`, `order` and
     * `color` on nothing, `captures` and `embeds` on none, `active` on `true`, `system` and `protected` on `false`, `maxPixels` on
     * nothing — but it is required when the catalogue takes images ; every other key is required, and a key the
     * catalogue does not know is refused — a misspelled rule would otherwise be dropped in silence.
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

        $name       = $definition[ MediaConfig::NAME            ] ?? $key ;
        $mimeTypes  = $definition[ MediaConfig::MIME_TYPES      ] ?? null ;
        $maxBytes   = $definition[ MediaConfig::MAX_BYTES       ] ?? null ;
        $public     = $definition[ MediaConfig::PUBLIC          ] ?? false ;
        $maxPixels  = $definition[ MediaConfig::MAX_PIXELS      ] ?? null ;
        $duplicates = $definition[ MediaConfig::DUPLICATES      ] ?? MediaDuplicates::ALLOW ;
        $storage    = $definition[ MediaConfig::STORAGE         ] ?? null ;
        $trashDays  = $definition[ MediaConfig::TRASH_DAYS      ] ?? self::TRASH_DAYS ;
        $maxTotal   = $definition[ MediaConfig::MAX_TOTAL_BYTES ] ?? null ;
        $photoData  = $definition[ MediaConfig::PHOTO_DATA      ] ?? [] ;
        $sizes      = $definition[ MediaConfig::SIZES           ] ?? [] ;
        $copies     = $definition[ MediaConfig::COPIES          ] ?? MediaCopies::DEMAND ;
        $formats    = $definition[ MediaConfig::FORMATS         ] ?? self::FORMATS ;
        $quality    = $definition[ MediaConfig::QUALITY         ] ?? WriteImageOption::DEFAULT_QUALITY ;
        $alternate  = $definition[ Schema::ALTERNATE_NAME       ] ?? null ;
        $describe   = $definition[ Schema::DESCRIPTION          ] ?? null ;
        $order      = $definition[ MediaCatalogue::ORDER        ] ?? null ;
        $color      = $definition[ MediaCatalogue::COLOR        ] ?? null ;
        $active     = $definition[ Schema::ACTIVE               ] ?? true ;
        $system     = $definition[ MediaCatalogue::SYSTEM       ] ?? false ;
        $protected  = $definition[ MediaCatalogue::PROTECTED    ] ?? false ;
        $security   = $definition[ MediaConfig::SECURITY        ] ?? [] ;
        $captures   = $definition[ MediaCatalogue::CAPTURES     ] ?? [] ;
        $embeds     = $definition[ MediaCatalogue::EMBEDS       ] ?? [] ;
        $publishes  = $definition[ MediaCatalogue::AUTO_PUBLISH ] ?? false ;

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

        if ( !is_bool( $publishes ) )
        {
            throw new InvalidArgumentException( sprintf( 'The "%s" rule of the catalogue "%s" must be true or false.' , MediaCatalogue::AUTO_PUBLISH , $key ) ) ;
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

        if ( !is_array( $sizes ) || !array_is_list( $sizes ) || array_filter( $sizes , is_array( ... ) ) !== $sizes )
        {
            throw new InvalidArgumentException( sprintf( 'The sizes of the catalogue "%s" must be a list of tables.' , $key ) ) ;
        }

        if ( !is_string( $copies ) )
        {
            throw new InvalidArgumentException( sprintf( 'The "copies" rule of the catalogue "%s" must be a string.' , $key ) ) ;
        }

        if ( !is_array( $formats ) || array_filter( $formats , is_string( ... ) ) !== $formats || !array_is_list( $formats ) )
        {
            throw new InvalidArgumentException( sprintf( 'The formats of the copies of the catalogue "%s" must be a list of strings.' , $key ) ) ;
        }

        if ( !is_int( $quality ) )
        {
            throw new InvalidArgumentException( sprintf( 'The quality of the copies of the catalogue "%s" must be a number.' , $key ) ) ;
        }

        foreach ( [ Schema::ALTERNATE_NAME => $alternate , Schema::DESCRIPTION => $describe ] as $field => $label )
        {
            if ( $label !== null && !mediaIsLabel( $label ) )
            {
                throw new InvalidArgumentException( sprintf( 'The field "%s" of the catalogue "%s" is a text, or a text by language.' , $field , $key ) ) ;
            }
        }

        if ( $order !== null && !is_int( $order ) )
        {
            throw new InvalidArgumentException( sprintf( 'The order of the catalogue "%s" must be a number.' , $key ) ) ;
        }

        if ( $color !== null && !is_string( $color ) )
        {
            throw new InvalidArgumentException( sprintf( 'The color of the catalogue "%s" must be written #RRGGBB.' , $key ) ) ;
        }

        if ( !is_array( $security ) )
        {
            throw new InvalidArgumentException( sprintf( 'The security of the catalogue "%s" must be a table.' , $key ) ) ;
        }

        if ( !is_array( $captures ) || !array_is_list( $captures ) || array_filter( $captures , is_array( ... ) ) !== $captures )
        {
            throw new InvalidArgumentException( sprintf( 'The captures of the catalogue "%s" must be a list of tables.' , $key ) ) ;
        }

        if ( !is_array( $embeds ) || array_filter( $embeds , is_string( ... ) ) !== $embeds || !array_is_list( $embeds ) )
        {
            throw new InvalidArgumentException( sprintf( 'The sites of the catalogue "%s" must be a list of names.' , $key ) ) ;
        }

        if ( !is_bool( $active ) || !is_bool( $system ) || !is_bool( $protected ) )
        {
            throw new InvalidArgumentException( sprintf( 'The flags "%s", "%s" and "%s" of the catalogue "%s" must be true or false.' , Schema::ACTIVE , MediaCatalogue::SYSTEM , MediaCatalogue::PROTECTED , $key ) ) ;
        }

        $captures = array_map( static fn( array $capture ) :MediaCapture => MediaCapture::fromArray( $capture , $key ) , $captures ) ;
        $sizes    = array_map( static fn( array $size ) :MediaSize => MediaSize::fromArray( $size , $key ) , $sizes ) ;

        /**
         * @var array<string, string>             $photoData
         * @var array<string, string>|string|null $alternate
         * @var array<string, string>|string|null $describe
         */
        return new Catalogue
        (
            $key , $name , $mimeTypes , $maxBytes , $public , $maxPixels , $duplicates , $storage , $trashDays , $maxTotal ,
            $photoData , $sizes , $copies , $formats , $quality , $alternate , $describe , $order , $active , $system , $protected ,
            $color , MediaSecurity::fromArray( $security ) , $captures , $embeds , $publishes
        ) ;
    }

    /**
     * Tells whether the catalogue takes a type of file, by its rules ({@see matchesMimeType()}) : a media whose type it
     * no longer takes stays in it, but is not admitted — it is neither published for the first time nor linked again.
     *
     * ```php
     * $posters->admits( 'image/webp' ) ;    // true  : image/*
     * $posters->admits( 'image/svg+xml' ) ; // false : SVG is never taken by a wildcard
     * ```
     *
     * @param string $mimeType The type of the file.
     *
     * @return bool
     */
    public function admits( string $mimeType ) :bool
    {
        return matchesMimeType( $mimeType , $this->mimeTypes ) ;
    }

    /**
     * Tells whether the catalogue makes copies of its images, and of the pictures kept with its other media : it declares
     * sizes, and `copies` is not `none`.
     *
     * @return bool
     */
    public function hasCopies() :bool
    {
        return $this->sizes !== [] && $this->copies !== MediaCopies::NONE ;
    }

    /**
     * Returns the label a reader sees, always by language : the text by language it gives ; its text, or its name when
     * it gives none, under the language given.
     *
     * ```php
     * $posters->labels( 'fr' ) ; // [ 'fr' => 'Affiches' , 'en' => 'Posters' ] — given by language
     * $files->labels( 'fr' ) ;   // [ 'fr' => 'files' ] — no label : its name
     * ```
     *
     * @param string $language The language of a label given as a text, or of the name.
     *
     * @return array<string, string>
     */
    public function labels( string $language ) :array
    {
        if ( is_array( $this->alternateName ) )
        {
            return $this->alternateName ;
        }

        return [ $language => $this->alternateName ?? $this->name ] ;
    }

    /**
     * Tells whether the catalogue takes images without naming the sizes of their copies, nor saying it makes none
     * (`copies` on `none`) : its images have no copy to be shown by.
     *
     * @return bool
     */
    public function lacksSizes() :bool
    {
        return $this->takesImages() && $this->sizes === [] && $this->copies !== MediaCopies::NONE ;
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
     * Returns a size of the catalogue by its name, or null when it declares none of that name.
     *
     * @param string $name The name of the size.
     *
     * @return MediaSize|null
     */
    public function size( string $name ) :?MediaSize
    {
        return array_find( $this->sizes , static fn( MediaSize $size ) :bool => $size->name === $name ) ;
    }

    /**
     * Tells whether the catalogue takes a media, by its rules : the type of its file ({@see self::admits()}), or, for a
     * media of another site, the site (`embeds`). A media it no longer takes stays in it, but is not linked again.
     *
     * ```php
     * $videos->takes( $film  ) ; // true  : a file of the type video/mp4
     * $videos->takes( $video ) ; // false : a video of a site it does not name
     * ```
     *
     * @param object $media The record of the media : its `nature`, its `encodingFormat` and its `source`.
     *
     * @return bool
     */
    public function takes( object $media ) :bool
    {
        if ( ( $media->{ MediaProp::NATURE } ?? null ) === MediaNature::EMBEDDED )
        {
            $source = (array) ( $media->{ MediaProp::SOURCE } ?? [] ) ;

            return in_array( $source[ MediaSource::NAME ] ?? null , $this->embeds , true ) ;
        }

        $format = $media->{ Schema::ENCODING_FORMAT } ?? null ;

        return $this->admits( is_string( $format ) ? $format : '' ) ;
    }

    /**
     * Tells whether the catalogue takes images it must measure : a type `image/…` other than SVG, which has no pixels.
     *
     * @return bool
     */
    public function takesImages() :bool
    {
        return array_any( $this->mimeTypes , mediaHasPixels( ... ) ) ;
    }
}
