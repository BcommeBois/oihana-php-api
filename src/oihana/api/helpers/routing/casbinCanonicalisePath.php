<?php

declare( strict_types = 1 );

namespace oihana\api\helpers\routing ;

/**
 * Pure helper that rewrites a resolved request path into its Casbin
 * canonical form using a `name => value` map of route arguments.
 *
 * 🚨 It only knows the values : one that is equal to a word of the route, or to another value, is replaced at both places.
 * `/legal/retire/retire` becomes `/legal/:id/:id`. {@see casbinRoutePattern()} reads the pattern of the route instead, and only comes
 * here when this pattern does not match the path.
 *
 * @param string                $path Resolved request path, e.g. `/policies/75459030`.
 * @param array<string, string> $args Slim route arguments, e.g. `['id' => '75459030']`.
 *
 * @return string Canonical path, e.g. `/policies/:id`.
 */
function casbinCanonicalisePath( string $path , array $args ) :string
{
    if( $args === [] )
    {
        return $path ;
    }

    $segments = explode( '/' , $path ) ;

    foreach( $segments as &$segment )
    {
        foreach( $args as $name => $value )
        {
            // The two sides do not arrive in the same shape : the PSR-7 path is
            // percent-encoded, while Slim hands back its arguments decoded. They
            // must be compared on the same footing, else any value carrying an
            // encoded character — a colon, a space, an accent — is never
            // substituted, and the request can no longer match the very
            // permission that guards it (a silent 403).
            if( $segment !== '' && rawurldecode( $segment ) === $value )
            {
                $segment = ':' . $name ;
                break ;
            }
        }
    }
    unset( $segment ) ;

    return implode( '/' , $segments ) ;
}
