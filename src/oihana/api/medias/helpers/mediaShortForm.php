<?php

namespace oihana\api\medias\helpers ;

use org\schema\constants\Schema ;

/**
 * Keeps of a media what is needed to draw it — its key, its format, its address and its copies — and takes the rest out :
 * its short form, for a media shown in a record held by another one, as the icon of the category of a product.
 *
 * It comes after {@see mediaThumbnails()}, which reads the fields taken out here to give the media its copies. The whole
 * media is read at `/medias/{key}`.
 *
 * A media is an object, or an array with keys — as a relation of a model gives it ; a list is an array without keys. The
 * result is taken by reference, so that a media given as an array is shortened too.
 *
 * ```php
 * mediaThumbnails( $catalogues , $icon ) ;
 * mediaShortForm( $icon ) ;
 * // [ '_key' => '42' , 'encodingFormat' => 'image/png' , 'contentUrl' => '…' , 'thumbnail' => [ … ] ]
 * ```
 *
 * @param mixed $result A media, a list of media, or anything else, left as it is (by reference).
 *
 * @return void
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaShortForm( mixed &$result ) :void
{
    $kept =
    [
        Schema::_KEY            => true ,
        Schema::CONTENT_URL     => true ,
        Schema::ENCODING_FORMAT => true ,
        Schema::THUMBNAIL       => true ,
    ] ;

    if ( is_object( $result ) )
    {
        foreach ( array_keys( array_diff_key( get_object_vars( $result ) , $kept ) ) as $name )
        {
            unset( $result->{ $name } ) ;
        }

        return ;
    }

    if ( !is_array( $result ) )
    {
        return ;
    }

    if ( !array_is_list( $result ) )
    {
        $result = array_intersect_key( $result , $kept ) ;

        return ;
    }

    foreach ( $result as &$media )
    {
        mediaShortForm( $media ) ;
    }

    unset( $media ) ;
}
