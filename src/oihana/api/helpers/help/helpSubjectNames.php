<?php

namespace oihana\api\helpers\help ;

use Throwable ;

use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

/**
 * Returns the names of the subjects the help guides are sorted under. A name is the same in every installation, a key is not.
 *
 * @param Documents $subjects The model of the subjects.
 *
 * @return array<array-key, string> The names, by key. A subject without a name is left out.
 *
 * @throws Throwable When the base cannot be read.
 *
 * @example
 * ```php
 * helpSubjectNames( $subjects ) ;                           // [ '100042' => 'selling' , '100043' => 'files' ]
 * array_search( 'files' , helpSubjectNames( $subjects ) ) ; // '100043'
 * ```
 *
 * @package oihana\api\helpers\help
 * @author  Marc Alcaraz
 */
function helpSubjectNames( Documents $subjects ) :array
{
    $names = [] ;

    /** @var list<object> $list */
    $list = $subjects->list( [ Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT , Schema::NAME => Filter::DEFAULT ] ] ) ;

    foreach( $list as $subject )
    {
        $key  = $subject->{ Schema::_KEY } ?? null ;
        $name = $subject->{ Schema::NAME } ?? null ;

        if( is_string( $key ) && is_string( $name ) && $name !== '' )
        {
            $names[ $key ] = $name ;
        }
    }

    return $names ;
}
