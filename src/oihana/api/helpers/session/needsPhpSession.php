<?php

namespace oihana\api\helpers\session ;

use function oihana\api\helpers\routing\matchPathPattern ;

/**
 * Tells whether a request path is one of the routes that use PHP's native session.
 *
 * The native session only serves the login routes : the PKCE dance of `/login`
 * and `/callback`, the `id_token` that `/logout` hands back to the identity
 * provider. The caller passes those routes ; the rule only matches the path
 * against them.
 *
 * 🚨 **No other route opens a session.** Opening one on every request posted a
 * `PHPSESSID` cookie on each answer, created a session file for every anonymous
 * caller and locked that file for the whole request : two calls of the same
 * browser, or of a relay forwarding its cookies, ran one after the other.
 *
 * Matching follows the authentication middleware, pattern by pattern
 * ({@see matchPathPattern()}) : `/login` is exact, `/assets/**` is a subtree.
 *
 * @param string                  $path     The request path, without its query string.
 * @param array<array-key, mixed> $patterns The path patterns of the routes that use the session.
 *
 * @return bool
 *
 * @example
 * ```php
 * needsPhpSession( '/login'    , [ '/login' , '/callback' ] ) ; // true
 * needsPhpSession( '/me'       , [ '/login' , '/callback' ] ) ; // false
 * needsPhpSession( '/callback' , [] ) ;                         // false — nothing declared, nothing opened
 * ```
 *
 * @package oihana\api\helpers\session
 * @author  Marc Alcaraz
 */
function needsPhpSession( string $path , array $patterns ) :bool
{
    return array_any( $patterns , fn( mixed $route ) :bool => is_string( $route ) && $route !== '' && matchPathPattern( $route , $path ) ) ;
}
