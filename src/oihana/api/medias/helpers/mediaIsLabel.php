<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\MediaProperties ;

/**
 * Whether a value is a label of the media library : a text, or a text by language — the `alternateName` and the
 * `description` of a property, of a storage or of a catalogue.
 *
 * A language matches {@see MediaProperties::LANGUAGE_PATTERN} (`fr`, `en`, `fr-CA`) ; a text by language holds at
 * least one.
 *
 * ```php
 * mediaIsLabel( 'Photos' ) ;                              // true
 * mediaIsLabel( [ 'fr' => 'Photos' , 'en' => 'Photos' ] ) ; // true
 * mediaIsLabel( [ 'french' => 'Photos' ] ) ;              // false : not a language
 * mediaIsLabel( [] ) ;                                    // false
 * ```
 *
 * @param mixed $value The value.
 *
 * @return bool
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaIsLabel( mixed $value ) :bool
{
    if ( is_string( $value ) )
    {
        return true ;
    }

    if ( !is_array( $value ) || $value === [] )
    {
        return false ;
    }

    foreach ( $value as $language => $text )
    {
        if ( !is_string( $language ) || preg_match( MediaProperties::LANGUAGE_PATTERN , $language ) !== 1 || !is_string( $text ) )
        {
            return false ;
        }
    }

    return true ;
}

