<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaPicture ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

/**
 * Adds to media records their copies, `thumbnail` ({@see mediaThumbnail()}) : for a hosted image of a catalogue that
 * makes copies, read with its address, its dimensions and the hash of its original (the version of each copy). A media
 * that is not an image, or that is one of another site, gets those of the picture kept with it, when it has one
 * ({@see mediaPicture()}). Nothing is read on the disk ; anything else is left as it is.
 *
 * A video whose file is kept here gets its subtitles too, `subtitles` ({@see mediaSubtitles()}), read at its address, whether
 * its catalogue makes copies or not ; without subtitles, the field is left out.
 *
 * `companions`, the files kept with a media, is taken out of every record : it tells the copies, and is not served. So is
 * the `contentUrl` of a media of another site : its copies are read there, and it has no file.
 *
 * With `$publicUrl` — the absolute address of the route that reads a file without a token —, a media read without a
 * token by its publication ({@see mediaIsPublic()}) gets the public addresses : its copies are read at
 * `<publicUrl>/<key>?size=…&v=…`, its subtitles at `<publicUrl>/<key>?subtitle=…&v=…`, and so is its file, `contentUrl`,
 * when no copy stands for it (a document, a drawing, a video). The original of an image that has copies keeps its address
 * with a token : the public route serves its copies only.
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

    $nature = $media[ MediaProp::NATURE ] ?? null ;

    foreach ( $nature === MediaNature::EMBEDDED ? [ MediaProp::COMPANIONS , Schema::CONTENT_URL ] : [ MediaProp::COMPANIONS ] as $hidden )
    {
        if ( is_array( $result ) )
        {
            unset( $result[ $hidden ] ) ;
        }
        else
        {
            unset( $result->{ $hidden } ) ;
        }
    }

    if ( $nature !== MediaNature::HOSTED && $nature !== MediaNature::EMBEDDED )
    {
        return ;
    }

    $catalogue  = $media[ MediaProp::CATALOGUE    ] ?? null ;
    $key        = $media[ Schema::_KEY            ] ?? null ;
    $mimeType   = $media[ Schema::ENCODING_FORMAT ] ?? null ;
    $contentUrl = $media[ Schema::CONTENT_URL     ] ?? null ;
    $sha256     = $media[ Schema::SHA256          ] ?? null ;
    $rules      = is_string( $catalogue ) ? $catalogues->get( $catalogue ) : null ;
    $copies     = $rules?->hasCopies() === true ;

    // An image shows itself, its hash known or not ; any other media, by the picture kept with it.
    $image   = is_string( $mimeType ) && mediaHasPixels( $mimeType ) ;
    $width   = $media[ Schema::WIDTH  ] ?? null ;
    $height  = $media[ Schema::HEIGHT ] ?? null ;
    $picture = $image
             ? new MediaPicture( is_string( $sha256 ) ? $sha256 : Char::EMPTY , $mimeType , is_int( $width ) ? $width : null , is_int( $height ) ? $height : null )
             : mediaPicture( (object) $media ) ;

    $public = $publicUrl !== null && is_string( $key ) && $key !== Char::EMPTY && mediaIsPublic( $rules , $media )
            ? $publicUrl . Char::SLASH . rawurlencode( $key )
            : null ;

    $fields = [] ;

    if ( $public !== null && !( $copies && $image ) )
    {
        $fields[ Schema::CONTENT_URL ] = $public ;
    }

    if ( $rules !== null && $copies && is_string( $contentUrl ) && $picture?->width > 0 && $picture->height > 0 )
    {
        $fields[ Schema::THUMBNAIL ] = mediaThumbnail( $rules , $public ?? $contentUrl , $picture->width , $picture->height , $picture->sha256 ) ;
    }

    $subtitles = $nature === MediaNature::HOSTED && is_string( $contentUrl ) ? mediaSubtitles( (object) $media , $public ?? $contentUrl ) : [] ;

    if ( $subtitles !== [] )
    {
        $fields[ MediaProp::SUBTITLES ] = $subtitles ;
    }

    foreach ( $fields as $field => $value )
    {
        if ( is_array( $result ) )
        {
            $result[ $field ] = $value ;
        }
        else
        {
            $result->{ $field } = $value ;
        }
    }
}
