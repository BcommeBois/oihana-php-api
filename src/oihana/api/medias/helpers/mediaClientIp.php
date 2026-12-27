<?php

namespace oihana\api\medias\helpers ;

use oihana\enums\http\RequestAttribute ;

use Psr\Http\Message\ServerRequestInterface as Request ;

/**
 * The IP address of who calls, as the application resolved it.
 *
 * Read from the attribute {@see RequestAttribute::CLIENT_IP} of the request, never from its headers : only the application
 * knows which proxies to trust.
 *
 * @param Request|null $request The request.
 *
 * @return string|null Null when the application did not resolve it.
 *
 * @example
 * ```php
 * mediaClientIp( $request->withAttribute( RequestAttribute::CLIENT_IP , '192.0.2.8' ) ) ; // '192.0.2.8'
 * mediaClientIp( $request ) ;                                                             // null
 * ```
 *
 * @package oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
function mediaClientIp( ?Request $request ) :?string
{
    $ip = $request?->getAttribute( RequestAttribute::CLIENT_IP ) ;

    return is_string( $ip ) && $ip !== '' ? $ip : null ;
}
