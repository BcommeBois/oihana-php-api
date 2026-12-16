<?php

namespace oihana\api\helpers\arrays;

/**
 * Indicates whether two values hold the same content, whatever the order of their keys.
 *
 * 🚨 **A database does not promise the order of an object's attributes.** Comparing a
 * document read back from ArangoDB with the value a derivation just produced through
 * `===` therefore reports a difference where there is none — the same keys, carrying
 * the same values, simply came back in another order. Anything built on that comparison
 * never settles : a doctor announces a drift, repairs it, and announces it again on the
 * very next pass.
 *
 * Loose equality (`==`) would ignore the order, but it also ignores the type : `true`
 * would match `1`, and a real drift on a boolean default would pass unnoticed. This
 * helper keeps both guarantees — **key order is irrelevant, leaf types are not** :
 *
 * ```php
 * sameStructure( [ 'b' => 1 , 'a' => 2 ] , [ 'a' => 2 , 'b' => 1 ] ) ; // true
 * sameStructure( [ 'a' => true ]         , [ 'a' => 1 ] ) ;            // false — a bool is not an int
 * sameStructure( [ 'a' => [ 'x' => 1 ] ] , [ 'a' => [ 'x' => 1 ] ] ) ; // true — nested, at any depth
 * ```
 *
 * A list is compared by its keys too, so the order of a plain list *does* count : the
 * positions are its keys.
 *
 * @param mixed $a The first value.
 * @param mixed $b The second value.
 *
 * @return bool True when both hold the same content.
 *
 * @package oihana\api\helpers\arrays
 * @author  Marc Alcaraz
 */
function sameStructure( mixed $a , mixed $b ) :bool
{
    if( !is_array( $a ) || !is_array( $b ) )
    {
        return $a === $b ;
    }

    if( count( $a ) !== count( $b ) )
    {
        return false ;
    }

    foreach( $a as $key => $value )
    {
        if( !array_key_exists( $key , $b ) || !sameStructure( $value , $b[ $key ] ) )
        {
            return false ;
        }
    }

    return true ;
}
