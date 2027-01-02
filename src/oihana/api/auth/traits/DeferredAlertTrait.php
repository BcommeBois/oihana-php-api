<?php

namespace oihana\api\auth\traits ;

use Closure ;
use DateTimeImmutable ;
use DateTimeZone ;
use Throwable ;

/**
 * What the alerts about a gesture share : when it was done, the email that waits for the response, and its lines.
 *
 * The class that uses it has `$afterResponse`, an {@see \oihana\api\init\AfterResponse} or `null`, and sets `$clock`. It uses
 * {@see AccountAlertTrait}, for the format of the dates.
 *
 * @package oihana\api\auth\traits
 * @author  Marc Alcaraz
 */
trait DeferredAlertTrait
{
    /**
     * The injected clock, if any.
     *
     * @var callable():DateTimeImmutable|null
     */
    private $clock = null ;

    /**
     * Writes a stored date as the emails do, in the timezone of PHP.
     *
     * @param string $date The date, as it is stored.
     *
     * @return string The date, or the text itself when it cannot be read.
     */
    private function dateText( string $date ) :string
    {
        try
        {
            return new DateTimeImmutable( $date )->setTimezone( new DateTimeZone( date_default_timezone_get() ) )->format( self::DATE_FORMAT ) ;
        }
        catch( Throwable )
        {
            return $date ;
        }
    }

    /**
     * A line of facts, its label padded so that the values are aligned.
     *
     * @param string $label The label.
     * @param string $value The value.
     *
     * @return string The line : `  Par          : Léa Martin`.
     */
    private function fact( string $label , string $value ) :string
    {
        return '  ' . mb_str_pad( $label , self::LABEL_WIDTH ) . ' : ' . $value ;
    }

    /**
     * Runs a task after the response, or at once when nothing keeps it.
     *
     * @param Closure $task The task.
     *
     * @return void
     */
    private function later( Closure $task ) :void
    {
        if( $this->afterResponse === null )
        {
            $task() ;
        }
        else
        {
            $this->afterResponse->defer( $task ) ;
        }
    }

    /**
     * The current date.
     *
     * @return DateTimeImmutable
     */
    private function now() :DateTimeImmutable
    {
        return $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ;
    }
}
