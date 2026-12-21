<?php

namespace oihana\api\medias\traits ;

use DateMalformedStringException ;
use DateTimeImmutable ;
use DateTimeZone ;

use oihana\core\date\DateFormat ;
use oihana\core\date\Timezone ;
use oihana\enums\Char ;

use function oihana\core\date\now ;

/**
 * The dates of what ends in the media library — a share, a share link — : the current one, those read, those written.
 * The class that uses it holds a clock (`$clock`), a function that returns the current date, or null.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\traits
 */
trait MediaMomentTrait
{
    /**
     * Returns the current date.
     *
     * @return DateTimeImmutable
     */
    private function moment() :DateTimeImmutable
    {
        return self::momentOf( $this->clock !== null ? ( $this->clock )() : now() ) ?? new DateTimeImmutable( 'now' , new DateTimeZone( Timezone::UTC ) ) ;
    }

    /**
     * Reads a date.
     *
     * @param string|null $date The date.
     *
     * @return DateTimeImmutable|null Null when there is none, or it cannot be read.
     */
    private static function momentOf( ?string $date ) :?DateTimeImmutable
    {
        if ( $date === null || trim( $date ) === Char::EMPTY )
        {
            return null ;
        }

        try
        {
            return new DateTimeImmutable( $date , new DateTimeZone( Timezone::UTC ) ) ;
        }
        catch ( DateMalformedStringException )
        {
            return null ;
        }
    }

    /**
     * Writes a date in UTC, to the second.
     *
     * @param DateTimeImmutable $moment The date.
     *
     * @return string
     */
    private static function zulu( DateTimeImmutable $moment ) :string
    {
        return $moment->setTimezone( new DateTimeZone( Timezone::UTC ) )->format( DateFormat::ZULU ) ;
    }
}
