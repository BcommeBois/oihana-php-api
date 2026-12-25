<?php

namespace oihana\api\medias\helpers ;

use DateInvalidTimeZoneException ;
use DateMalformedStringException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\enums\MediaProp ;

/**
 * Returns what is written on a media that goes to the trash : when, by whom, and the day it will be purged
 * ({@see mediaPurgeDate()}).
 *
 * ```php
 * $model->update( [ Arango::DOC => mediaTrashFields( now() , 'u42' , $catalogues->get( 'posters' ) ) , Arango::VALUE => '1048576' ] ) ;
 * ```
 *
 * @param string         $date      The date it goes, as `now()` writes it.
 * @param string|null    $account   The key of the user who sends it there ; null for a service, a command or a rule.
 * @param Catalogue|null $catalogue Its catalogue, which says how long its trash keeps a media ; null writes no day of purge.
 *
 * @return array<string, string|null>
 *
 * @throws DateInvalidTimeZoneException
 * @throws DateMalformedStringException
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaTrashFields( string $date , ?string $account , ?Catalogue $catalogue ) :array
{
    return
    [
        MediaProp::TRASHED    => $date ,
        MediaProp::TRASHED_BY => $account ,
        MediaProp::PURGE_DATE => $catalogue === null ? null : mediaPurgeDate( $date , $catalogue->trashDays ) ,
    ] ;
}
