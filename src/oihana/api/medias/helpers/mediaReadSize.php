<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\MediaSize ;

use org\schema\constants\Schema ;

/**
 * Returns the copy of an image whose reading is a reading of the image : the largest one — by the dimensions it has, or
 * by the width of the size without them. When several copies are as large, because a copy never enlarges its image, the
 * one of the largest size declared : the thumbnail of a grid is never it.
 *
 * A catalogue of one size has no such copy : its only copy is the thumbnail too.
 *
 * ```php
 * mediaReadSize( $posters , $image )?->name ; // 'large'
 * mediaReadSize( $posters , $icon  )?->name ; // 'large' : 'medium' and 'large' are both 500 × 400
 * mediaReadSize( $badges  , $image ) ;        // null : 'thumb' is its only size
 * ```
 *
 * @param Catalogue $catalogue The catalogue of the image.
 * @param object    $media     The image, with its `width` and its `height`.
 *
 * @return MediaSize|null Null for a catalogue of one size, or without sizes.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaReadSize( Catalogue $catalogue , object $media ) :?MediaSize
{
    if ( count( $catalogue->sizes ) < 2 )
    {
        return null ;
    }

    $width   = $media->{ Schema::WIDTH  } ?? null ;
    $height  = $media->{ Schema::HEIGHT } ?? null ;
    $known   = is_int( $width ) && is_int( $height ) && $width > 0 && $height > 0 ;
    $largest = null ;
    $most    = 0 ;

    foreach ( $catalogue->sizes as $size )
    {
        $area = $known ? array_product( $size->dimensions( $width , $height ) ) : $size->width ;

        if ( $area > $most || ( $area === $most && $largest !== null && $size->width >= $largest->width ) )
        {
            $largest = $size ;
            $most    = $area ;
        }
    }

    return $largest ;
}
