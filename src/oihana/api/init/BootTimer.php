<?php

namespace oihana\api\init ;

/**
 * Keeps the milestones of the application boot, so that the response can say
 * what each step cost before the first middleware ran.
 *
 * `api/main.php` calls {@see self::lap()} after each step — autoload, definitions,
 * container, config, session, eagers, routes, middlewares — and the `ResponseTime`
 * middleware turns them into `Server-Timing` metrics, `boot.<step>;dur=…`, beside
 * the `boot` total. The origin is the moment the SAPI received the request
 * (`REQUEST_TIME_FLOAT`), handed to {@see self::durations()}.
 *
 * Static on purpose : the boot happens before any container exists, and a PHP
 * process serves one request at a time.
 *
 * @package oihana\api\init
 * @author  Marc Alcaraz
 */
class BootTimer
{
    /**
     * The timestamps of the milestones, by name, in the order they were laid.
     *
     * @var array<string, float>
     */
    protected static array $laps = [] ;

    /**
     * Turns the milestones into durations, in milliseconds : each milestone minus
     * the previous one, the first one minus the origin.
     *
     * @param float $origin The timestamp the boot started at, typically `REQUEST_TIME_FLOAT`.
     *
     * @return array<string, float> The durations, by milestone name, in the order they were laid.
     */
    public static function durations( float $origin ) :array
    {
        $durations = [] ;
        $previous  = $origin ;

        foreach ( self::$laps as $name => $at )
        {
            $durations[ $name ] = max( 0.0 , ( $at - $previous ) * 1000.0 ) ;
            $previous = $at ;
        }

        return $durations ;
    }

    /**
     * Lays a milestone : the step named has just finished.
     *
     * @param string $name The step name, as it will appear in `Server-Timing`.
     *
     * @return void
     */
    public static function lap( string $name ) :void
    {
        self::$laps[ $name ] = microtime( true ) ;
    }

    /**
     * Returns the raw milestones.
     *
     * @return array<string, float>
     */
    public static function laps() :array
    {
        return self::$laps ;
    }

    /**
     * Forgets every milestone — for the tests, which share one process.
     *
     * @return void
     */
    public static function reset() :void
    {
        self::$laps = [] ;
    }
}
