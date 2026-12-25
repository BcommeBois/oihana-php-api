<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\enums\Char ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\notIn ;
use function oihana\core\strings\betweenBrackets ;
use function oihana\core\strings\key ;

/**
 * Returns the AQL condition that keeps the media their catalogue no longer takes — or only those it takes —, from the
 * types and the sites {@see mediaUnadmittedFormats()} found : each pair of a catalogue and a type, or a site, in one bind
 * variable ({@see mediaFormatExpression()}).
 *
 * ```php
 * $binds = [] ;
 *
 * echo mediaAdmissionCondition( [ 'posters' => [ 'image/gif' => 3 ] ] , $binds , false , 'unadmitted' ) ;
 * // [doc.catalogue, (doc.nature == 'embedded' ? doc.source.name : doc.encodingFormat)] IN @unadmitted
 * // $binds : [ 'unadmitted' => [ [ 'posters' , 'image/gif' ] ] ]
 *
 * echo mediaAdmissionCondition( [ 'posters' => [ 'image/gif' => 3 ] ] , $binds , true , 'admitted' ) ;
 * // [doc.catalogue, (doc.nature == 'embedded' ? doc.source.name : doc.encodingFormat)] NOT IN @admitted
 * ```
 *
 * Without a type no longer taken, the list is empty : no media is kept out of the taken ones, every one out of the
 * others.
 *
 * @param array<string, array<string, int>> $unadmitted The types and the sites no longer taken, by key of catalogue.
 * @param array<mixed>                      $binds      The bind variables of the query (by reference).
 * @param bool                              $admitted   True to keep the media their catalogue takes, false for the
 *                                                      others.
 * @param string                            $bind       The name of the bind variable.
 *
 * @return string
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaAdmissionCondition( array $unadmitted , array &$binds , bool $admitted , string $bind ) :string
{
    $pairs = [] ;

    foreach ( $unadmitted as $catalogue => $formats )
    {
        foreach ( array_keys( $formats ) as $format )
        {
            $pairs[] = [ (string) $catalogue , (string) $format ] ;
        }
    }

    $record = betweenBrackets
    (
        [ key( MediaProp::CATALOGUE , AQL::DOC ) , mediaFormatExpression() ] ,
        separator : Char::COMMA . Char::SPACE
    ) ;

    $list = aqlBind( $pairs , $binds , $bind ) ;

    return $admitted ? notIn( $record , $list ) : in( $record , $list ) ;
}
