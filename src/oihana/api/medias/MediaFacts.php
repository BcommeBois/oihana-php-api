<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\enums\Char ;
use oihana\files\enums\FileMimeType ;

use org\schema\constants\Schema ;

use function oihana\files\normalizeMimeType ;

/**
 * What the sender of a file tells of it, that the media library does not measure : the length of a sound or of a video,
 * the size of a video, the waveform of a sound, the number of pages of a PDF. All are optional.
 *
 * | Field             | Told of          | Value                                                         | Kept        |
 * | :--               | :--              | :--                                                           | :--         |
 * | `duration`        | a sound, a video | seconds, more than 0, {@see self::MAX_DURATION} at most       | 3 decimals  |
 * | `numberOfPages`   | a PDF            | a whole number from 1 to {@see self::MAX_PAGES}               | as it is    |
 * | `peaks`           | a sound, a video | a list of 1 to {@see self::MAX_PEAKS} numbers from 0 to 1     | 2 decimals  |
 * | `width`, `height` | a video          | whole numbers from 1 to {@see self::MAX_PIXELS}, both or none | as they are |
 *
 * A video may have a waveform : a voice recorded by a browser is often a video without an image.
 *
 * The values are checked when the object is made, whatever the file : a value of a form is a text — a waveform is one
 * text, its JSON —, a value of a JSON body is what it is. Null, or an empty text, tells that nothing is known.
 *
 * 🚨 **They are declarations, never measures** : the library keeps them, serves them, and decides nothing with them — no
 * right, no limit, no place. The size of an image is measured in the file ({@see MediaRecorder}), and told by nobody.
 *
 * ```php
 * $facts = new MediaFacts( [ 'duration' => '192.4' , 'peaks' => '[0.061,0.42,1]' , 'numberOfPages' => '12' ] ) ;
 *
 * $facts->of( 'audio/mpeg' ) ;             // [ 'duration' => 192.4 , 'peaks' => [ 0.06 , 0.42 , 1.0 ] ]
 * $facts->of( 'image/jpeg' ) ;             // []
 * $facts->foreignTo( 'application/pdf' ) ; // [ 'duration' , 'peaks' ]
 *
 * new MediaFacts( [ 'duration' => 'long' ] ) ; // InvalidArgumentException
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaFacts
{
    /**
     * Checks what is told of a file.
     *
     * @param array<array-key, mixed> $values The values, by field of {@see MediaUploadField::FACT_FIELDS}.
     *
     * @throws InvalidArgumentException When a field is not one of them, or its value cannot be read.
     */
    public function __construct( array $values = [] )
    {
        $facts = [] ;

        foreach ( $values as $field => $value )
        {
            if ( !in_array( $field , MediaUploadField::FACT_FIELDS , true ) )
            {
                throw new InvalidArgumentException( sprintf( 'Nothing is told of a file under "%s".' , $field ) ) ;
            }

            $empty = $value === null || ( is_string( $value ) && trim( $value ) === Char::EMPTY ) ;

            $facts[ $field ] = $empty ? null : match ( $field )
            {
                Schema::DURATION        => self::duration( $value ) ,
                Schema::NUMBER_OF_PAGES => self::whole( $field , $value , self::MAX_PAGES ) ,
                MediaProp::PEAKS        => self::peaks( $value ) ,
                default                 => self::whole( $field , $value , self::MAX_PIXELS ) ,
            } ;
        }

        $sides = array_intersect_key( $facts , [ Schema::HEIGHT => true , Schema::WIDTH => true ] ) ;

        if ( count( $sides ) === 1 || count( array_filter( $sides , is_null( ... ) ) ) === 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The fields "%s" and "%s" are given, or cleared, together.' , Schema::WIDTH , Schema::HEIGHT ) ) ;
        }

        $this->values = $facts ;
    }

    /**
     * The longest sound or video, in seconds : seven days.
     */
    public const int MAX_DURATION = 604800 ;

    /**
     * The most pages of a document.
     */
    public const int MAX_PAGES = 100000 ;

    /**
     * The most values of a waveform.
     */
    public const int MAX_PEAKS = 1000 ;

    /**
     * The largest width, and the largest height, of a video.
     */
    public const int MAX_PIXELS = 16384 ;

    /**
     * The start of the type of a sound.
     */
    private const string AUDIO = 'audio/' ;

    /**
     * The decimals kept of a duration.
     */
    private const int DURATION_DECIMALS = 3 ;

    /**
     * The decimals kept of a value of a waveform.
     */
    private const int PEAKS_DECIMALS = 2 ;

    /**
     * The start of the type of a video.
     */
    private const string VIDEO = 'video/' ;

    /**
     * What is told, checked, by field : null for what is not known.
     *
     * @var array<array-key, int|float|list<float>|null>
     */
    public array $values ;

    /**
     * Returns the fields given that tell nothing of a type of file.
     *
     * @param string $mimeType The type of the file.
     *
     * @return list<string>
     */
    public function foreignTo( string $mimeType ) :array
    {
        return array_values( array_map( strval( ... ) , array_diff( array_keys( $this->values ) , self::fieldsOf( $mimeType ) ) ) ) ;
    }

    /**
     * Returns what is told that a type of file takes ; the rest is left aside.
     *
     * @param string $mimeType The type of the file.
     *
     * @return array<array-key, int|float|list<float>|null>
     */
    public function of( string $mimeType ) :array
    {
        return array_intersect_key( $this->values , array_flip( self::fieldsOf( $mimeType ) ) ) ;
    }

    /**
     * Reads a duration, in seconds.
     *
     * @param mixed $value The value.
     *
     * @return float
     *
     * @throws InvalidArgumentException When it is not one.
     */
    private static function duration( mixed $value ) :float
    {
        $seconds = is_int( $value ) || is_float( $value ) || is_string( $value ) ? filter_var( $value , FILTER_VALIDATE_FLOAT ) : false ;
        $seconds = $seconds === false ? 0.0 : round( $seconds , self::DURATION_DECIMALS ) ;

        if ( $seconds <= 0 || $seconds > self::MAX_DURATION )
        {
            throw new InvalidArgumentException( sprintf( 'The field "%s" must be a number of seconds, more than 0 and %d at most.' , Schema::DURATION , self::MAX_DURATION ) ) ;
        }

        return $seconds ;
    }

    /**
     * Returns the fields that tell something of a type of file.
     *
     * @param string $mimeType The type of the file.
     *
     * @return list<string>
     */
    private static function fieldsOf( string $mimeType ) :array
    {
        $mimeType = normalizeMimeType( $mimeType ) ;

        return match ( true )
        {
            str_starts_with( $mimeType , self::AUDIO ) => [ Schema::DURATION , MediaProp::PEAKS ] ,
            str_starts_with( $mimeType , self::VIDEO ) => [ Schema::DURATION , Schema::HEIGHT , MediaProp::PEAKS , Schema::WIDTH ] ,
            $mimeType === FileMimeType::PDF            => [ Schema::NUMBER_OF_PAGES ] ,
            default                                    => [] ,
        } ;
    }

    /**
     * Reads a waveform : a list, or the JSON of one.
     *
     * @param mixed $value The value.
     *
     * @return list<float>
     *
     * @throws InvalidArgumentException When it is not one.
     */
    private static function peaks( mixed $value ) :array
    {
        $peaks = is_string( $value ) ? json_decode( $value , true ) : $value ;

        $valid = is_array( $peaks ) && array_is_list( $peaks ) && $peaks !== [] && count( $peaks ) <= self::MAX_PEAKS ;
        $kept  = [] ;

        foreach ( $valid ? $peaks : [] as $peak )
        {
            if ( ( is_int( $peak ) || is_float( $peak ) ) && $peak >= 0 && $peak <= 1 )
            {
                $kept[] = round( $peak , self::PEAKS_DECIMALS ) ;
            }
        }

        if ( !$valid || count( $kept ) !== count( $peaks ) )
        {
            throw new InvalidArgumentException( sprintf( 'The field "%s" must be a list of 1 to %d numbers from 0 to 1.' , MediaProp::PEAKS , self::MAX_PEAKS ) ) ;
        }

        return $kept ;
    }

    /**
     * Reads a whole number, from 1.
     *
     * @param string $field The field.
     * @param mixed  $value The value.
     * @param int    $max   The most it may be.
     *
     * @return int
     *
     * @throws InvalidArgumentException When it is not one.
     */
    private static function whole( string $field , mixed $value , int $max ) :int
    {
        $number = is_int( $value ) || is_float( $value ) || is_string( $value )
                ? filter_var( $value , FILTER_VALIDATE_INT , [ 'options' => [ 'min_range' => 1 , 'max_range' => $max ] ] )
                : false ;

        if ( $number === false )
        {
            throw new InvalidArgumentException( sprintf( 'The field "%s" must be a whole number from 1 to %d.' , $field , $max ) ) ;
        }

        return $number ;
    }
}
