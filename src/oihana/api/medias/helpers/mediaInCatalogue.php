<?php

namespace oihana\api\medias\helpers ;

use stdClass ;

use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaProp ;

use org\schema\constants\Schema ;
use xyz\oihana\schema\medias\MediaCatalogue ;

/**
 * Names the catalogue of the media served, in `inCatalogue` : its key, its name, its labels and its color.
 *
 * A media is read by its owner, its author, a contributor or through a share, without its catalogue : the key alone would
 * tell him nothing. The names come from the register, no query is made ; a catalogue the register does not hold gives its
 * key only. `catalogue` stays the key.
 *
 * ```php
 * mediaInCatalogue( $catalogues , $media ) ;
 * // $media->catalogue   : 'posters'
 * // $media->inCatalogue : [ '_key' => 'posters' , 'name' => 'posters' , 'alternateName' => [ 'en' => 'Posters' ] , 'color' => '#AA3300' ]
 * ```
 *
 * @param Catalogues $catalogues The register of the catalogues.
 * @param mixed      $result     A record, a list of records, or anything else ; a record without `catalogue` is left as
 *                               it is.
 *
 * @return void
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaInCatalogue( Catalogues $catalogues , mixed $result ) :void
{
    foreach ( is_array( $result ) ? $result : [ $result ] as $media )
    {
        $key = $media instanceof stdClass ? ( $media->{ MediaProp::CATALOGUE } ?? null ) : null ;

        if ( !$media instanceof stdClass || !is_string( $key ) )
        {
            continue ;
        }

        $catalogue = $catalogues->get( $key ) ;

        $media->{ MediaProp::IN_CATALOGUE } = $catalogue === null ? [ Schema::_KEY => $key ] :
        [
            Schema::_KEY           => $key ,
            Schema::NAME           => $catalogue->name ,
            Schema::ALTERNATE_NAME => $catalogue->alternateName ,
            MediaCatalogue::COLOR  => $catalogue->color ,
        ] ;
    }
}
