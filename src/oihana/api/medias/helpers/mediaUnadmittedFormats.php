<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaSource ;
use oihana\api\medias\MediaCatalogues ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\enums\Char ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use function oihana\arango\db\functions\length ;
use function oihana\core\strings\key ;

/**
 * Returns the types of file each catalogue holds and no longer takes ({@see \oihana\api\medias\Catalogue::takes()}),
 * with the number of media of each : the media its rules left behind when a type was removed from them. A media of another
 * site has no type of file : it counts under the name of its site.
 *
 * One reading groups the records by catalogue, nature, type and trash ; the types are judged after, by the rules of the
 * catalogue — the same rule as a sending, aliases and SVG included. A catalogue the register does not know is left out,
 * as a type it takes.
 *
 * ```php
 * mediaUnadmittedFormats( $medias , $catalogues ) ;         // [ 'posters' => [ 'image/gif' => 3 , 'youtube' => 1 ] ]
 * mediaUnadmittedFormats( $medias , $catalogues , true ) ;  // [ 'posters' => [ 'image/gif' => 4 , 'youtube' => 1 ] ] : the trash too
 * ```
 *
 * @param ListModel  $medias     The model of the records of the media.
 * @param Catalogues $catalogues The register of the catalogues.
 * @param bool       $trash      Whether the media of the trash count too ; by default, only those out of it.
 *
 * @return array<string, array<string, int>> The types and the sites no longer taken and their number of media, by key of
 *                                           catalogue.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaUnadmittedFormats( ListModel $medias , Catalogues $catalogues , bool $trash = false ) :array
{
    $rows = $medias->list
    ([
        Arango::COLLECT =>
        [
            AQL::ASSIGN =>
            [
                MediaProp::CATALOGUE    => key( MediaProp::CATALOGUE    , AQL::DOC ) ,
                MediaProp::NATURE       => key( MediaProp::NATURE       , AQL::DOC ) ,
                Schema::ENCODING_FORMAT => mediaFormatExpression() ,
                MediaProp::TRASHED      => mediaTrashCondition( true ) ,
            ] ,
            AQL::AGGREGATE =>
            [
                MediaCatalogues::COUNT => length( 1 ) ,
            ] ,
        ] ,
    ]) ;

    $unadmitted = [] ;

    foreach ( $rows as $row )
    {
        $catalogue = is_object( $row ) ? ( $row->{ MediaProp::CATALOGUE    } ?? null ) : null ;
        $format    = is_object( $row ) ? ( $row->{ Schema::ENCODING_FORMAT } ?? null ) : null ;
        $count     = is_object( $row ) ? ( $row->{ MediaCatalogues::COUNT  } ?? null ) : null ;
        $nature    = is_object( $row ) ? ( $row->{ MediaProp::NATURE       } ?? null ) : null ;
        $trashed   = is_object( $row ) && ( $row->{ MediaProp::TRASHED     } ?? false ) === true ;

        if ( !is_string( $catalogue ) || !is_numeric( $count ) || ( $trashed && !$trash ) )
        {
            continue ;
        }

        $format = is_string( $format ) ? $format : Char::EMPTY ;
        $rules  = $catalogues->get( $catalogue ) ;
        $media  =
        [
            MediaProp::NATURE       => $nature ,
            MediaProp::SOURCE       => [ MediaSource::NAME => $format ] ,
            Schema::ENCODING_FORMAT => $format ,
        ] ;

        if ( $rules === null || $rules->takes( (object) $media ) )
        {
            continue ;
        }

        $unadmitted[ $catalogue ][ $format ] = ( $unadmitted[ $catalogue ][ $format ] ?? 0 ) + (int) $count ;
    }

    return $unadmitted ;
}
