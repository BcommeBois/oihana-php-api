<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaConfig ;
use oihana\files\enums\ImageFit ;

use function oihana\files\images\fitDimensions ;

/**
 * A named size of a catalogue : the box its copies are fitted into.
 *
 * ```php
 * $thumb  = new MediaSize( 'thumb'  , 160 , 160 , ImageFit::COVER ) ; // a square, cut around the center
 * $medium = new MediaSize( 'medium' , 640 ) ;                          // 640 px wide at most, the whole image
 *
 * $medium->dimensions( 4032 , 3024 ) ; // [ 640 , 480 ]
 * ```
 *
 * A copy is never larger than its original : an original smaller than the box keeps its size.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaSize
{
    /**
     * Creates a size.
     *
     * @param string   $name   The name, as a reader asks for it (`?size=thumb`) : lowercase letters, digits and
     *                         underscores, starting with a letter.
     * @param int      $width  The width of the box, in pixels.
     * @param int|null $height The height of the box, in pixels ; null for the width alone — a square for `cover`.
     * @param string   $fit    How the image is fitted into the box, one of {@see ImageFit}.
     *
     * @throws InvalidArgumentException If a value cannot be read.
     */
    public function __construct
    (
        public string $name ,
        public int    $width ,
        public ?int   $height = null ,
        public string $fit    = ImageFit::CONTAIN
    )
    {
        if ( preg_match( Catalogue::KEY_PATTERN , $name ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The name of a size must match %s, "%s" given.' , Catalogue::KEY_PATTERN , $name ) ) ;
        }

        if ( $width <= 0 || ( $height !== null && $height <= 0 ) )
        {
            throw new InvalidArgumentException( sprintf( 'The size "%s" must be at least one pixel wide and high.' , $name ) ) ;
        }

        if ( !ImageFit::includes( $fit , true ) )
        {
            throw new InvalidArgumentException( sprintf( 'The size "%s" fits its images a way it does not know : "%s".' , $name , $fit ) ) ;
        }
    }

    /**
     * The length of the version of a copy, in hexadecimal characters
     * ({@see \oihana\api\medias\helpers\mediaCopyVersion()}) : 64 bits, enough for a version, which is no secret.
     */
    public const int VERSION_LENGTH = 16 ;

    /**
     * The keys a size of the configuration may hold.
     */
    private const array KEYS =
    [
        MediaConfig::FIT    ,
        MediaConfig::HEIGHT ,
        MediaConfig::NAME   ,
        MediaConfig::WIDTH  ,
    ] ;

    /**
     * The width and the height of the copy of an original, without the image.
     *
     * @param int $width  The width of the original, upright.
     * @param int $height The height of the original, upright.
     *
     * @return array{0: int, 1: int}
     *
     * @throws InvalidArgumentException If a dimension of the original is not positive.
     */
    public function dimensions( int $width , int $height ) :array
    {
        return fitDimensions( $width , $height , $this->width , $this->height , $this->fit ) ;
    }

    /**
     * Creates a size from one entry of the `sizes` of a catalogue.
     *
     * @param array<mixed> $definition The entry, with the keys `name`, `width`, `height` and `fit` of {@see MediaConfig}.
     * @param string       $catalogue  The key of the catalogue, for the messages.
     *
     * @return MediaSize
     *
     * @throws InvalidArgumentException If the entry cannot be read, or holds a key a size does not know.
     */
    public static function fromArray( array $definition , string $catalogue ) :MediaSize
    {
        $unknown = array_diff( array_map( strval( ... ) , array_keys( $definition ) ) , self::KEYS ) ;

        if ( $unknown !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'A size of the catalogue "%s" has keys it does not know : %s.' , $catalogue , implode( ', ' , $unknown ) ) ) ;
        }

        $name   = $definition[ MediaConfig::NAME   ] ?? null ;
        $width  = $definition[ MediaConfig::WIDTH  ] ?? null ;
        $height = $definition[ MediaConfig::HEIGHT ] ?? null ;
        $fit    = $definition[ MediaConfig::FIT    ] ?? ImageFit::CONTAIN ;

        if ( !is_string( $name ) )
        {
            throw new InvalidArgumentException( sprintf( 'A size of the catalogue "%s" must have a name, as a string.' , $catalogue ) ) ;
        }

        if ( !is_int( $width ) || ( $height !== null && !is_int( $height ) ) )
        {
            throw new InvalidArgumentException( sprintf( 'The size "%s" of the catalogue "%s" must give its width, and its height, as numbers of pixels.' , $name , $catalogue ) ) ;
        }

        if ( !is_string( $fit ) )
        {
            throw new InvalidArgumentException( sprintf( 'The size "%s" of the catalogue "%s" must give its fit as a string.' , $name , $catalogue ) ) ;
        }

        return new MediaSize( $name , $width , $height , $fit ) ;
    }
}
