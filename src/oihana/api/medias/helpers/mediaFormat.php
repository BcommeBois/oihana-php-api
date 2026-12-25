<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaFamily ;
use oihana\api\medias\MediaTypes ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\AudioObject ;
use xyz\oihana\schema\medias\VideoObject ;

/**
 * Returns the type of a media, as a rule compares it : the one of its file — or, for a media of another site, that has no
 * file here, the wildcard of its kind ({@see MediaTypes::WILDCARDS}), told by its `additionalType`.
 *
 * A rule that takes every video so takes a video of another site, and a rule that takes MP4 only does not.
 *
 * ```php
 * mediaFormat( $film  ) ; // 'video/mp4' : the type of its file
 * mediaFormat( $video ) ; // 'video/*'   : a video of YouTube
 * mediaFormat( $track ) ; // 'audio/*'   : a sound of SoundCloud
 * ```
 *
 * @param object $media The record of the media : its `encodingFormat` and its `additionalType`.
 *
 * @return string Empty when nothing tells it.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaFormat( object $media ) :string
{
    $format = $media->{ Schema::ENCODING_FORMAT } ?? null ;

    if ( is_string( $format ) && $format !== Char::EMPTY )
    {
        return $format ;
    }

    $family = match ( $media->{ Schema::ADDITIONAL_TYPE } ?? null )
    {
        AudioObject::getSchemaType() => MediaFamily::AUDIO ,
        VideoObject::getSchemaType() => MediaFamily::VIDEO ,
        default                      => null ,
    } ;

    return (string) array_search( $family , MediaTypes::WILDCARDS , true ) ;
}
