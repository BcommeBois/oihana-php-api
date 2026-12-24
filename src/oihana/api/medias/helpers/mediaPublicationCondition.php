<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaPublication ;
use oihana\arango\db\enums\AQL ;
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
 * Writes the condition of the filter `publication` : the media whose publication gives now one value, or one of several
 * ({@see mediaPublicationExpression()}).
 *
 * ```
 * ?filter={"key":"publication","val":"public"}
 * ?filter={"key":"publication","op":"in","val":["public","paused"]}
 * ```
 *
 * It is a filter of a model, given the register of the catalogues :
 *
 * ```php
 * AQL::FILTERS =>
 * [
 *     MediaProp::PUBLICATION => fn( array $init , array &$binds , string $docRef ) :string
 *         => mediaPublicationCondition( $catalogues , $init , $binds , $docRef ) ,
 * ]
 * ```
 *
 * It takes `eq` (the default) and `ne` with a value, `in` and `nin` with a list. Anything else — another operator,
 * another value, another parameter — is refused : a filter read by half would answer another question.
 *
 * @param Catalogues           $catalogues The register of the catalogues.
 * @param array<mixed>         $init       The filter of the request : `key`, `op`, `val`.
 * @param array<mixed>         $binds      The bind variables (by reference).
 * @param string               $docRef     The reference of the record in the query.
 *
 * @return string The condition, between parentheses : a `not` written before it bears on all of it.
 *
 * @throws BindException              If a bind variable is already bound to another value.
 * @throws RequestValidationException When the filter cannot be read — a `400`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaPublicationCondition( Catalogues $catalogues , array $init , array &$binds , string $docRef = AQL::DOC ) :string
{
    $unknown = array_diff( array_keys( $init ) , [ FilterParam::KEY , FilterParam::OP , FilterParam::VAL ] ) ;

    if ( $unknown !== [] )
    {
        throw new RequestValidationException( sprintf( 'The filter "%s" does not take "%s".' , MediaProp::PUBLICATION , implode( '", "' , $unknown ) ) ) ;
    }

    $operator = $init[ FilterParam::OP ] ?? null ;
    $operator = $operator === null || $operator === Char::EMPTY ? FilterComparator::EQ : $operator ;

    $single = in_array( $operator , [ FilterComparator::EQ , FilterComparator::NE ] , true ) ;
    $listed = in_array( $operator , [ FilterComparator::IN , FilterComparator::NIN ] , true ) ;

    if ( !is_string( $operator ) || ( !$single && !$listed ) )
    {
        throw new RequestValidationException( sprintf( 'The filter "%s" takes the operators eq, ne, in and nin.' , MediaProp::PUBLICATION ) ) ;
    }

    $value  = $init[ FilterParam::VAL ] ?? null ;
    $values = $single ? [ $value ] : $value ;
    $known  = array_filter( MediaPublication::enums() , is_string( ... ) ) ;

    if ( !is_array( $values ) || $values === [] || array_any( $values , static fn( mixed $item ) :bool => !in_array( $item , $known , true ) ) )
    {
        throw new RequestValidationException( sprintf
        (
            'The filter "%s" expects %s %s.' ,
            MediaProp::PUBLICATION ,
            $single ? 'one of' : 'a list of' ,
            implode( ', ' , $known )
        ) ) ;
    }

    $publication = mediaPublicationExpression( $catalogues , $binds , $docRef ) ;
    $expected    = aqlBind( $single ? $value : array_values( $values ) , $binds ) ;

    return betweenParentheses( match( $operator )
    {
        FilterComparator::EQ => equal( $publication , $expected ) ,
        FilterComparator::NE => notEqual( $publication , $expected ) ,
        FilterComparator::IN => in( $publication , $expected ) ,
        default              => notIn( $publication , $expected ) ,
    } , trim : false ) ;
}
