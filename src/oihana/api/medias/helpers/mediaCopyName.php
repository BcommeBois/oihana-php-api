<?php

namespace oihana\api\medias\helpers ;

use oihana\files\enums\FileMimeType ;

/**
 * Returns the name of the file of a copy : the name of the record without the extension of its original. The extension of
 * the copy is added after it ({@see mediaFileName()}).
 *
 * ```php
 * mediaCopyName( 'deck.JPG' , 'image/jpeg' ) ; // 'deck'
 * mediaCopyName( 'deck'     , 'image/jpeg' ) ; // 'deck'
 * ```
 *
 * @param string $name     The name of the record.
 * @param string $mimeType The MIME type of the original.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaCopyName( string $name , string $mimeType ) :string
{
    $lower = strtolower( $name ) ;

    foreach ( array_filter( (array) FileMimeType::getExtension( $mimeType ) , is_string( ... ) ) as $extension )
    {
        if ( str_ends_with( $lower , $extension ) )
        {
            return substr( $name , 0 , -strlen( $extension ) ) ;
        }
    }

    return $name ;
}
