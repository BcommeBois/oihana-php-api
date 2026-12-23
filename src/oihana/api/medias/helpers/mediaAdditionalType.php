<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\MediaTypes ;
use oihana\api\medias\enums\MediaFamily ;
use oihana\files\enums\FileMimeType ;

use xyz\oihana\schema\medias\ArchiveObject ;
use xyz\oihana\schema\medias\AudioObject ;
use xyz\oihana\schema\medias\DocumentObject ;
use xyz\oihana\schema\medias\ImageObject ;
use xyz\oihana\schema\medias\MediaObject ;
use xyz\oihana\schema\medias\PdfObject ;
use xyz\oihana\schema\medias\VideoObject ;

use function oihana\files\normalizeMimeType ;

/**
 * Returns the type of a media, told by the type of its content : the class that describes it.
 *
 * The type given is the one kept on the record — read in the content of the file, or told by the name of a text
 * ({@see mediaTextType()}) ; never what a client declares —, so a record cannot call a PDF an image. The family comes
 * from the list of the media library ({@see MediaTypes}), the types an instance adds included ; a PDF has its own class,
 * and a type of no family is a `MediaObject`.
 *
 * ```php
 * echo mediaAdditionalType( 'image/png'       , $types ) ; // https://schema.oihana.xyz/ImageObject
 * echo mediaAdditionalType( 'video/mp4'       , $types ) ; // https://schema.oihana.xyz/VideoObject
 * echo mediaAdditionalType( 'audio/mpeg'      , $types ) ; // https://schema.oihana.xyz/AudioObject
 * echo mediaAdditionalType( 'application/pdf' , $types ) ; // https://schema.oihana.xyz/PdfObject
 * echo mediaAdditionalType( 'text/csv'        , $types ) ; // https://schema.oihana.xyz/DocumentObject
 * echo mediaAdditionalType( 'application/zip' , $types ) ; // https://schema.oihana.xyz/ArchiveObject
 * ```
 *
 * @param string     $mimeType The MIME type of the content.
 * @param MediaTypes $types    The types of file of the media library.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaAdditionalType( string $mimeType , MediaTypes $types ) :string
{
    if ( normalizeMimeType( $mimeType ) === FileMimeType::PDF )
    {
        return PdfObject::getSchemaType() ;
    }

    return match ( $types->familyOf( $mimeType ) )
    {
        MediaFamily::ARCHIVE  => ArchiveObject::getSchemaType()  ,
        MediaFamily::AUDIO    => AudioObject::getSchemaType()    ,
        MediaFamily::DOCUMENT => DocumentObject::getSchemaType() ,
        MediaFamily::IMAGE    => ImageObject::getSchemaType()    ,
        MediaFamily::VIDEO    => VideoObject::getSchemaType()    ,
        default               => MediaObject::getSchemaType()    ,
    } ;
}
