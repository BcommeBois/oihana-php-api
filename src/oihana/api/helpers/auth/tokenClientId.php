<?php

namespace oihana\api\helpers\auth ;

use oihana\enums\jwt\JwtClaim ;

/**
 * Returns the application a token was given to : its `client_id`, or its `azp` when it has none.
 *
 * Both name the same thing, and which one a token holds depends on the identity provider. For the token of a machine, it is the
 * account of the machine, not an application.
 *
 * @param object|null $claims The claims of the token, once it was verified ; `null` when there is no token.
 *
 * @return string|null The application, or `null` when nothing tells it.
 *
 * @example
 * ```php
 * tokenClientId( (object) [ 'client_id' => '300' , 'azp' => '301' ] ) ; // '300'
 * tokenClientId( (object) [ 'azp' => '301' ] ) ;                        // '301'
 * tokenClientId( null ) ;                                               // null
 * ```
 *
 * @package oihana\api\helpers\auth
 * @author  Marc Alcaraz
 */
function tokenClientId( ?object $claims ) :?string
{
    foreach( [ JwtClaim::CLIENT_ID , JwtClaim::AZP ] as $claim )
    {
        $clientId = $claims->{ $claim } ?? null ;

        if( is_string( $clientId ) && $clientId !== '' )
        {
            return $clientId ;
        }
    }

    return null ;
}
