<?php

namespace oihana\api\helpers\http ;

use oihana\enums\Char ;
use oihana\enums\Output ;

use Psr\Http\Message\ResponseInterface ;

/**
 * Reads the `reason` of a refusal in the body of a response.
 *
 * Every refusal of the API carries its machine code in the `reason` field of its JSON body
 * (`{"status":403,"reason":"service_ip_not_allowed",…}`). The body is read up to `$length`
 * bytes : a body cut there is not JSON any more, and gives no reason.
 *
 * ```php
 * responseReason( $refusal , 8192 ) ; // 'limit_out_of_range'
 * responseReason( $success , 8192 ) ; // null
 * ```
 *
 * @param ResponseInterface $response The response.
 * @param int               $length   The largest number of bytes read.
 *
 * @return string|null The reason, or `null` when the body carries none.
 *
 * @package oihana\api\helpers\http
 * @author  Marc Alcaraz
 */
function responseReason( ResponseInterface $response , int $length ) :?string
{
    $head = readResponseHead( $response , $length ) ;

    if( $head === null )
    {
        return null ;
    }

    $body   = json_decode( $head , true ) ;
    $reason = is_array( $body ) ? ( $body[ Output::REASON ] ?? null ) : null ;

    return is_string( $reason ) && $reason !== Char::EMPTY ? $reason : null ;
}
