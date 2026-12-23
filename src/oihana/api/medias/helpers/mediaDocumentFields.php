<?php

namespace oihana\api\medias\helpers ;

/**
 * Returns the fields of a document as an array, the objects it holds — a size, a label by language — as arrays too.
 *
 * A model reads a document as a plain object, or as an object of its class. The class adds nothing here : neither its
 * `@type` and its `@context`, which are written with its JSON, nor the properties the document does not hold.
 *
 * ```php
 * mediaDocumentFields( (object) [ '_key' => 'posters' , 'alternateName' => (object) [ 'en' => 'Posters' ] ] ) ;
 * mediaDocumentFields( new MediaCatalogue( [ '_key' => 'posters' , 'alternateName' => [ 'en' => 'Posters' ] ] ) ) ;
 * // both : [ '_key' => 'posters' , 'alternateName' => [ 'en' => 'Posters' ] ]
 * ```
 *
 * @param array<mixed>|object $document The document.
 *
 * @return array<string, mixed>
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaDocumentFields( array|object $document ) :array
{
    $fields = [] ;

    foreach ( is_object( $document ) ? get_object_vars( $document ) : $document as $name => $value )
    {
        $fields[ (string) $name ] = is_array( $value ) || is_object( $value ) ? mediaDocumentFields( $value ) : $value ;
    }

    return $fields ;
}
