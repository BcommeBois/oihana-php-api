<?php

namespace oihana\api\helpers\http ;

use oihana\api\middlewares\MaxBodySize ;
use oihana\enums\Char ;

use function oihana\api\helpers\routing\matchPathPattern ;

/**
 * Returns the largest body, in bytes, a request to a path may carry.
 *
 * Each route gives a path and a ceiling : it covers that path and every path under it
 * (`/uploads` covers `/uploads` and `/uploads/42`, never `/uploadsX`). When several routes cover
 * the path, the most precise one — the longest path — wins. A path no route covers gets the
 * default ceiling. In the path of a route, `:name` stands for one segment
 * ({@see matchPathPattern()}) : `/boxes/:id/files` covers `/boxes/42/files`, never `/boxes/42`.
 *
 * A route that is badly written is ignored, so that a mistake in a configuration can never open
 * a path wider than intended : a route that is not an array, a path that is not a string or does
 * not start with `/`, a ceiling that is not a positive integer.
 *
 * ```php
 * $routes =
 * [
 *     [ MaxBodySize::PATH => '/uploads'        , MaxBodySize::MAX_BYTES => 20971520 ] ,
 *     [ MaxBodySize::PATH => '/uploads/avatars' , MaxBodySize::MAX_BYTES => 1048576  ] ,
 * ] ;
 *
 * maxBodyBytesFor( '/uploads/42'         , $routes , 2097152 ) ; // 20971520
 * maxBodyBytesFor( '/uploads/avatars/7'  , $routes , 2097152 ) ; // 1048576
 * maxBodyBytesFor( '/orders'             , $routes , 2097152 ) ; // 2097152
 *
 * $routes = [ [ MaxBodySize::PATH => '/boxes/:id/files' , MaxBodySize::MAX_BYTES => 20971520 ] ] ;
 *
 * maxBodyBytesFor( '/boxes/42/files' , $routes , 2097152 ) ; // 20971520
 * maxBodyBytesFor( '/boxes/42/open'  , $routes , 2097152 ) ; // 2097152
 * ```
 *
 * @param string      $path    The path of the request, as the URI gives it.
 * @param array<mixed> $routes The routes, each an array with {@see MaxBodySize::PATH} and {@see MaxBodySize::MAX_BYTES}.
 * @param int         $default The ceiling of a path no route covers.
 *
 * @return int The ceiling of the path, in bytes.
 *
 * @package oihana\api\helpers\http
 * @author  Marc Alcaraz
 */
function maxBodyBytesFor( string $path , array $routes , int $default ) :int
{
    $ceiling = $default ;
    $longest = -1 ;

    foreach( $routes as $route )
    {
        if( !is_array( $route ) )
        {
            continue ;
        }

        $prefix   = $route[ MaxBodySize::PATH      ] ?? null ;
        $maxBytes = $route[ MaxBodySize::MAX_BYTES ] ?? null ;

        if( !is_string( $prefix ) || !str_starts_with( $prefix , Char::SLASH ) || !is_int( $maxBytes ) || $maxBytes <= 0 )
        {
            continue ;
        }

        $prefix = rtrim( $prefix , Char::SLASH ) ;

        $covers = str_contains( $prefix , Char::COLON )
                ? matchPathPattern( $prefix , $path ) || matchPathPattern( $prefix . Char::SLASH . Char::ASTERISK . Char::ASTERISK , $path )
                : $path === $prefix || str_starts_with( $path , $prefix . Char::SLASH ) ;

        if( !$covers )
        {
            continue ;
        }

        if( strlen( $prefix ) > $longest )
        {
            $longest = strlen( $prefix ) ;
            $ceiling = $maxBytes ;
        }
    }

    return $ceiling ;
}
