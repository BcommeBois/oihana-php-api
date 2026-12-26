<?php

namespace oihana\api\helpers\routing ;

/**
 * Matches a request against a pattern that may name its method : `GET /shops/:id` covers the reading of a shop, not its
 * change ; `/shops/:id` covers every method.
 *
 * The path is matched by {@see matchPathPattern()}.
 *
 * 🔑 The method is the one named, and no other : `GET` does not cover `HEAD`.
 *
 * @param string $pattern The pattern, as a list of the configuration writes it.
 * @param string $method  The method of the request.
 * @param string $path    The path of the request, without its query string.
 *
 * @return bool True when the pattern covers the request.
 *
 * @example
 * ```php
 * matchRequestPattern( 'GET /shops/:id' , 'GET'   , '/shops/42' ) ; // true
 * matchRequestPattern( 'GET /shops/:id' , 'PATCH' , '/shops/42' ) ; // false
 * matchRequestPattern( '/shops/:id'     , 'PATCH' , '/shops/42' ) ; // true
 * ```
 *
 * @package oihana\api\helpers\routing
 * @author  Marc Alcaraz
 */
function matchRequestPattern( string $pattern , string $method , string $path ) :bool
{
    [ $only , $route ] = splitMethodPattern( $pattern ) ;

    return ( $only === null || $only === strtoupper( $method ) ) && matchPathPattern( $route , $path ) ;
}
