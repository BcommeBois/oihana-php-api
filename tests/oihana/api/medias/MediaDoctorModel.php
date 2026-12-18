<?php

namespace tests\oihana\api\medias ;

use Generator ;

use oihana\api\medias\MediaDoctor ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\StreamModel ;

use org\schema\constants\Schema ;

/**
 * The model of the records, in memory, as the diagnosis reads it : the hosted records one at a time, the room of the
 * catalogues grouped by catalogue and trash, and the holders of a file.
 */
final class MediaDoctorModel implements CountModel , ListModel , StreamModel
{
    /**
     * The records.
     *
     * @var list<array<string, mixed>>
     */
    public array $records = [] ;

    /**
     * The options of every stream asked.
     *
     * @var list<array<mixed>>
     */
    public array $streams = [] ;

    /**
     * Counts the records of a storage that hold a hash.
     *
     * @param array<mixed> $init
     */
    public function count( array $init = [] ) :int
    {
        $binds = (array) ( $init[ Arango::BINDS ] ?? [] ) ;

        return count
        (
            array_filter
            (
                $this->records ,
                fn( array $record ) :bool => ( $record[ MediaProp::STORAGE ] ?? null ) === ( $binds[ MediaDoctor::BIND_STORAGE ] ?? null )
                                           && ( $record[ Schema::SHA256    ] ?? null ) === ( $binds[ MediaDoctor::BIND_SHA256  ] ?? null )
            )
        ) ;
    }

    /**
     * The room of the catalogues : one row by catalogue and by trash, with the sum of the sizes and the count.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        if ( in_array( 'doc.purgeDate == null' , (array) ( $init[ Arango::CONDITIONS ] ?? [] ) , true ) )
        {
            return array_values( array_map
            (
                static fn( array $record ) :object => (object) [ Schema::_KEY => $record[ Schema::_KEY ] ] ,
                array_filter( $this->records , static fn( array $record ) :bool => ( $record[ MediaProp::TRASHED ] ?? null ) !== null && ( $record[ MediaProp::PURGE_DATE ] ?? null ) === null )
            )) ;
        }

        $groups = [] ;

        foreach ( $this->records as $record )
        {
            $catalogue = $record[ MediaProp::CATALOGUE ] ?? null ;
            $trashed   = ( $record[ MediaProp::TRASHED ] ?? null ) !== null ;
            $size      = $record[ Schema::CONTENT_SIZE ] ?? null ;
            $group     = json_encode( [ $catalogue , $trashed ] ) ;

            $groups[ $group ] ??=
            [
                MediaDoctor::CATALOGUE => $catalogue ,
                MediaDoctor::TRASHED   => $trashed ,
                MediaDoctor::BYTES     => 0 ,
                MediaDoctor::RECORDS   => 0 ,
            ] ;

            $groups[ $group ][ MediaDoctor::BYTES   ] += is_int( $size ) ? $size : 0 ;
            $groups[ $group ][ MediaDoctor::RECORDS ] += 1 ;
        }

        return array_values( array_map( fn( array $group ) :object => (object) $group , $groups ) ) ;
    }

    /**
     * The records of the nature bound, one at a time, with the fields asked only — the keys of `QUERY_FIELDS`, each
     * with its filter, as the model reads them.
     *
     * @param array<mixed> $init
     */
    public function stream( array $init = [] ) :Generator
    {
        $this->streams[] = $init ;

        $binds  = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $fields = array_filter( array_keys( (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ) , is_string( ... ) ) ;

        foreach ( $this->records as $record )
        {
            if ( ( $record[ MediaProp::NATURE ] ?? null ) !== ( $binds[ MediaDoctor::BIND_NATURE ] ?? null ) )
            {
                continue ;
            }

            yield (object) array_intersect_key( $record , array_flip( $fields ) ) ;
        }
    }
}
