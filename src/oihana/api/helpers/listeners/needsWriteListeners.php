<?php

namespace oihana\api\helpers\listeners ;

use oihana\enums\http\HttpMethod ;

use function oihana\api\helpers\routing\matchRequestPattern ;

/**
 * Tells whether a request needs the write listeners wired before it runs.
 *
 * The services of `definitions/eagers.php` only exist to connect listeners on
 * writes : an authorization edge added or removed, a role given or taken, a
 * vertex deleted. Building them costs some fifteen models on every request —
 * and a read, a summary, a list, a facet, fires none of those signals.
 *
 * Two kinds of requests may write, and get the listeners :
 *
 * 1. a request whose method is not safe — anything but `GET`, `HEAD`, `OPTIONS` ;
 * 2. a request on a passthrough route of `[auth].passthrough`, whatever its
 *    method : the few `GET` routes that write — `/callback` creating the session,
 *    `/logout` revoking it, the invitation validation, the email confirmation —
 *    are all passthrough routes, and keep exactly the start-up they had.
 *
 * Matching follows the authentication middleware, pattern by pattern
 * ({@see matchRequestPattern()}).
 *
 * @param string                  $method      The HTTP method.
 * @param string                  $path        The request path, without its query string.
 * @param array<array-key, mixed> $passthrough The `[auth].passthrough` patterns.
 *
 * @return bool
 *
 * @example
 * ```php
 * needsWriteListeners( 'POST' , '/roles'    , [ '/login' ] ) ; // true  — a write
 * needsWriteListeners( 'GET'  , '/me'       , [ '/login' ] ) ; // false — a read
 * needsWriteListeners( 'GET'  , '/callback' , [ '/callback' ] ) ; // true — a passthrough route
 * ```
 *
 * @package oihana\api\helpers\listeners
 * @author  Marc Alcaraz
 */
function needsWriteListeners( string $method , string $path , array $passthrough ) :bool
{
    if ( !in_array( strtoupper( $method ) , [ HttpMethod::GET , HttpMethod::HEAD , HttpMethod::OPTIONS ] , true ) )
    {
        return true ;
    }

    return array_any( $passthrough , fn( mixed $route ) :bool => is_string( $route ) && $route !== '' && matchRequestPattern( $route , $method , $path ) ) ;
}
