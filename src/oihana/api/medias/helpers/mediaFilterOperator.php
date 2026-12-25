<?php

namespace oihana\api\medias\helpers ;

use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterParam ;
use oihana\enums\Char ;

/**
 * Returns the operator of a filter the media library reads itself : `eq` — the default —, `ne`, `in` or `nin`.
 *
 * Another operator, or a parameter other than `key`, `op` and `val`, is refused : a filter read by half would answer
 * another question.
 *
 * ```php
 * mediaFilterOperator( 'status' , [ 'key' => 'status' , 'val' => 'active' ] ) ;                  // 'eq'
 * mediaFilterOperator( 'status' , [ 'key' => 'status' , 'op' => 'nin' , 'val' => [ 'paused' ] ] ) ; // 'nin'
 * mediaFilterOperator( 'status' , [ 'key' => 'status' , 'op' => 'le' , 'val' => 'active' ] ) ;    // refused, a 400
 * ```
 *
 * @param string       $name The key of the filter, for the refusals.
 * @param array<mixed> $init The filter of the request : `key`, `op`, `val`.
 *
 * @return string One of {@see FilterComparator::EQ}, {@see FilterComparator::NE}, {@see FilterComparator::IN} and
 *                {@see FilterComparator::NIN}.
 *
 * @throws RequestValidationException When the filter cannot be read — a `400`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaFilterOperator( string $name , array $init ) :string
{
    $unknown = array_diff( array_keys( $init ) , [ FilterParam::KEY , FilterParam::OP , FilterParam::VAL ] ) ;

    if ( $unknown !== [] )
    {
        throw new RequestValidationException( sprintf( 'The filter "%s" does not take "%s".' , $name , implode( '", "' , $unknown ) ) ) ;
    }

    $operator = $init[ FilterParam::OP ] ?? null ;
    $operator = $operator === null || $operator === Char::EMPTY ? FilterComparator::EQ : $operator ;

    if ( !is_string( $operator ) || !in_array( $operator , [ FilterComparator::EQ , FilterComparator::NE , FilterComparator::IN , FilterComparator::NIN ] , true ) )
    {
        throw new RequestValidationException( sprintf( 'The filter "%s" takes the operators eq, ne, in and nin.' , $name ) ) ;
    }

    return $operator ;
}
