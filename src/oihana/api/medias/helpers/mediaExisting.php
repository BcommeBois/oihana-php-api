<?php

namespace oihana\api\medias\helpers ;

use Closure ;

use oihana\arango\enums\Arango ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

/**
 * Returns the record that already holds what enters the media library, or null : the first the conditions find, or the
 * first of them that may be returned. A record in the trash is never one : what is sent again after it was thrown away
 * gets a new record.
 *
 * ```php
 * $binds      = [] ;
 * $conditions = [ equal( key( 'sha256' , 'doc' ) , aqlBind( $sha256 , $binds , 'hash' ) ) ] ;
 *
 * mediaExisting( $medias , $conditions , $binds ) ;                                          // any
 * mediaExisting( $medias , $conditions , $binds , fn( string $key ) :bool => $reads( $key ) ) ; // one the caller reads
 * ```
 *
 * @param ListModel                 $model      The model of the records of the media.
 * @param list<string>              $conditions What tells the media : its catalogue, its hash or its source, its closed folder.
 * @param array<mixed>              $binds      The bind variables of the conditions.
 * @param Closure(string):bool|null $reusable   Whether the record of a key may be returned ; null for any.
 * @param array<string, mixed>|null $fields     The fields read ; null for those of the model.
 *
 * @return object|null
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaExisting( ListModel $model , array $conditions , array $binds , ?Closure $reusable = null , ?array $fields = null ) :?object
{
    $init =
    [
        Arango::CONDITIONS => [ ...$conditions , mediaTrashCondition() ] ,
        Arango::BINDS      => $binds ,
        ...( $fields === null ? [] : [ Arango::QUERY_FIELDS => $fields ] ) ,
    ] ;

    if ( $reusable === null )
    {
        $record = $model->list( [ ...$init , Arango::LIMIT => 1 ] )[ 0 ] ?? null ;

        return is_object( $record ) ? $record : null ;
    }

    foreach ( $model->list( $init ) as $record )
    {
        $key = is_object( $record ) ? ( $record->{ Schema::_KEY } ?? null ) : null ;

        if ( is_object( $record ) && is_string( $key ) && $reusable( $key ) )
        {
            return $record ;
        }
    }

    return null ;
}
