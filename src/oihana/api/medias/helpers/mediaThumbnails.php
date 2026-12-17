<?php

namespace oihana\api\medias\helpers ;

use stdClass ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;

use org\schema\constants\Schema ;

/**
 * Adds to media records their copies, `thumbnail` ({@see mediaThumbnail()}) : for a hosted image of a catalogue that
 * makes copies, read with its address, its dimensions and the hash of its original (the version of each copy). Nothing
 * is read on the disk ; anything else is left as it is.
 *
 * A record is an object, or an array with keys — as a relation of a model gives its media ; a list is an array without
 * keys. The result is taken by reference, so that a record given as an array gets its copies too.
 *
 * ```php
 * mediaThumbnails( $catalogues , $media ) ;  // one record, an object or an array
 * mediaThumbnails( $catalogues , $medias ) ; // a list of records
 * ```
 *
 * @param Catalogues $catalogues The register of the catalogues.
 * @param mixed      $result     A record, a list of records, or anything else, left as it is (by reference).
 *
 * @return void
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaThumbnails( Catalogues $catalogues , mixed &$result ) :void
{
    if ( is_array( $result ) && array_is_list( $result ) )
    {
        foreach ( $result as &$media )
        {
            mediaThumbnails( $catalogues , $media ) ;
        }

        unset( $media ) ;

        return ;
    }

    if ( !is_array( $result ) && !$result instanceof stdClass )
    {
        return ;
    }

    $media = (array) $result ;

    if ( ( $media[ MediaProp::NATURE ] ?? null ) !== MediaNature::HOSTED )
    {
        return ;
    }

    $catalogue  = $media[ MediaProp::CATALOGUE    ] ?? null ;
    $mimeType   = $media[ Schema::ENCODING_FORMAT ] ?? null ;
    $contentUrl = $media[ Schema::CONTENT_URL     ] ?? null ;
    $width      = $media[ Schema::WIDTH           ] ?? null ;
    $height     = $media[ Schema::HEIGHT          ] ?? null ;
    $sha256     = $media[ Schema::SHA256          ] ?? null ;
    $rules      = is_string( $catalogue ) ? $catalogues->get( $catalogue ) : null ;

    if
    (
        $rules === null || !$rules->hasCopies()
        || !is_string( $mimeType ) || !mediaHasPixels( $mimeType )
        || !is_string( $contentUrl )
        || !is_int( $width ) || !is_int( $height ) || $width <= 0 || $height <= 0
    )
    {
        return ;
    }

    $thumbnail = mediaThumbnail( $rules , $contentUrl , $width , $height , is_string( $sha256 ) ? $sha256 : null ) ;

    if ( is_array( $result ) )
    {
        $result[ Schema::THUMBNAIL ] = $thumbnail ;
    }
    else
    {
        $result->{ Schema::THUMBNAIL } = $thumbnail ;
    }
}
