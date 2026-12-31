<?php

namespace oihana\api\helpers\arrays ;

use org\schema\constants\Schema ;

/**
 * Returns the names of some documents, by key. A name may be the same in every installation, a key is not.
 *
 * @param iterable<mixed> $documents The documents, as a model lists them.
 *
 * @return array<array-key, string> The names, by key. A document without a key or a name is left out.
 *
 * @example
 * ```php
 * documentNames( [ (object) [ '_key' => '100042' , 'name' => 'admin' ] , (object) [ '_key' => '100043' ] ] ) ; // [ '100042' => 'admin' ]
 * ```
 *
 * @package oihana\api\helpers\arrays
 * @author  Marc Alcaraz
 */
function documentNames( iterable $documents ) :array
{
    $names = [] ;

    foreach( $documents as $document )
    {
        $key  = is_object( $document ) ? $document->{ Schema::_KEY } ?? null : null ;
        $name = is_object( $document ) ? $document->{ Schema::NAME } ?? null : null ;

        if( is_string( $key ) && is_string( $name ) && $name !== '' )
        {
            $names[ $key ] = $name ;
        }
    }

    return $names ;
}
