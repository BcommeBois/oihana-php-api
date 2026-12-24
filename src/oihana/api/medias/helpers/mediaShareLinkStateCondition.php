<?php

namespace oihana\api\medias\helpers ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaSharePause ;
use oihana\api\medias\enums\MediaShareStatus ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\exceptions\RequestValidationException ;
use oihana\exceptions\BindException ;

/**
 * Writes the condition of the filters `status` and `pauseReason` of the share links : those whose state is now one value,
 * or one of several ({@see mediaShareLinkStateExpression()}).
 *
 * ```
 * ?filter={"key":"status","val":"active"}
 * ?filter={"key":"pauseReason","op":"in","val":["authorDisabled","notManager"]}
 * ```
 *
 * They are filters of a model, given the register of the catalogues and the collections :
 *
 * ```php
 * AQL::FILTERS =>
 * [
 *     MediaShareLinkField::STATUS => fn( array $init , array &$binds , string $docRef ) :string
 *         => mediaShareLinkStateCondition( $catalogues , $collections , $init , $binds , $docRef ) ,
 * ]
 * ```
 *
 * {@see mediaValueCondition()} says what they take : `eq`, `ne`, `in` and `nin`, with the values of
 * {@see MediaShareStatus} or of {@see MediaSharePause}. A link that is not paused has no reason : `ne` and `nin` on
 * `pauseReason` keep it.
 *
 * @param Catalogues            $catalogues  The register of the catalogues.
 * @param array<string, string> $collections The name of each collection of {@see \oihana\api\medias\enums\MediaShareCollection}.
 * @param array<mixed>          $init        The filter of the request : `key`, `op`, `val`.
 * @param array<mixed>          $binds       The bind variables (by reference).
 * @param string                $docRef      The reference of the link in the query.
 * @param string                $property    What is compared : {@see MediaShareLinkField::STATUS} or
 *                                           {@see MediaShareLinkField::PAUSE_REASON}.
 *
 * @return string The condition, between parentheses : a `not` written before it bears on all of it.
 *
 * @throws BindException              If a bind variable is already bound to another value.
 * @throws InvalidArgumentException   When a collection is missing, or the property is none of the two.
 * @throws RequestValidationException When the filter cannot be read — a `400`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaShareLinkStateCondition
(
    Catalogues $catalogues ,
    array      $collections ,
    array      $init ,
    array     &$binds ,
    string     $docRef   = AQL::DOC ,
    string     $property = MediaShareLinkField::STATUS
)
:string
{
    $known = $property === MediaShareLinkField::PAUSE_REASON ? MediaSharePause::enums() : MediaShareStatus::enums() ;

    return mediaValueCondition
    (
        $property ,
        array_values( array_filter( $known , is_string( ... ) ) ) ,
        mediaShareLinkStateExpression( $catalogues , $collections , $binds , $docRef , $property ) ,
        $init ,
        $binds
    ) ;
}
