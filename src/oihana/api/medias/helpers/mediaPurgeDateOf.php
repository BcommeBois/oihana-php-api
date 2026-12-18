<?php

namespace oihana\api\medias\helpers ;

use DateInvalidTimeZoneException ;
use DateMalformedStringException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaProp ;

/**
 * Returns the day a media of the trash will be purged, as it was written when it went to the trash : its
 * `purgeDate`. A media thrown away before the day was written has none ; its day is then reckoned as it was before —
 * the day it went to the trash, plus the days its catalogue keeps it today ({@see mediaPurgeDate()}).
 *
 * The day written never moves : changing how long a catalogue keeps its media changes the media thrown away after,
 * never those already in its trash.
 *
 * ```php
 * mediaPurgeDateOf( (object) [ 'trashed' => '2027-03-02T09:00:00Z' , 'purgeDate' => '2027-04-01T09:00:00Z' ] , $sevenDays ) ;
 * // 2027-04-01T09:00:00Z : the day written
 *
 * mediaPurgeDateOf( (object) [ 'trashed' => '2027-03-02T09:00:00Z' ] , $sevenDays ) ;
 * // 2027-03-09T09:00:00Z : reckoned, none was written
 * ```
 *
 * @param object         $media     The record : its `trashed`, and its `purgeDate` when it was written.
 * @param Catalogue|null $catalogue Its catalogue, to reckon the day when none was written ; null when it is not declared.
 *
 * @return string|null Null when the media is not in the trash, or when no day is written and none can be reckoned.
 *
 * @throws DateInvalidTimeZoneException
 * @throws DateMalformedStringException
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaPurgeDateOf( object $media , ?Catalogue $catalogue ) :?string
{
    $trashed = $media->{ MediaProp::TRASHED } ?? null ;

    if ( !is_string( $trashed ) || $trashed === '' )
    {
        return null ;
    }

    $written = $media->{ MediaProp::PURGE_DATE } ?? null ;

    if ( is_string( $written ) && $written !== '' )
    {
        return $written ;
    }

    return $catalogue === null ? null : mediaPurgeDate( $trashed , $catalogue->trashDays ) ;
}
