<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaTextExtension ;
use oihana\enums\Char ;
use oihana\files\enums\FileMimeType ;

/**
 * Returns the name of the file of a media : the name given, without the characters a header or a path cannot hold, and
 * with the extension of its type when it has none of them.
 *
 * A plain text keeps the extension of another text it is named with ({@see MediaTextExtension::KEPT}) ; a page or a script
 * does not. A Markdown without an extension gets the short one, `.md`.
 *
 * ```php
 * mediaFileName( 'image/png'       , 'Deck'       , '100042' ) ; // 'Deck.png'
 * mediaFileName( 'application/zip' , ''           , '100042' ) ; // '100042.zip'
 * mediaFileName( 'image/png'       , 'a/"b"'      , '100042' ) ; // 'a  b.png'
 * mediaFileName( 'text/plain'      , 'server.log' , '100042' ) ; // 'server.log'
 * mediaFileName( 'text/plain'      , 'page.html'  , '100042' ) ; // 'page.html.txt'
 * ```
 *
 * @param string $mimeType The MIME type of the content, normalized.
 * @param string $name     The name of the file — the name of the record.
 * @param string $fallback The name used when `$name` holds nothing once cleaned — the key of the record.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaFileName( string $mimeType , string $name , string $fallback ) :string
{
    $clean    = static fn( string $value ) :string => trim( (string) preg_replace( '/[\x00-\x1F\x7F"\\\\\/]+/u' , Char::SPACE , $value ) ) ;
    $filename = $clean( $name ) ;

    if ( $filename === Char::EMPTY )
    {
        $filename = $clean( $fallback ) ;
    }

    $extensions = array_values( array_filter( (array) FileMimeType::getExtension( $mimeType ) , is_string( ... ) ) ) ;
    $kept       = $mimeType === FileMimeType::TXT ? MediaTextExtension::KEPT : $extensions ;
    $lower      = strtolower( $filename ) ;

    if ( $extensions !== [] && !array_any( $kept , static fn( string $extension ) :bool => str_ends_with( $lower , $extension ) ) )
    {
        $filename .= $mimeType === FileMimeType::MD ? MediaTextExtension::MD : $extensions[ 0 ] ;
    }

    return $filename ;
}
