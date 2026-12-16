<?php

declare( strict_types = 1 );

namespace oihana\api\helpers\routing ;

use InvalidArgumentException ;

/**
 * Returns the position of the `}` that matches the `{` at
 * `$start`, tracking nested braces (so quantifier braces like
 * `{1,3}` inside a placeholder constraint do not break parsing).
 *
 * Internal helper. Public on purpose so the sibling helpers
 * ({@see slimToCasbinPattern()}) can share the same logic without
 * recopying it.
 *
 * @internal
 *
 * @param string $pattern The full pattern being walked.
 * @param int    $start   The position of the opening `{`.
 *
 * @return int The position of the matching `}`.
 *
 * @throws InvalidArgumentException When no matching `}` exists.
 */
function findSlimClosingBrace( string $pattern , int $start ) :int
{
    $depth  = 0 ;
    $length = strlen( $pattern ) ;

    for ( $i = $start ; $i < $length ; $i++ )
    {
        $char = $pattern[ $i ] ;

        if ( $char === '{' )
        {
            $depth++ ;
        }
        else if ( $char === '}' )
        {
            $depth-- ;
            if ( $depth === 0 )
            {
                return $i ;
            }
        }
    }

    throw new InvalidArgumentException
    (
        sprintf( 'Unmatched `{` at position %d in pattern: %s' , $start , $pattern )
    ) ;
}
