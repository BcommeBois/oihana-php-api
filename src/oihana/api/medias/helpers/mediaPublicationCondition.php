<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaPublication ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\exceptions\RequestValidationException ;
use oihana\exceptions\BindException ;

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
 * {@see mediaValueCondition()} says what it takes : `eq`, `ne`, `in` and `nin`, with the values of {@see MediaPublication}.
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
    return mediaValueCondition
    (
        MediaProp::PUBLICATION ,
        array_values( array_filter( MediaPublication::enums() , is_string( ... ) ) ) ,
        mediaPublicationExpression( $catalogues , $binds , $docRef ) ,
        $init ,
        $binds
    ) ;
}
