<?php

namespace oihana\api\medias\helpers ;

use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterParam ;
use oihana\enums\Char ;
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
 * It takes `eq` (the default) and `ne` with a value, `in` and `nin` with a list. Anything else — another operator,
 * another value, another parameter — is refused : a filter read by half would answer another question.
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
    $unknown = array_diff( array_keys( $init ) , [ FilterParam::KEY , FilterParam::OP , FilterParam::VAL ] ) ;

    if ( $unknown !== [] )
    {
        throw new RequestValidationException( sprintf( 'The filter "%s" does not take "%s".' , $name , implode( '", "' , $unknown ) ) ) ;
    }

    $operator = $init[ FilterParam::OP ] ?? null ;
    $operator = $operator === null || $operator === Char::EMPTY ? FilterComparator::EQ : $operator ;

    $single = in_array( $operator , [ FilterComparator::EQ , FilterComparator::NE ] , true ) ;
    $listed = in_array( $operator , [ FilterComparator::IN , FilterComparator::NIN ] , true ) ;

    if ( !is_string( $operator ) || ( !$single && !$listed ) )
    {
        throw new RequestValidationException( sprintf( 'The filter "%s" takes the operators eq, ne, in and nin.' , $name ) ) ;
    }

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
