<?php

namespace oihana\api\medias\helpers ;

use DateInvalidTimeZoneException ;
use DateMalformedStringException ;

use function oihana\core\date\formatDateTime ;

/**
 * Returns the day a media of the trash will be purged : the day it went to the trash, plus the days its catalogue
 * keeps it — in the format of `now()` (ISO 8601, UTC, with milliseconds).
 *
 * The purge removes it on its first run from that day on.
 *
 * ```php
 * echo mediaPurgeDate( '2027-01-12T09:30:00.000Z' , 30 ) ; // 2027-02-11T09:30:00.000Z
 * ```
 *
 * @param string $trashed   The day the media went to the trash.
 * @param int    $trashDays The days its catalogue keeps it.
 *
 * @return string|null Null when the day it went to the trash cannot be read.
 *
 * @throws DateInvalidTimeZoneException
 * @throws DateMalformedStringException
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaPurgeDate( string $trashed , int $trashDays ) :?string
{
    if ( strtotime( $trashed ) === false )
    {
        return null ;
    }

    return formatDateTime( $trashed . ' +' . $trashDays . ' days' ) ;
}
