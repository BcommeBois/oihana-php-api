<?php

namespace oihana\api\medias\helpers ;

use oihana\enums\Char ;

/**
 * Returns the name of a file or of a folder in an archive, one every system can write on its disk : without the
 * characters Windows refuses, nor a dot or a space at its end, never one of the names it keeps for itself (`CON`, `NUL`…),
 * and 120 characters at most, its extension kept.
 *
 * ```php
 * mediaArchiveName( 'Oak: north?.pdf' , '100042' ) ; // 'Oak  north .pdf'
 * mediaArchiveName( 'nul.txt'         , '100042' ) ; // '_nul.txt'
 * mediaArchiveName( '..'              , '100042' ) ; // '100042'
 * ```
 *
 * @param string $name     The name.
 * @param string $fallback The name used when it holds nothing once cleaned — the key of the record.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaArchiveName( string $name , string $fallback ) :string
{
    $most  = 120 ;
    $clean = trim( (string) preg_replace( '/[\x00-\x1F\x7F<>:"\/\\\\|?*]/u' , Char::SPACE , mb_scrub( $name ) ) ) ;
    $clean = rtrim( $clean , '. ' ) ;

    if ( $clean === Char::EMPTY )
    {
        return $fallback ;
    }

    if ( mb_strlen( $clean ) > $most )
    {
        $extension = preg_match( '/\.[A-Za-z0-9]{1,10}$/' , $clean , $found ) === 1 ? $found[ 0 ] : Char::EMPTY ;
        $clean     = rtrim( mb_substr( $clean , 0 , $most - strlen( $extension ) ) , '. ' ) . $extension ;
    }

    return preg_match( '/^(con|prn|aux|nul|com[0-9]|lpt[0-9])(\.|$)/i' , $clean ) === 1 ? '_' . $clean : $clean ;
}
