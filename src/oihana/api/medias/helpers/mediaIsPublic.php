<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\enums\Char ;
use org\schema\constants\Schema ;

/**
 * Whether a media is read without a token by its publication : its catalogue is public, the media is published
 * (`datePublished`), its file is kept by the API (`hosted`), and it is out of the trash and of any closed folder.
 *
 * ```php
 * mediaIsPublic( $posters , $media ) ; // true : a published poster, out of the trash
 * mediaIsPublic( $drafts  , $media ) ; // false : the catalogue is not public
 * ```
 *
 * A signed link opens a media that is not public ; this rule is the other way, and the only one that changes the
 * address a record gives (`contentUrl`).
 *
 * @param Catalogue|null                     $catalogue The catalogue of the media ; null when it is no longer declared.
 * @param array<array-key,mixed>|object|null $media     The record : an object or an array.
 *
 * @return bool
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaIsPublic( ?Catalogue $catalogue , array|object|null $media ) :bool
{
    if ( $catalogue === null || !$catalogue->public || $media === null )
    {
        return false ;
    }

    $media     = is_object( $media ) ? get_object_vars( $media ) : $media ;
    $published = $media[ Schema::DATE_PUBLISHED ] ?? null ;

    return ( $media[ MediaProp::NATURE ] ?? null ) === MediaNature::HOSTED
        && ( $media[ MediaProp::CATALOGUE ] ?? null ) === $catalogue->key
        && is_string( $published ) && $published !== Char::EMPTY
        && ( $media[ MediaProp::CLOSED_IN ] ?? null ) === null
        && ( $media[ MediaProp::TRASHED ] ?? null ) === null ;
}
