<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use function oihana\core\date\now ;

/**
 * Returns the fields that publish a media as it enters a catalogue, when the catalogue publishes its files at once
 * (`autoPublish`) ; nothing when it does not, or when the media cannot be published :
 *
 * - its file is not kept by the API : a media of another site has nothing to publish here ;
 * - it lies in a closed folder ;
 * - its rights of use have ended ({@see mediaRightsLeft()}).
 *
 * A media already published keeps its date and who published it.
 *
 * ```php
 * mediaAutoPublication( $icons , $record , '73012' ) ;
 * // [ 'datePublished' => '2027-03-04T09:12:45.120Z' , 'publishedBy' => '73012' ]
 *
 * mediaAutoPublication( $posters , $record , '73012' ) ; // [] : the catalogue does not publish at once
 * ```
 *
 * It does not ask whether the account may publish : the controllers do, before the media enters
 * ({@see \oihana\api\medias\controllers\traits\CatalogueRuleTrait::publishesInto()}).
 *
 * @param Catalogue|null                $catalogue The catalogue the media enters ; null when it is not declared.
 * @param array<array-key,mixed>|object $media     The record, as it enters : an object or an array.
 * @param mixed                         $account   The key of the user who lets it in ; anything else for a service, or from
 *                                                 the console.
 * @param string|null                   $date      The date of the publication ; `now()` when null.
 * @param int|null                      $now       The current Unix time, to read the rights ; `time()` when null.
 *
 * @return array<string, string|null>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaAutoPublication( ?Catalogue $catalogue , array|object $media , mixed $account = null , ?string $date = null , ?int $now = null ) :array
{
    if ( $catalogue?->autoPublish !== true )
    {
        return [] ;
    }

    $media     = is_object( $media ) ? get_object_vars( $media ) : $media ;
    $published = $media[ Schema::DATE_PUBLISHED ] ?? null ;

    if
    (
           ( $media[ MediaProp::NATURE    ] ?? null ) !== MediaNature::HOSTED
        || ( $media[ MediaProp::CLOSED_IN ] ?? null ) !== null
        || ( $published !== null && $published !== Char::EMPTY )
        || mediaRightsLeft( $media[ Schema::EXPIRES ] ?? null , $now ) === 0
    )
    {
        return [] ;
    }

    return
    [
        Schema::DATE_PUBLISHED  => $date ?? now() ,
        MediaProp::PUBLISHED_BY => is_string( $account ) && $account !== Char::EMPTY ? $account : null ,
    ] ;
}
