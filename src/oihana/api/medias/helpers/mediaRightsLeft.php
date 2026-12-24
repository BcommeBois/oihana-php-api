<?php

namespace oihana\api\medias\helpers ;

use function oihana\core\date\parseDateTime ;

/**
 * Returns how long the rights of use of a media still last, in seconds, from the end its record gives (`expires`).
 *
 * A date without an offset is read in UTC : `2027-03-31` ends when that day begins. An end that cannot be read counts as
 * passed, so that a mistake closes a media and never leaves it open.
 *
 * ```php
 * mediaRightsLeft( null ) ;                                    // null : the rights have no end
 * mediaRightsLeft( '2027-03-31T21:59:59Z' , 1806530389 ) ;     // 10 : ten seconds left
 * mediaRightsLeft( '2027-03-31T21:59:59Z' , 1806530399 ) ;     // 0 : the rights end at that second
 * ```
 *
 * @param mixed    $expires The end of the rights, as the record holds it : a date, or null or an empty text without an end.
 * @param int|null $now     The current Unix time ; `time()` when null.
 *
 * @return int|null The seconds left, 0 once the rights have ended ; null when they have no end.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaRightsLeft( mixed $expires , ?int $now = null ) :?int
{
    if ( $expires === null || $expires === '' )
    {
        return null ;
    }

    $end = is_string( $expires ) ? parseDateTime( $expires ) : null ;

    return $end === null ? 0 : max( 0 , $end->getTimestamp() - ( $now ?? time() ) ) ;
}
