<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaPublication ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Logic ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;

use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\dates\dateNow ;
use function oihana\arango\db\functions\dates\dateTimeStamp ;
use function oihana\arango\db\functions\isDateString ;
use function oihana\arango\db\functions\isString ;
use function oihana\arango\db\functions\numerics\floor ;
use function oihana\arango\db\helpers\aqlValue ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\greaterThan ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\logicalAnd ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\arango\db\operators\ternary ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\key ;
use function oihana\core\strings\predicates ;

/**
 * Writes in AQL what the publication of a media gives now, one of {@see MediaPublication} : the value a filter compares
 * ({@see mediaPublicationCondition()}) and a facet counts.
 *
 * ```aql
 * ( <published> ? ( doc.catalogue IN @mediaPublicCatalogues && … ? 'public' : 'paused' ) : 'none' )
 * ```
 *
 * The public catalogues are bound under one name : a filter and a facet of the same query share them. The moment is that
 * of the store, the same for the whole query.
 *
 * 🚨 The rule is that of {@see mediaPublication()}, {@see mediaIsPublic()} and {@see mediaRightsLeft()}, written once in PHP
 * and once here : they change together. One difference remains : an end PHP reads and AQL does not (`31 March 2027`) is
 * `paused` here. The API writes every end in ISO 8601, which both read.
 *
 * @param Catalogues           $catalogues The register of the catalogues.
 * @param array<mixed>         $binds      The bind variables (by reference).
 * @param string               $docRef     The reference of the record in the query.
 *
 * @return string The expression, between parentheses.
 *
 * @throws BindException If the bind variable is already bound to another value.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaPublicationExpression( Catalogues $catalogues , array &$binds , string $docRef = AQL::DOC ) :string
{
    $public    = array_values( array_filter( $catalogues->keys() , static fn( string $key ) :bool => $catalogues->get( $key )?->public === true ) ) ;
    $published = key( Schema::DATE_PUBLISHED , $docRef ) ;
    $expires   = key( Schema::EXPIRES , $docRef ) ;
    $empty     = aqlValue( Char::EMPTY ) ;

    // In seconds, as PHP compares them : the rights end at that second.
    $end = floor( dateTimeStamp( $expires ) . ' / 1000' ) ;
    $now = floor( dateNow() . ' / 1000' ) ;

    $lasting = betweenParentheses( predicates
    (
        [
            equal( $expires , AQL::NULL ) ,
            equal( $expires , $empty ) ,
            betweenParentheses( logicalAnd( isDateString( $expires ) , greaterThan( $end , $now ) ) , trim : false ) ,
        ] ,
        Logic::OR
    ) , trim : false ) ;

    $opened = betweenParentheses( predicates
    (
        [
            equal( key( MediaProp::NATURE , $docRef ) , aqlValue( MediaNature::HOSTED ) ) ,
            in( key( MediaProp::CATALOGUE , $docRef ) , aqlBind( $public , $binds , Catalogues::BIND_PUBLIC ) ) ,
            equal( key( MediaProp::CLOSED_IN , $docRef ) , AQL::NULL ) ,
            equal( key( MediaProp::TRASHED , $docRef ) , AQL::NULL ) ,
            $lasting ,
        ] ,
        Logic::AND
    ) , trim : false ) ;

    return betweenParentheses( ternary
    (
        betweenParentheses( logicalAnd( isString( $published ) , notEqual( $published , $empty ) ) , trim : false ) ,
        betweenParentheses( ternary( $opened , aqlValue( MediaPublication::PUBLIC ) , aqlValue( MediaPublication::PAUSED ) ) , trim : false ) ,
        aqlValue( MediaPublication::NONE )
    ) , trim : false ) ;
}
