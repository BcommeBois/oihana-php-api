<?php

namespace oihana\api\medias\helpers ;

use stdClass ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;

use org\schema\constants\Schema ;

/**
 * Adds to media records their copies, `thumbnail` ({@see mediaThumbnail()}) : for a hosted image of a catalogue that
 * makes copies, read with its address and its dimensions. Nothing is read on the disk ; anything else is left as it is.
 *
 * ```php
 * mediaThumbnails( $catalogues , $media ) ;  // one record
 * mediaThumbnails( $catalogues , $medias ) ; // a list of records
 * ```
 *
 * @param Catalogues $catalogues The register of the catalogues.
 * @param mixed      $result     A record, a list of records, or anything else, left as it is.
 *
 * @return void
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaThumbnails( Catalogues $catalogues , mixed $result ) :void
{
    foreach ( is_array( $result ) ? $result : [ $result ] as $media )
    {
        if ( !$media instanceof stdClass || ( $media->{ MediaProp::NATURE } ?? null ) !== MediaNature::HOSTED )
        {
            continue ;
        }

        $catalogue  = $media->{ MediaProp::CATALOGUE    } ?? null ;
        $mimeType   = $media->{ Schema::ENCODING_FORMAT } ?? null ;
        $contentUrl = $media->{ Schema::CONTENT_URL     } ?? null ;
        $width      = $media->{ Schema::WIDTH           } ?? null ;
        $height     = $media->{ Schema::HEIGHT          } ?? null ;
        $rules      = is_string( $catalogue ) ? $catalogues->get( $catalogue ) : null ;

        if
        (
            $rules === null || !$rules->hasCopies()
            || !is_string( $mimeType ) || !mediaHasPixels( $mimeType )
            || !is_string( $contentUrl )
            || !is_int( $width ) || !is_int( $height ) || $width <= 0 || $height <= 0
        )
        {
            continue ;
        }

        $media->{ Schema::THUMBNAIL } = mediaThumbnail( $rules , $contentUrl , $width , $height ) ;
    }
}
