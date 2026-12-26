<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaOnRemove ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaPhotoRule ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\medias\enums\MediaPropertyRefusal ;
use oihana\api\medias\enums\MediaUnadmittedReason ;
use oihana\api\medias\exceptions\MediaPropertyRefusedException ;
use oihana\enums\Char ;
use oihana\enums\Output ;
use oihana\files\enums\ImageMimeType ;

use function oihana\api\medias\helpers\mediaHasPixels ;
use function oihana\files\matchesMimeType ;

/**
 * A property of a type of resource that holds media : `product.image`, `product.photos`, `product.notice`.
 *
 * A property lives in the data — the administrator of the media library makes it, no deployment needed —, while its
 * type of resource is declared in the code ({@see MediaResource}). It only **narrows** the rules of its catalogues,
 * never widens them : a file sent through it passes the rules of its catalogue, then its own.
 *
 * ```php
 * $photos = MediaProperty::fromArray
 * ([
 *     MediaPropertyField::RESOURCE   => 'products' ,
 *     MediaPropertyField::NAME       => 'photos' ,
 *     MediaPropertyField::MAX        => 20 ,
 *     MediaPropertyField::CATALOGUES => [ 'products' ] ,
 *     MediaPropertyField::MIME_TYPES => [ 'image/jpeg' , 'image/webp' ] ,
 *     MediaPropertyField::MIN_WIDTH  => 800 ,
 * ]) ;
 *
 * $photos->key() ;    // 'products.photos'
 * $photos->isList() ; // true
 *
 * $photos->check( $resources , $catalogues ) ; // throws when it asks more than its catalogues
 * ```
 *
 * `max` gives its shape : 1, one media ; more, an ordered list. An empty `mimeTypes` takes the types of its
 * catalogues ; a null `maxBytes`, `minWidth` or `minHeight` sets no limit of its own. The last two keep a blurred image out :
 * a SVG, drawn at any size without loss, always passes them.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaProperty
{
    /**
     * Creates a property.
     *
     * @param string                $resource   The key of its type of resource.
     * @param string                $name       Its name : a lowercase letter, then letters and digits (`photos`, `technicalSheet`).
     * @param int                   $max        The most media it holds, at least one.
     * @param list<string>          $catalogues The keys of the catalogues its media come from, at least one, each once.
     * @param list<string>          $mimeTypes  The types of file it takes ; none, those of its catalogues.
     * @param int|null              $maxBytes   The largest file it takes, in bytes ; null for the limit of its catalogues.
     * @param int|null              $minWidth   The smallest width of an image it takes, in pixels ; null for none. A SVG passes it.
     * @param int|null              $minHeight  The smallest height of an image it takes, in pixels ; null for none. A SVG passes it.
     * @param array<string, string> $photoData  What it keeps of the data of a photo sent through it : a rule of
     *                                          {@see MediaPhotoRule} by data of {@see MediaPhotoData}.
     * @param bool                  $active     Whether it takes new media.
     * @param bool                  $required   Whether it needs its media : one it holds is not taken away from it
     *                                          ({@see MediaAttacher::assertReleasable()}), and its last one is replaced,
     *                                          never taken out.
     * @param string                $onRemove   What becomes of a media it lets go, one of {@see MediaOnRemove}
     *                                          ({@see MediaReleaser}).
     * @param bool                  $system     Whether the application needs it : no route removes it, nor stops it from
     *                                          taking new media.
     *
     * @throws InvalidArgumentException If a value cannot be read.
     */
    public function __construct
    (
        public string $resource ,
        public string $name ,
        public int    $max ,
        public array  $catalogues ,
        public array  $mimeTypes = [] ,
        public ?int   $maxBytes  = null ,
        public ?int   $minWidth  = null ,
        public ?int   $minHeight = null ,
        public array  $photoData = [] ,
        public bool   $active    = true ,
        public bool   $required  = false ,
        public string $onRemove  = MediaOnRemove::KEEP ,
        public bool   $system    = false
    )
    {
        if ( preg_match( Catalogue::KEY_PATTERN , $resource ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The type of resource of a property must match %s, "%s" given.' , Catalogue::KEY_PATTERN , $resource ) ) ;
        }

        if ( preg_match( self::NAME_PATTERN , $name ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The name of a property must match %s, "%s" given.' , self::NAME_PATTERN , $name ) ) ;
        }

        $label = $resource . self::SEPARATOR . $name ;

        if ( $max < 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The property "%s" must hold at least one media, %d given.' , $label , $max ) ) ;
        }

        if ( $catalogues === [] || count( array_unique( $catalogues ) ) !== count( $catalogues ) )
        {
            throw new InvalidArgumentException( sprintf( 'The property "%s" must name the catalogues of its media, each once.' , $label ) ) ;
        }

        if ( count( array_unique( $mimeTypes ) ) !== count( $mimeTypes ) )
        {
            throw new InvalidArgumentException( sprintf( 'The property "%s" must name each type of file once.' , $label ) ) ;
        }

        foreach ( $mimeTypes as $mimeType )
        {
            if ( preg_match( Catalogue::MIME_TYPE_PATTERN , $mimeType ) !== 1 )
            {
                throw new InvalidArgumentException( sprintf( 'The property "%s" takes a type of file it cannot read : "%s".' , $label , $mimeType ) ) ;
            }
        }

        foreach ( [ MediaPropertyField::MAX_BYTES => $maxBytes , MediaPropertyField::MIN_WIDTH => $minWidth , MediaPropertyField::MIN_HEIGHT => $minHeight ] as $field => $value )
        {
            if ( $value !== null && $value < 1 )
            {
                throw new InvalidArgumentException( sprintf( 'The "%s" of the property "%s" must be at least one, %d given.' , $field , $label , $value ) ) ;
            }
        }

        foreach ( $photoData as $data => $rule )
        {
            if ( !MediaPhotoData::includes( $data , true ) )
            {
                throw new InvalidArgumentException( sprintf( 'The property "%s" names a data of a photo it does not know : "%s".' , $label , $data ) ) ;
            }

            if ( !MediaPhotoRule::includes( $rule , true ) )
            {
                throw new InvalidArgumentException( sprintf( 'The property "%s" gives the data "%s" a rule it does not know : "%s".' , $label , $data , $rule ) ) ;
            }
        }

        if ( !MediaOnRemove::includes( $onRemove , true ) )
        {
            throw new InvalidArgumentException( sprintf( 'The "onRemove" of the property "%s" is one of %s, "%s" given.' , $label , implode( ', ' , [ MediaOnRemove::KEEP , MediaOnRemove::TRASH , MediaOnRemove::PURGE ] ) , $onRemove ) ) ;
        }
    }

    /**
     * The pattern of the name of a property : a lowercase letter, then letters and digits.
     */
    public const string NAME_PATTERN = '/^[a-z][a-zA-Z0-9]*$/' ;

    /**
     * The separator of the type and the name, in the key of a property : `products.photos`.
     */
    public const string SEPARATOR = '.' ;

    /**
     * The fields that hold the rules of a property, in the order {@see toArray()} writes them.
     */
    public const array RULES =
    [
        MediaPropertyField::RESOURCE   ,
        MediaPropertyField::NAME       ,
        MediaPropertyField::MAX        ,
        MediaPropertyField::CATALOGUES ,
        MediaPropertyField::MIME_TYPES ,
        MediaPropertyField::MAX_BYTES  ,
        MediaPropertyField::MIN_WIDTH  ,
        MediaPropertyField::MIN_HEIGHT ,
        MediaPropertyField::PHOTO_DATA ,
        MediaPropertyField::ACTIVE     ,
        MediaPropertyField::REQUIRED   ,
        MediaPropertyField::ON_REMOVE  ,
        MediaPropertyField::SYSTEM     ,
    ] ;

    /**
     * Returns the types of file the property takes from a catalogue : those both take. A wildcard stays one only when both
     * name it ; else the full types of the one that names them. A property that asks for a smallest image
     * ({@see asksImages()}) takes the types of images alone.
     *
     * ```php
     * $catalogue->mimeTypes ;            // [ 'image/*' , 'application/pdf' ]
     * $photos->mimeTypes ;               // [ 'image/webp' , 'image/png' ]
     * $photos->accepts( $catalogue ) ;   // [ 'image/webp' , 'image/png' ]
     * ```
     *
     * @param Catalogue $catalogue The catalogue.
     *
     * @return list<string> Empty when they share none ; when the property names none, those of the catalogue.
     */
    public function accepts( Catalogue $catalogue ) :array
    {
        $mimeTypes = $this->mimeTypes === [] ? $catalogue->mimeTypes : array_values( array_unique(
        [
            ...array_filter( $this->mimeTypes      , static fn( string $mimeType ) :bool => self::takes( $catalogue->mimeTypes , $mimeType ) ) ,
            ...array_filter( $catalogue->mimeTypes , fn( string $mimeType ) :bool => self::takes( $this->mimeTypes , $mimeType ) ) ,
        ])) ;

        return $this->asksImages()
             ? array_values( array_filter( $mimeTypes , static fn( string $mimeType ) :bool => str_starts_with( $mimeType , Catalogue::IMAGE_FAMILY ) ) )
             : $mimeTypes ;
    }

    /**
     * Tells whether the property takes images alone, for it asks for a smallest width or height : a file that is not an
     * image has neither, and is refused ({@see reasons()}). A SVG passes, whatever its size.
     *
     * @return bool
     */
    public function asksImages() :bool
    {
        return $this->minWidth !== null || $this->minHeight !== null ;
    }

    /**
     * Tells whether the property asks no more than its type and its catalogues allow ; throws the first rule it breaks.
     *
     * 1. its type of resource is declared ;
     * 2. its catalogues are declared ;
     * 3. each of its types of file is taken by one of its catalogues — a wildcard (`image/*`) only by a catalogue that
     *    names the same one ;
     * 4. its largest file is no larger than the largest of its catalogues ;
     * 5. a smallest width or height asks for a catalogue that takes images.
     *
     * @param MediaResources $resources  The register of the types of resource.
     * @param Catalogues     $catalogues The register of the catalogues.
     *
     * @return void
     *
     * @throws MediaPropertyRefusedException When the property breaks a rule : its reason says which, its details give the
     *                                       values at fault — every catalogue, every type of file of this rule.
     */
    public function check( MediaResources $resources , Catalogues $catalogues ) :void
    {
        $key = $this->key() ;

        if ( !$resources->has( $this->resource ) )
        {
            throw new MediaPropertyRefusedException
            (
                MediaPropertyRefusal::UNKNOWN_RESOURCE ,
                $key ,
                sprintf( 'The property "%s" names a type of resource that receives no media : "%s".' , $key , $this->resource ) ,
                [ MediaPropertyField::RESOURCE => $this->resource ]
            ) ;
        }

        $declared = [] ;
        $unknown  = [] ;

        foreach ( $this->catalogues as $name )
        {
            $catalogue = $catalogues->get( $name ) ;

            if ( $catalogue === null )
            {
                $unknown[] = $name ;
                continue ;
            }

            $declared[] = $catalogue ;
        }

        if ( $unknown !== [] )
        {
            throw new MediaPropertyRefusedException
            (
                MediaPropertyRefusal::UNKNOWN_CATALOGUE ,
                $key ,
                sprintf( 'The property "%s" names a catalogue that is not declared : "%s".' , $key , implode( '", "' , $unknown ) ) ,
                [ MediaPropertyField::CATALOGUES => $unknown ]
            ) ;
        }

        $refused = array_values( array_filter
        (
            $this->mimeTypes ,
            static fn( string $mimeType ) :bool => !array_any( $declared , static fn( Catalogue $catalogue ) :bool => self::takes( $catalogue->mimeTypes , $mimeType ) )
        )) ;

        if ( $refused !== [] )
        {
            throw new MediaPropertyRefusedException
            (
                MediaPropertyRefusal::MIME_TYPES ,
                $key ,
                sprintf( 'The property "%s" takes a type of file none of its catalogues takes : "%s".' , $key , implode( '", "' , $refused ) ) ,
                [ MediaPropertyField::MIME_TYPES => $refused ]
            ) ;
        }

        $largest = array_reduce( $declared , static fn( int $largest , Catalogue $catalogue ) :int => max( $largest , $catalogue->maxBytes ) , 0 ) ;

        if ( $this->maxBytes !== null && $this->maxBytes > $largest )
        {
            throw new MediaPropertyRefusedException
            (
                MediaPropertyRefusal::MAX_BYTES ,
                $key ,
                sprintf( 'The property "%s" takes files of %d bytes, larger than its catalogues take : %d.' , $key , $this->maxBytes , $largest ) ,
                [ MediaPropertyField::MAX_BYTES => $this->maxBytes , Output::LIMIT => $largest ]
            ) ;
        }

        if ( $this->asksImages() && !array_any( $declared , static fn( Catalogue $catalogue ) :bool => $catalogue->takesImages() ) )
        {
            throw new MediaPropertyRefusedException
            (
                MediaPropertyRefusal::IMAGES ,
                $key ,
                sprintf( 'The property "%s" sets a smallest image, but none of its catalogues takes images.' , $key ) ,
                array_filter
                (
                    [ MediaPropertyField::MIN_WIDTH => $this->minWidth , MediaPropertyField::MIN_HEIGHT => $this->minHeight ] ,
                    static fn( ?int $value ) :bool => $value !== null
                )
            ) ;
        }
    }

    /**
     * Creates a property from a document or a body : the fields of {@see self::RULES} ; any other is left aside.
     *
     * `max` falls back on 1, `mimeTypes` on none, `maxBytes`, `minWidth` and `minHeight` on null, `photoData` on none,
     * `active` on true, `required` and `system` on false, `onRemove` on {@see MediaOnRemove::KEEP} ; `resource`, `name` and
     * `catalogues` are required.
     *
     * @param array<mixed>|object $document The document.
     *
     * @return MediaProperty
     *
     * @throws InvalidArgumentException If the document cannot be read.
     */
    public static function fromArray( array|object $document ) :MediaProperty
    {
        $document   = is_object( $document ) ? get_object_vars( $document ) : $document ;
        $resource   = $document[ MediaPropertyField::RESOURCE   ] ?? null ;
        $name       = $document[ MediaPropertyField::NAME       ] ?? null ;
        $max        = $document[ MediaPropertyField::MAX        ] ?? 1 ;
        $catalogues = $document[ MediaPropertyField::CATALOGUES ] ?? null ;
        $mimeTypes  = $document[ MediaPropertyField::MIME_TYPES ] ?? [] ;
        $maxBytes   = $document[ MediaPropertyField::MAX_BYTES  ] ?? null ;
        $minWidth   = $document[ MediaPropertyField::MIN_WIDTH  ] ?? null ;
        $minHeight  = $document[ MediaPropertyField::MIN_HEIGHT ] ?? null ;
        $photoData  = $document[ MediaPropertyField::PHOTO_DATA ] ?? [] ;
        $active     = $document[ MediaPropertyField::ACTIVE     ] ?? true ;
        $required   = $document[ MediaPropertyField::REQUIRED   ] ?? false ;
        $onRemove   = $document[ MediaPropertyField::ON_REMOVE  ] ?? MediaOnRemove::KEEP ;
        $system     = $document[ MediaPropertyField::SYSTEM     ] ?? false ;

        if ( !is_string( $resource ) || !is_string( $name ) )
        {
            throw new InvalidArgumentException( 'A property needs its type of resource and its name, as strings.' ) ;
        }

        $label = $resource . self::SEPARATOR . $name ;

        if ( !is_int( $max ) )
        {
            throw new InvalidArgumentException( sprintf( 'The "max" of the property "%s" must be a number.' , $label ) ) ;
        }

        if ( !self::isTextList( $catalogues ) )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogues of the property "%s" must be a list of strings.' , $label ) ) ;
        }

        if ( !self::isTextList( $mimeTypes ) )
        {
            throw new InvalidArgumentException( sprintf( 'The types of file of the property "%s" must be a list of strings.' , $label ) ) ;
        }

        foreach ( [ MediaPropertyField::MAX_BYTES => $maxBytes , MediaPropertyField::MIN_WIDTH => $minWidth , MediaPropertyField::MIN_HEIGHT => $minHeight ] as $field => $value )
        {
            if ( $value !== null && !is_int( $value ) )
            {
                throw new InvalidArgumentException( sprintf( 'The "%s" of the property "%s" must be a number, or null.' , $field , $label ) ) ;
            }
        }

        if ( is_object( $photoData ) )
        {
            $photoData = (array) $photoData ;
        }

        if ( !is_array( $photoData ) || array_filter( $photoData , is_string( ... ) ) !== $photoData || array_filter( array_keys( $photoData ) , is_string( ... ) ) !== array_keys( $photoData ) )
        {
            throw new InvalidArgumentException( sprintf( 'The "photoData" of the property "%s" must give a rule, as a string, by data.' , $label ) ) ;
        }

        foreach ( [ MediaPropertyField::ACTIVE => $active , MediaPropertyField::REQUIRED => $required , MediaPropertyField::SYSTEM => $system ] as $field => $value )
        {
            if ( !is_bool( $value ) )
            {
                throw new InvalidArgumentException( sprintf( 'The "%s" of the property "%s" must be true or false.' , $field , $label ) ) ;
            }
        }

        if ( !is_string( $onRemove ) )
        {
            throw new InvalidArgumentException( sprintf( 'The "onRemove" of the property "%s" must be a text.' , $label ) ) ;
        }

        /**
         * @var list<string>          $catalogues
         * @var list<string>          $mimeTypes
         * @var int|null              $maxBytes
         * @var int|null              $minWidth
         * @var int|null              $minHeight
         * @var array<string, string> $photoData
         * @var bool                  $active
         * @var bool                  $required
         * @var bool                  $system
         */
        return new MediaProperty( $resource , $name , $max , $catalogues , $mimeTypes , $maxBytes , $minWidth , $minHeight , $photoData , $active , $required , $onRemove , $system ) ;
    }

    /**
     * Tells whether the property holds an ordered list of media — more than one —, or one media.
     *
     * @return bool
     */
    public function isList() :bool
    {
        return $this->max > 1 ;
    }

    /**
     * Returns the key of the property : its type and its name, `products.photos`.
     *
     * @return string
     */
    public function key() :string
    {
        return $this->resource . self::SEPARATOR . $this->name ;
    }

    /**
     * Returns the property narrowed to what its catalogues take, or null when it cannot be :
     *
     * - a type of file none of its catalogues takes is left out — null when none is left, for an empty list would take
     *   every type of its catalogues : wider, not narrower ;
     * - its largest file is brought down to the largest of its catalogues ;
     * - a smallest width or height is left out when none of its catalogues takes images.
     *
     * A catalogue it names that is not declared is left aside : {@see check()} still refuses it ; null when none is.
     *
     * ```php
     * $datasheet->mimeTypes ;                             // [ 'application/pdf' , 'image/svg+xml' ]
     * $datasheet->narrowed( $catalogues )?->mimeTypes ;   // [ 'application/pdf' ] — the SVG is no longer taken
     * ```
     *
     * @param Catalogues $catalogues The register of the catalogues.
     *
     * @return MediaProperty|null
     */
    public function narrowed( Catalogues $catalogues ) :?MediaProperty
    {
        $declared = array_values( array_filter( array_map( $catalogues->get( ... ) , $this->catalogues ) ) ) ;

        if ( $declared === [] )
        {
            return null ;
        }

        $mimeTypes = array_values( array_filter
        (
            $this->mimeTypes ,
            static fn( string $mimeType ) :bool => array_any( $declared , static fn( Catalogue $catalogue ) :bool => self::takes( $catalogue->mimeTypes , $mimeType ) )
        )) ;

        if ( $this->mimeTypes !== [] && $mimeTypes === [] )
        {
            return null ;
        }

        $largest = array_reduce( $declared , static fn( int $largest , Catalogue $catalogue ) :int => max( $largest , $catalogue->maxBytes ) , 0 ) ;
        $images  = array_any( $declared , static fn( Catalogue $catalogue ) :bool => $catalogue->takesImages() ) ;

        return new MediaProperty
        (
            $this->resource ,
            $this->name ,
            $this->max ,
            $this->catalogues ,
            $mimeTypes ,
            $this->maxBytes !== null && $this->maxBytes > $largest ? $largest : $this->maxBytes ,
            $images ? $this->minWidth  : null ,
            $images ? $this->minHeight : null ,
            $this->photoData ,
            $this->active ,
            $this->required ,
            $this->onRemove ,
            $this->system
        ) ;
    }

    /**
     * Returns every reason why the property does not take a media : its catalogue is one of the property, its type one the
     * property takes, its weight and its dimensions within the limits of the property.
     *
     * A limit the property does not set is not checked ; a dimension the media does not tell fails a smallest one. Only
     * the dimensions of an image count : they are measured. Those of a video are told by its sender ({@see MediaFacts}),
     * and a video always fails a smallest one. A SVG never does : it is drawn at any size without loss.
     *
     * How many media the property holds is not asked : it says nothing of this one.
     *
     * ```php
     * $photos->reasons( 'posters' , 'image/webp' , 204800 , 1600 , 1200 ) ;   // [] : taken
     * $photos->reasons( 'posters' , 'image/webp' , 9437184 , 640 , 480 ) ;    // [ 'maxBytes' , 'minWidth' ]
     * ```
     *
     * @param string   $catalogue The key of the catalogue of the media.
     * @param string   $mimeType  The type of its file, or for a media of another site the wildcard of its kind
     *                            ({@see \oihana\api\medias\helpers\mediaFormat()}).
     * @param int|null $bytes     The weight of its file, in bytes.
     * @param int|null $width     Its width, in pixels.
     * @param int|null $height    Its height, in pixels.
     *
     * @return list<string> Each one of {@see MediaUnadmittedReason} ; empty when the property takes the media.
     */
    public function reasons( string $catalogue , string $mimeType , ?int $bytes = null , ?int $width = null , ?int $height = null ) :array
    {
        $reasons  = [] ;
        $drawing  = $mimeType === ImageMimeType::SVG ;
        $measured = mediaHasPixels( $mimeType ) ;

        if ( !in_array( $catalogue , $this->catalogues , true ) )
        {
            $reasons[] = MediaUnadmittedReason::CATALOGUE ;
        }

        if ( $this->mimeTypes !== [] && !matchesMimeType( $mimeType , $this->mimeTypes ) )
        {
            $reasons[] = MediaUnadmittedReason::MIME_TYPE ;
        }

        if ( $this->maxBytes !== null && ( $bytes ?? 0 ) > $this->maxBytes )
        {
            $reasons[] = MediaUnadmittedReason::MAX_BYTES ;
        }

        if ( !$drawing && $this->minWidth !== null && ( !$measured || ( $width ?? 0 ) < $this->minWidth ) )
        {
            $reasons[] = MediaUnadmittedReason::MIN_WIDTH ;
        }

        if ( !$drawing && $this->minHeight !== null && ( !$measured || ( $height ?? 0 ) < $this->minHeight ) )
        {
            $reasons[] = MediaUnadmittedReason::MIN_HEIGHT ;
        }

        return $reasons ;
    }

    /**
     * Tells, in a sentence, the first of the {@see reasons()} why the property does not take a media, or null when it takes
     * it.
     *
     * ```php
     * $photos->refusal( 'posters' , 'image/webp' , 204800 , 1600 , 1200 ) ; // null : taken
     * $photos->refusal( 'posters' , 'image/svg+xml' , 2048 , 24 , 24 ) ;    // null : a drawing has no smallest size
     * $photos->refusal( 'sheets'  , 'application/pdf' , 204800 ) ;          // 'The catalogue "sheets" is not one of …'
     * ```
     *
     * @param string   $catalogue The key of the catalogue of the media.
     * @param string   $mimeType  The type of its file, or for a media of another site the wildcard of its kind
     *                            ({@see \oihana\api\medias\helpers\mediaFormat()}).
     * @param int|null $bytes     The weight of its file, in bytes.
     * @param int|null $width     Its width, in pixels.
     * @param int|null $height    Its height, in pixels.
     *
     * @return string|null The reason, or null when the property takes the media.
     */
    public function refusal( string $catalogue , string $mimeType , ?int $bytes = null , ?int $width = null , ?int $height = null ) :?string
    {
        $label = $this->key() ;

        return match ( $this->reasons( $catalogue , $mimeType , $bytes , $width , $height )[ 0 ] ?? null )
        {
            MediaUnadmittedReason::CATALOGUE  => sprintf( 'The catalogue "%s" is not one of the property "%s".'    , $catalogue , $label ) ,
            MediaUnadmittedReason::MIME_TYPE  => sprintf( 'The property "%s" does not take the type "%s".'          , $label , $mimeType ) ,
            MediaUnadmittedReason::MAX_BYTES  => sprintf( 'The property "%s" takes files of %d bytes at most.'      , $label , $this->maxBytes ) ,
            MediaUnadmittedReason::MIN_WIDTH  => sprintf( 'The property "%s" takes images %d pixels wide at least.' , $label , $this->minWidth ) ,
            MediaUnadmittedReason::MIN_HEIGHT => sprintf( 'The property "%s" takes images %d pixels high at least.' , $label , $this->minHeight ) ,
            default                           => null ,
        } ;
    }

    /**
     * Returns the rules of the property, as they are written : the fields of {@see self::RULES}.
     *
     * @return array<string, mixed>
     */
    public function toArray() :array
    {
        return
        [
            MediaPropertyField::RESOURCE   => $this->resource   ,
            MediaPropertyField::NAME       => $this->name       ,
            MediaPropertyField::MAX        => $this->max        ,
            MediaPropertyField::CATALOGUES => $this->catalogues ,
            MediaPropertyField::MIME_TYPES => $this->mimeTypes  ,
            MediaPropertyField::MAX_BYTES  => $this->maxBytes   ,
            MediaPropertyField::MIN_WIDTH  => $this->minWidth   ,
            MediaPropertyField::MIN_HEIGHT => $this->minHeight  ,
            MediaPropertyField::PHOTO_DATA => $this->photoData  ,
            MediaPropertyField::ACTIVE     => $this->active     ,
            MediaPropertyField::REQUIRED   => $this->required   ,
            MediaPropertyField::ON_REMOVE  => $this->onRemove   ,
            MediaPropertyField::SYSTEM     => $this->system     ,
        ] ;
    }

    /**
     * Tells whether a value is a list of strings.
     *
     * @param mixed $value The value.
     *
     * @return bool
     */
    private static function isTextList( mixed $value ) :bool
    {
        return is_array( $value ) && array_is_list( $value ) && array_filter( $value , is_string( ... ) ) === $value ;
    }

    /**
     * Tells whether a list of types of file takes a type : a full type by the rules of the list ({@see matchesMimeType()}), a
     * wildcard only when the list names the same one.
     *
     * @param list<string> $mimeTypes The types of the list.
     * @param string       $mimeType  The type.
     *
     * @return bool
     */
    private static function takes( array $mimeTypes , string $mimeType ) :bool
    {
        return str_ends_with( $mimeType , Char::SLASH . Char::ASTERISK )
             ? in_array( $mimeType , $mimeTypes , true )
             : matchesMimeType( $mimeType , $mimeTypes ) ;
    }
}
