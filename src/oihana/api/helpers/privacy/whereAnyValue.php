<?php

namespace oihana\api\helpers\privacy ;

use Closure ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Clause ;
use oihana\arango\db\enums\Operator ;
use oihana\enums\Char ;
use oihana\exceptions\ValidationException ;

use function oihana\arango\db\functions\arrays\arrayFilter ;
use function oihana\arango\db\functions\arrays\length ;
use function oihana\arango\db\helpers\assertAttributeName ;
use function oihana\arango\db\operators\greaterThan ;
use function oihana\core\strings\key ;

/**
 * Writes a condition on the value of a path of a document, or on at least one value when the path goes through a list.
 *
 * ```php
 * $isNadia = fn( string $value ) :string => equal( $value , '@email' ) ;
 *
 * whereAnyValue( 'email'                 , $isNadia ) ; // doc.email == @email
 * whereAnyValue( 'contactPoint[*].email' , $isNadia ) ; // LENGTH( doc.contactPoint[* FILTER CURRENT.email == @email] ) > 0
 * whereAnyValue( 'emails[*]'             , $isNadia ) ; // LENGTH( doc.emails[* FILTER CURRENT == @email] ) > 0
 * ```
 *
 * @param string                  $path      The path. It goes through one list at most, marked by `[*]`.
 * @param Closure(string): string $condition Receives the expression of a value, and returns its condition.
 *
 * @return string The condition, in AQL.
 *
 * @throws ValidationException When the path is not one of an attribute, or goes through two lists.
 *
 * @package oihana\api\helpers\privacy
 * @author  Marc Alcaraz
 */
function whereAnyValue( string $path , Closure $condition ) :string
{
    $parts = explode( Operator::ARRAY_EXPANSION , $path , 2 ) ;

    assertAttributeName( $parts[ 0 ] ) ;

    $values = key( $parts[ 0 ] , AQL::DOC ) ;

    if( !isset( $parts[ 1 ] ) )
    {
        return $condition( $values ) ;
    }

    $value = Clause::CURRENT ;

    if( $parts[ 1 ] !== Char::EMPTY )
    {
        $leaf = ltrim( $parts[ 1 ] , Char::DOT ) ;

        assertAttributeName( $leaf ) ;

        $value = key( $leaf , Clause::CURRENT ) ;
    }

    return greaterThan( length( arrayFilter( $values , $condition( $value ) ) ) , 0 ) ;
}
