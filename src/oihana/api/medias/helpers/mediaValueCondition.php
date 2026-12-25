<?php

namespace oihana\api\medias\helpers ;

use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterParam ;
use oihana\exceptions\BindException ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\arango\db\operators\notIn ;
use function oihana\core\strings\betweenParentheses ;

/**
 * Writes the condition of a filter on a value the query works out, one of a list known beforehand : what
 * {@see mediaPublicationCondition()} and {@see mediaShareLinkStateCondition()} share.
 *
 * ```php
 * $binds = [] ;
 *
 * echo mediaValueCondition( 'status' , [ 'active' , 'paused' ] , 'doc.status' , [ 'key' => 'status' , 'val' => 'active' ] , $binds ) ;
 * // (doc.status == @…) , the value bound
 * ```
 *
 * It takes `eq` (the default) and `ne` with a value, `in` and `nin` with a list ({@see mediaFilterOperator()}). Another
 * value is refused.
 *
 * @param string       $name       The key of the filter, for the refusals.
 * @param list<string> $known      The values it takes.
 * @param string       $expression The AQL expression of the value compared.
 * @param array<mixed> $init       The filter of the request : `key`, `op`, `val`.
 * @param array<mixed> $binds      The bind variables (by reference).
 *
 * @return string The condition, between parentheses : a `not` written before it bears on all of it.
 *
 * @throws BindException              If a bind variable is already bound to another value.
 * @throws RequestValidationException When the filter cannot be read — a `400`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaValueCondition( string $name , array $known , string $expression , array $init , array &$binds ) :string
{
    $operator = mediaFilterOperator( $name , $init ) ;
    $single   = $operator === FilterComparator::EQ || $operator === FilterComparator::NE ;

    $value  = $init[ FilterParam::VAL ] ?? null ;
    $values = $single ? [ $value ] : $value ;

    if ( !is_array( $values ) || $values === [] || array_any( $values , static fn( mixed $item ) :bool => !in_array( $item , $known , true ) ) )
    {
        throw new RequestValidationException( sprintf
        (
            'The filter "%s" expects %s %s.' ,
            $name ,
            $single ? 'one of' : 'a list of' ,
            implode( ', ' , $known )
        ) ) ;
    }

    $expected = aqlBind( $single ? $value : array_values( $values ) , $binds ) ;

    return betweenParentheses( match( $operator )
    {
        FilterComparator::EQ => equal( $expression , $expected ) ,
        FilterComparator::NE => notEqual( $expression , $expected ) ,
        FilterComparator::IN => in( $expression , $expected ) ,
        default              => notIn( $expression , $expected ) ,
    } , trim : false ) ;
}
