<?php

namespace oihana\api\medias\helpers ;


use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

/**
 * Adds to media records their copies, `thumbnail` ({@see mediaThumbnail()}) : for a hosted image of a catalogue that
 * makes copies, read with its address, its dimensions and the hash of its original (the version of each copy). Nothing
 * is read on the disk ; anything else is left as it is.
 *
 * With `$publicUrl` — the absolute address of the route that reads a file without a token —, a media read without a
 * token by its publication ({@see mediaIsPublic()}) gets the public addresses : its copies are read at
 * `<publicUrl>/<key>?size=…&v=…`, and so is its file, `contentUrl`, when it has no copies (a document, a drawing). The
 * original of an image that has copies keeps its address with a token : the public route serves its copies only.
 *
 * A record is an object, or an array with keys — as a relation of a model gives its media ; a list is an array without
 * keys. The result is taken by reference, so that a record given as an array gets its copies too.
 *
 * ```php
 * mediaThumbnails( $catalogues , $media ) ;                                   // one record, an object or an array
 * mediaThumbnails( $catalogues , $medias ) ;                                  // a list of records
 * mediaThumbnails( $catalogues , $media , 'https://api.example.org/files' ) ; // the public addresses of a published media
 * ```
 *
 * @param Catalogues  $catalogues The register of the catalogues.
 * @param mixed       $result     A record, a list of records, or anything else, left as it is (by reference).
 * @param string|null $publicUrl  The absolute address of the route that reads a file without a token, without its
 *                                trailing slash ; null keeps every address with a token.
 *
 * @return void
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaThumbnails( Catalogues $catalogues , mixed &$result , ?string $publicUrl = null ) :void
{
    if ( is_array( $result ) && array_is_list( $result ) )
    {
        foreach ( $result as &$media )
        {
            mediaThumbnails( $catalogues , $media , $publicUrl ) ;
        }

        unset( $media ) ;

        return ;
    }

    if ( !is_array( $result ) && !is_object( $result ) )
    {
        return ;
    }

    $media = is_object( $result ) ? get_object_vars( $result ) : $result ;

    if ( ( $media[ MediaProp::NATURE ] ?? null ) !== MediaNature::HOSTED )
    {
        return ;
    }

    $catalogue  = $media[ MediaProp::CATALOGUE    ] ?? null ;
    $key        = $media[ Schema::_KEY            ] ?? null ;
    $mimeType   = $media[ Schema::ENCODING_FORMAT ] ?? null ;
    $contentUrl = $media[ Schema::CONTENT_URL     ] ?? null ;
    $width      = $media[ Schema::WIDTH           ] ?? null ;
    $height     = $media[ Schema::HEIGHT          ] ?? null ;
    $sha256     = $media[ Schema::SHA256          ] ?? null ;
    $rules      = is_string( $catalogue ) ? $catalogues->get( $catalogue ) : null ;

    $copies = $rules !== null && $rules->hasCopies() && is_string( $mimeType ) && mediaHasPixels( $mimeType ) ;

    $public = $publicUrl !== null && is_string( $key ) && $key !== Char::EMPTY && mediaIsPublic( $rules , $media )
            ? $publicUrl . Char::SLASH . rawurlencode( $key )
            : null ;

    if ( $public !== null && !$copies )
    {
        if ( is_array( $result ) )
        {
            $result[ Schema::CONTENT_URL ] = $public ;
        }
        else
        {
            $result->{ Schema::CONTENT_URL } = $public ;
        }

        return ;
    }

    if ( $rules === null || !$copies || !is_string( $contentUrl ) || !is_int( $width ) || !is_int( $height ) || $width <= 0 || $height <= 0 )
    {
        return ;
    }

    $thumbnail = mediaThumbnail( $rules , $public ?? $contentUrl , $width , $height , is_string( $sha256 ) ? $sha256 : null ) ;

    if ( is_array( $result ) )
    {
        $result[ Schema::THUMBNAIL ] = $thumbnail ;
    }
    else
    {
        $result->{ Schema::THUMBNAIL } = $thumbnail ;
    }
}
