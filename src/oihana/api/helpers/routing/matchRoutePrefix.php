<?php

namespace oihana\api\helpers\routing ;

use oihana\enums\Char ;

/**
 * Tells whether a declared route starts with a prefix, for the tools that read the routes of the API and leave some aside.
 * The prefix may name a method : `GET /shops` leaves the reading aside, and keeps the change.
 *
 * `/` stands for the root alone, never for every route.
 *
 * @param string $prefix The prefix, with its method or without.
 * @param string $route  The pattern of the route, as Slim holds it.
 * @param string $method The method of the route.
 *
 * @return bool
 *
 * @example
 * ```php
 * matchRoutePrefix( '/login'     , '/login/google'      , 'GET'   ) ; // true
 * matchRoutePrefix( '/'          , '/shops'             , 'GET'   ) ; // false
 * matchRoutePrefix( 'GET /shops' , '/shops/{id:[0-9]+}' , 'GET'   ) ; // true
 * matchRoutePrefix( 'GET /shops' , '/shops/{id:[0-9]+}' , 'PATCH' ) ; // false
 * ```
 *
 * @package oihana\api\helpers\routing
 * @author  Marc Alcaraz
 */
function matchRoutePrefix( string $prefix , string $route , string $method ) :bool
{
    [ $only , $path ] = splitMethodPattern( $prefix ) ;

    if ( $only !== null && $only !== strtoupper( $method ) )
    {
        return false ;
    }

    return $path === Char::SLASH ? $route === Char::SLASH : str_starts_with( $route , $path ) ;
}
