<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\enums\Char ;
use org\schema\constants\Schema ;

/**
 * Whether a media is read without a token by its publication : its catalogue is public, the media is published
 * (`datePublished`), its file is kept by the API (`hosted`), it is out of the trash and of any closed folder, and its
 * rights of use have not ended (`expires`, {@see mediaRightsLeft()}).
 *
 * ```php
 * mediaIsPublic( $posters , $media ) ; // true : a published poster, out of the trash
 * mediaIsPublic( $drafts  , $media ) ; // false : the catalogue is not public
 * ```
 *
 * The end of the rights pauses the publication, which is not removed : a later end opens the media again, at the same
 * address.
 *
 * A signed link opens a media that is not public ; this rule is the other way, and the only one that changes the
 * address a record gives (`contentUrl`).
 *
 * @param Catalogue|null                     $catalogue The catalogue of the media ; null when it is no longer declared.
 * @param array<array-key,mixed>|object|null $media     The record : an object or an array.
 * @param int|null                           $now       The current Unix time ; `time()` when null.
 *
 * @return bool
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaIsPublic( ?Catalogue $catalogue , array|object|null $media , ?int $now = null ) :bool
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
        && ( $media[ MediaProp::TRASHED ] ?? null ) === null
        && mediaRightsLeft( $media[ Schema::EXPIRES ] ?? null , $now ) !== 0 ;
}
