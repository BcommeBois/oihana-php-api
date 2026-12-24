<?php

namespace tests\oihana\api\medias ;

/**
 * Builds the smallest MP4 and WebM that tell their tracks : no real sound nor picture is in them.
 */
trait MediaTracksTrait
{
    /**
     * An MP4, one track for each handler : `soun` for a sound, `vide` for pictures.
     *
     * @param string $brand       The brand finfo reads : `isom` for an MP4, `M4A ` and `M4V ` for the files of Apple.
     * @param string ...$handlers The handlers of its tracks.
     */
    private static function mp4File( string $brand , string ...$handlers ) :string
    {
        $box    = static fn( string $name , string $content ) :string => pack( 'N' , 8 + strlen( $content ) ) . $name . $content ;
        $tracks = array_map( static fn( string $handler ) :string => $box( 'trak' , $box( 'mdia' , $box( 'hdlr' , str_repeat( "\x00" , 8 ) . $handler ) ) ) , $handlers ) ;

        return $box( 'ftyp' , $brand . "\x00\x00\x02\x00" . $brand . 'mp41' ) . $box( 'moov' , implode( '' , $tracks ) ) ;
    }

    /**
     * A WebM, one track for each type : `2` for a sound, `1` for pictures.
     *
     * @param int ...$types The types of its tracks.
     */
    private static function webmFile( int ...$types ) :string
    {
        $element = static fn( string $name , string $content ) :string => $name . chr( 0x80 | strlen( $content ) ) . $content ;
        $tracks  = array_map( static fn( int $type ) :string => $element( "\xAE" , "\x83\x81" . chr( $type ) ) , $types ) ;

        return $element( "\x1A\x45\xDF\xA3" , "\x42\x82\x84webm" ) . $element( "\x18\x53\x80\x67" , $element( "\x16\x54\xAE\x6B" , implode( '' , $tracks ) ) ) ;
    }
}
