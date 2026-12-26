<?php

namespace oihana\api\helpers\routing ;

/**
 * Splits a pattern into the method it names and its path : `GET /shops/:id` names one, `/shops/:id` names none and stands for
 * every method.
 *
 * What does not read as a method, a space, then a path is a path as a whole. It then matches no request, for no path of a
 * request holds a space : a pattern written wrong opens nothing.
 *
 * @param string $pattern The pattern, as a list of the configuration writes it.
 *
 * @return array{0: string|null, 1: string} The method, in capitals — null for every method —, then the path.
 *
 * @example
 * ```php
 * splitMethodPattern( '/login' )          ; // [ null  , '/login'     ]
 * splitMethodPattern( 'GET /shops/:id' )  ; // [ 'GET' , '/shops/:id' ]
 * splitMethodPattern( 'get  /shops/:id' ) ; // [ 'GET' , '/shops/:id' ]
 * ```
 *
 * @package oihana\api\helpers\routing
 * @author  Marc Alcaraz
 */
function splitMethodPattern( string $pattern ) :array
{
    return preg_match( '#^([A-Za-z]+)\s+(/.*)$#' , $pattern , $parts ) === 1
         ? [ strtoupper( $parts[ 1 ] ) , $parts[ 2 ] ]
         : [ null , $pattern ] ;
}
