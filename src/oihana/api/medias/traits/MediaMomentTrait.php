<?php

namespace oihana\api\medias\traits ;

use DateTimeImmutable ;
use DateTimeZone ;

use oihana\core\date\Timezone ;

use function oihana\core\date\now ;
use function oihana\core\date\parseDateTime ;

/**
 * The current date of what ends in the media library — a share, a share link —, read on a clock a test may set. A date
 * is read with {@see parseDateTime()} and written with `formatDate()`, of `oihana/php-core`.
 *
 * The class that uses it holds a clock (`$clock`), a function that returns the current date, or null.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\traits
 */
trait MediaMomentTrait
{
    /**
     * Returns the current date : the one of the clock, or of the system without a clock.
     *
     * @return DateTimeImmutable
     */
    private function moment() :DateTimeImmutable
    {
        return parseDateTime( $this->clock !== null ? ( $this->clock )() : now() ) ?? new DateTimeImmutable( 'now' , new DateTimeZone( Timezone::UTC ) ) ;
    }
}
