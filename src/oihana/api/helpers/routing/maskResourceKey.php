<?php

declare( strict_types = 1 );

namespace oihana\api\helpers\routing ;

use oihana\enums\Char ;

/**
 * Hides, in a URL path, the key that follows the name of a resource.
 *
 * The segment that comes right after the name is replaced, whatever it is ; the others stay. A path that does not name the
 * resource, or ends with it, does not change.
 *
 * @param string $path     The path, without its query string.
 * @param string $resource The name of the resource, as a whole segment of the path.
 * @param string $mask     What replaces the key.
 *
 * @return string The path, without the key.
 *
 * @example
 * ```php
 * maskResourceKey( '/me/favorites/users/42' , 'users' )          ; // '/me/favorites/users/*'
 * maskResourceKey( '/orders/42'             , 'users' )          ; // '/orders/42'
 * maskResourceKey( '/users'                 , 'users' )          ; // '/users'
 * maskResourceKey( '/users/42/roles/7'      , 'users' , '{id}' ) ; // '/users/{id}/roles/7'
 * ```
 *
 * @package oihana\api\helpers\routing
 * @author  Marc Alcaraz
 */
function maskResourceKey( string $path , string $resource , string $mask = Char::ASTERISK ) :string
{
    $segments = explode( Char::SLASH , $path ) ;
    $follows  = false ;

    foreach( $segments as $index => $segment )
    {
        if( $segment === Char::EMPTY )
        {
            continue ; // a doubled slash does not part a resource from its key
        }

        if( $follows )
        {
            $segments[ $index ] = $mask ;
        }

        $follows = !$follows && $segment === $resource ;
    }

    return implode( Char::SLASH , $segments ) ;
}
