<?php

namespace oihana\api\helpers\http ;

use Psr\Log\LogLevel ;

/**
 * Gives the level of a log line from the HTTP status of the response it tells of.
 *
 * ```php
 * statusLogLevel( 200 ) ; // 'info'
 * statusLogLevel( 403 ) ; // 'warning'
 * statusLogLevel( 503 ) ; // 'error'
 * ```
 *
 * @param int $status The HTTP status.
 *
 * @return string {@see LogLevel::ERROR} from `500`, {@see LogLevel::WARNING} from `400`, {@see LogLevel::INFO} below.
 *
 * @package oihana\api\helpers\http
 * @author  Marc Alcaraz
 */
function statusLogLevel( int $status ) :string
{
    return match( true )
    {
        $status >= 500 => LogLevel::ERROR   ,
        $status >= 400 => LogLevel::WARNING ,
        default        => LogLevel::INFO    ,
    } ;
}
