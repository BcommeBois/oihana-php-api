<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaProperty ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaUnadmittedReason ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

/**
 * Returns the reasons why a property does not take a media, by its own rules and by those of the catalogue of the media :
 * the rules {@see \oihana\api\medias\MediaAttacher} asks before it links one.
 *
 * ```php
 * mediaUnadmittedReasons( $photos , $record , $catalogues ) ; // [ 'maxBytes' , 'mimeType' ]
 * ```
 *
 * How many media the property holds is not asked : one media does not tell it.
 *
 * @param MediaProperty   $property   The property.
 * @param object          $media      The record of the media, with the fields of {@see \oihana\api\medias\MediaAttacher::MEDIA_FIELDS}.
 * @param Catalogues|null $catalogues The register of the catalogues ; null leaves the media to the rules of the property.
 *
 * @return list<string> Each one of {@see MediaUnadmittedReason}, in the order of the alphabet ; empty when the media is taken.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaUnadmittedReasons( MediaProperty $property , object $media , ?Catalogues $catalogues = null ) :array
{
    $catalogue = $media->{ MediaProp::CATALOGUE } ?? null ;
    $catalogue = is_string( $catalogue ) ? $catalogue : Char::EMPTY ;
    $number    = static fn( mixed $value ) :?int => is_int( $value ) || is_float( $value ) ? (int) $value : null ;

    $reasons = $property->reasons
    (
        $catalogue ,
        mediaFormat( $media ) ,
        $number( $media->{ Schema::CONTENT_SIZE } ?? null ) ,
        $number( $media->{ Schema::WIDTH        } ?? null ) ,
        $number( $media->{ Schema::HEIGHT       } ?? null )
    ) ;

    if ( $catalogues?->get( $catalogue )?->takes( $media ) === false )
    {
        $reasons[] = MediaUnadmittedReason::MIME_TYPE ;
    }

    $reasons = array_values( array_unique( $reasons ) ) ;

    sort( $reasons ) ;

    return $reasons ;
}
