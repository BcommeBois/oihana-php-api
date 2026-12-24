<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaCaptureType ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\constants\Oihana ;

/**
 * What a catalogue offers to make on the spot : a voice, a film or a photo, and the longest it lasts.
 *
 * ```php
 * $voice = new MediaCapture( MediaCaptureType::VOICE , 120 ) ;
 * $film  = MediaCapture::fromArray( [ 'additionalType' => 'video' ] , 'sites' ) ;
 *
 * $film->toArray() ; // [ 'additionalType' => 'video' , 'maxDuration' => 60 ]
 * ```
 *
 * It tells an application what to show, never what the catalogue takes : a film recorded on the spot is a file as any
 * other, held to `mimeTypes` and `maxBytes`. Its length is not checked when it is sent.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaCapture
{
    /**
     * Creates a capture.
     *
     * @param string   $additionalType What is made, one of {@see MediaCaptureType}.
     * @param int|null $maxDuration    The longest recording, in seconds ; null for the one of {@see self::DURATIONS}, and
     *                                 always for a photo.
     *
     * @throws InvalidArgumentException If a value cannot be read.
     */
    public function __construct( public string $additionalType , ?int $maxDuration = null )
    {
        if ( !MediaCaptureType::includes( $additionalType , true ) )
        {
            throw new InvalidArgumentException( sprintf( 'A capture is one of %s, "%s" given.' , implode( ', ' , MediaCaptureType::getAll() ) , $additionalType ) ) ;
        }

        $default = self::DURATIONS[ $additionalType ] ?? null ;

        if ( $maxDuration !== null && $default === null )
        {
            throw new InvalidArgumentException( sprintf( 'The capture "%s" has no duration.' , $additionalType ) ) ;
        }

        if ( $maxDuration !== null && $maxDuration <= 0 )
        {
            throw new InvalidArgumentException( sprintf( 'The capture "%s" must last at least one second, %d given.' , $additionalType , $maxDuration ) ) ;
        }

        $this->maxDuration = $maxDuration ?? $default ;
    }

    /**
     * The longest recording when the catalogue does not say, in seconds, by type ; a type it does not name has none.
     */
    public const array DURATIONS =
    [
        MediaCaptureType::VIDEO => 60  ,
        MediaCaptureType::VOICE => 300 ,
    ] ;

    /**
     * The keys a capture may hold.
     */
    private const array KEYS =
    [
        Oihana::MAX_DURATION    ,
        Schema::ADDITIONAL_TYPE ,
    ] ;

    /**
     * The longest recording, in seconds ; null for a photo.
     */
    public ?int $maxDuration ;

    /**
     * Creates a capture from one entry of the `captures` of a catalogue.
     *
     * @param array<mixed> $definition The entry, with the keys `additionalType` and `maxDuration`.
     * @param string       $catalogue  The key of the catalogue, for the messages.
     *
     * @return MediaCapture
     *
     * @throws InvalidArgumentException If the entry cannot be read, or holds a key a capture does not know.
     */
    public static function fromArray( array $definition , string $catalogue ) :MediaCapture
    {
        $unknown = array_diff( array_map( strval( ... ) , array_keys( $definition ) ) , self::KEYS ) ;

        if ( $unknown !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'A capture of the catalogue "%s" has keys it does not know : %s.' , $catalogue , implode( ', ' , $unknown ) ) ) ;
        }

        $type     = $definition[ Schema::ADDITIONAL_TYPE ] ?? null ;
        $duration = $definition[ Oihana::MAX_DURATION    ] ?? null ;

        if ( !is_string( $type ) )
        {
            throw new InvalidArgumentException( sprintf( 'A capture of the catalogue "%s" must have an additionalType, as a string.' , $catalogue ) ) ;
        }

        if ( $duration !== null && !is_int( $duration ) )
        {
            throw new InvalidArgumentException( sprintf( 'The capture "%s" of the catalogue "%s" must give its longest duration as a number of seconds.' , $type , $catalogue ) ) ;
        }

        return new MediaCapture( $type , $duration ) ;
    }

    /**
     * Returns the capture as it is written and served : its duration is always given, but for a photo.
     *
     * @return array{additionalType: string, maxDuration?: int}
     */
    public function toArray() :array
    {
        return
        [
            Schema::ADDITIONAL_TYPE => $this->additionalType ,
            ...( $this->maxDuration === null ? [] : [ Oihana::MAX_DURATION => $this->maxDuration ] ) ,
        ] ;
    }
}
