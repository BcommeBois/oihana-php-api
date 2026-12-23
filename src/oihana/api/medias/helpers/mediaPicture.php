<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaPicture ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

/**
 * Returns the image the copies of a media are made from : its own file when it is an image made of pixels, the picture
 * kept with it otherwise ({@see MediaCompanionRole::THUMBNAIL}). Null when the media has none : it has no copy.
 *
 * ```php
 * mediaPicture( $photo )?->sha256 ; // the hash of the photo
 * mediaPicture( $pdf   )?->sha256 ; // the hash of the picture of its first page ; null when none was sent
 * ```
 *
 * 🔑 The copy of an image stands for its file, a picture only shows the media : whoever sends, weighs or archives the
 * file of a media asks {@see mediaHasPixels()}, never this function.
 *
 * @param object $media The record of the media : its hash, its type, its dimensions, its `companions`.
 *
 * @return MediaPicture|null
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaPicture( object $media ) :?MediaPicture
{
    $type = $media->{ Schema::ENCODING_FORMAT } ?? null ;

    if ( is_string( $type ) && mediaHasPixels( $type ) )
    {
        $sha256 = $media->{ Schema::SHA256 } ?? null ;
        $width  = $media->{ Schema::WIDTH  } ?? null ;
        $height = $media->{ Schema::HEIGHT } ?? null ;

        return is_string( $sha256 ) && $sha256 !== Char::EMPTY
             ? new MediaPicture( $sha256 , $type , is_int( $width ) ? $width : null , is_int( $height ) ? $height : null )
             : null ;
    }

    $companion = array_find
    (
        MediaCompanion::of( $media ) ,
        static fn( MediaCompanion $companion ) :bool => $companion->role === MediaCompanionRole::THUMBNAIL && mediaHasPixels( $companion->encodingFormat )
    ) ;

    return $companion === null
         ? null
         : new MediaPicture( $companion->sha256 , $companion->encodingFormat , $companion->width , $companion->height ) ;
}
