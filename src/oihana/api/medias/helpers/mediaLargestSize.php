<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\MediaSize ;

use org\schema\constants\Schema ;

/**
 * Returns the largest copy of an image : by the dimensions it has, or by the width of the size without them.
 *
 * ```php
 * mediaLargestSize( $posters , $image )?->name ; // 'large'
 * ```
 *
 * @param Catalogue $catalogue The catalogue of the image.
 * @param object    $media     The image, with its `width` and its `height`.
 *
 * @return MediaSize|null Null for a catalogue without sizes.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaLargestSize( Catalogue $catalogue , object $media ) :?MediaSize
{
    $width   = $media->{ Schema::WIDTH  } ?? null ;
    $height  = $media->{ Schema::HEIGHT } ?? null ;
    $known   = is_int( $width ) && is_int( $height ) && $width > 0 && $height > 0 ;
    $largest = null ;
    $most    = 0 ;

    foreach ( $catalogue->sizes as $size )
    {
        $area = $known ? array_product( $size->dimensions( $width , $height ) ) : $size->width ;

        if ( $area > $most )
        {
            $largest = $size ;
            $most    = $area ;
        }
    }

    return $largest ;
}
