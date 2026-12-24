<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaPublication ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

/**
 * Tells what the publication of a media gives now, one of {@see MediaPublication} : `public` when it is read without a
 * token ({@see mediaIsPublic()}), `paused` when it is published and not read that way, `none` when it is not published.
 *
 * ```php
 * mediaPublication( $posters , [ 'datePublished' => '2026-01-02T10:00:00Z' , 'expires' => '2026-06-30T21:59:59Z' , … ] ) ; // 'paused' : its rights ended
 * mediaPublication( $posters , [ 'datePublished' => null ] ) ;                                                           // 'none'
 * ```
 *
 * 🚨 {@see mediaPublicationExpression()} writes the same rule in AQL, for a filter and a count : the two change together.
 *
 * @param Catalogue|null                     $catalogue The catalogue of the media ; null when it is no longer declared.
 * @param array<array-key,mixed>|object|null $media     The record : an object or an array.
 * @param int|null                           $now       The current Unix time ; `time()` when null.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaPublication( ?Catalogue $catalogue , array|object|null $media , ?int $now = null ) :string
{
    $fields    = is_object( $media ) ? get_object_vars( $media ) : ( $media ?? [] ) ;
    $published = $fields[ Schema::DATE_PUBLISHED ] ?? null ;

    if ( !is_string( $published ) || $published === Char::EMPTY )
    {
        return MediaPublication::NONE ;
    }

    return mediaIsPublic( $catalogue , $fields , $now ) ? MediaPublication::PUBLIC : MediaPublication::PAUSED ;
}
