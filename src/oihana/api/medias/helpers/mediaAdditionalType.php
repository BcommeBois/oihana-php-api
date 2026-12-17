<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;

use org\schema\creativeWork\MediaObject ;
use org\schema\creativeWork\medias\AudioObject ;
use org\schema\creativeWork\medias\ImageObject ;
use org\schema\creativeWork\medias\VideoObject ;

/**
 * Returns the schema.org type of a media, told by the type of its content.
 *
 * The type given is the one read in the content of the file — never its name, never what a client declares —, so
 * a record cannot call a PDF an image.
 *
 * ```php
 * echo mediaAdditionalType( 'image/png'       ) ; // https://schema.org/ImageObject
 * echo mediaAdditionalType( 'video/mp4'       ) ; // https://schema.org/VideoObject
 * echo mediaAdditionalType( 'audio/mpeg'      ) ; // https://schema.org/AudioObject
 * echo mediaAdditionalType( 'application/pdf' ) ; // https://schema.org/MediaObject
 * ```
 *
 * @param string $mimeType The MIME type of the content, normalized.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaAdditionalType( string $mimeType ) :string
{
    return match ( true )
    {
        str_starts_with( $mimeType , Catalogue::AUDIO_FAMILY ) => AudioObject::getSchemaType() ,
        str_starts_with( $mimeType , Catalogue::IMAGE_FAMILY ) => ImageObject::getSchemaType() ,
        str_starts_with( $mimeType , Catalogue::VIDEO_FAMILY ) => VideoObject::getSchemaType() ,
        default                                                => MediaObject::getSchemaType() ,
    } ;
}
