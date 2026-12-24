<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;
use RuntimeException ;

use oihana\api\medias\enums\MediaShareEventField ;
use oihana\api\medias\MediaShareEvents ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateManyModel ;

use org\schema\constants\Schema ;

/**
 * A journal of the shares in memory : it keeps the lines inserted, reads them by link, by folder — but the lines of
 * a user left out — or by user under a key, by kind and by moment, the most recent first, and erases their addresses, as the collection would. A projection named as a list
 * fails, as it does on the collection.
 */
final class MediaShareEventsModel implements CountModel , InsertModel , ListModel , UpdateManyModel
{
    /**
     * Whether every call fails.
     */
    public bool $broken = false ;

    /**
     * The lines, by key ; PHP turns a numeric key into an integer.
     *
     * @var array<int|string, array<string, mixed>>
     */
    public array $lines = [] ;

    /**
     * The writings of `updateMany()`.
     */
    public int $updates = 0 ;

    /**
     * @param array<string, mixed> $init
     */
    public function count( array $init = [] ) :int
    {
        return count( $this->matching( $init ) ) ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function insert( array $init = [] ) :mixed
    {
        $this->fails() ;

        $key = (string) ( 7300 + count( $this->lines ) ) ;
        $doc = $init[ Arango::DOC ] ?? [] ;

        $this->lines[ $key ] = [ Schema::_KEY => $key ] ;

        foreach ( is_array( $doc ) ? $doc : [] as $field => $value )
        {
            $this->lines[ $key ][ (string) $field ] = $value ;
        }

        return $this->lines[ $key ] ;
    }

    /**
     * @param array<string, mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $fields = $init[ Arango::QUERY_FIELDS ] ?? null ;

        if ( is_array( $fields ) && array_is_list( $fields ) )
        {
            throw new InvalidArgumentException( 'The fields of a projection are named by their keys, as the collection reads them.' ) ;
        }

        $lines  = $this->matching( $init ) ;
        $limit  = $init[ Arango::LIMIT  ] ?? null ;
        $offset = $init[ Arango::OFFSET ] ?? 0 ;

        usort( $lines , static fn( array $a , array $b ) :int => [ $b[ Schema::START_TIME ] , $b[ Schema::_KEY ] ] <=> [ $a[ Schema::START_TIME ] , $a[ Schema::_KEY ] ] ) ;

        $lines = array_slice( $lines , is_int( $offset ) ? $offset : 0 , is_int( $limit ) ? $limit : null ) ;

        return array_map( static fn( array $line ) :object => (object) $line , $lines ) ;
    }

    /**
     * @param array<string, mixed> $init
     *
     * @return list<mixed>
     */
    public function updateMany( array $init = [] ) :array
    {
        $this->fails() ;
        $this->updates++ ;

        $documents = $init[ Arango::DOCUMENTS ] ?? [] ;
        $documents = is_array( $documents ) ? $documents : [] ;

        foreach ( $documents as $key => $patch )
        {
            foreach ( is_array( $patch ) ? $patch : [] as $field => $value )
            {
                $this->lines[ (string) $key ][ (string) $field ] = $value ;
            }
        }

        return array_values( $documents ) ;
    }

    private function fails() :void
    {
        if ( $this->broken )
        {
            throw new RuntimeException( 'The journal is down.' ) ;
        }
    }

    /**
     * The lines the conditions keep, read from their bind variables.
     *
     * @param array<string, mixed> $init
     *
     * @return list<array<string, mixed>>
     */
    private function matching( array $init ) :array
    {
        $this->fails() ;

        $binds      = $init[ Arango::BINDS ] ?? [] ;
        $binds      = is_array( $binds ) ? $binds : [] ;
        $conditions = $init[ Arango::CONDITIONS ] ?? [] ;
        $first      = is_array( $conditions ) ? ( $conditions[ 0 ] ?? '' ) : '' ;
        $byLink     = is_string( $first ) && str_contains( $first , MediaShareEventField::LINK ) ;
        $byUser     = is_string( $first ) && str_contains( $first , MediaShareEventField::USER ) ;
        $user       = $binds[ MediaShareEvents::BIND_USER  ] ?? null ;
        $types      = $binds[ MediaShareEvents::BIND_TYPES ] ?? null ;
        $key        = $binds[ MediaShareEvents::BIND_KEY   ] ?? null ;
        $before     = $binds[ MediaShareEvents::BIND_BEFORE ] ?? null ;
        $since      = $binds[ MediaShareEvents::BIND_SINCE ] ?? null ;
        $until      = $binds[ MediaShareEvents::BIND_UNTIL ] ?? null ;
        $matched    = [] ;

        foreach ( $this->lines as $line )
        {
            $time      = $line[ Schema::START_TIME ] ;
            $ancestors = $line[ MediaShareEventField::ANCESTORS ] ?? [] ;

            $under = ( $line[ MediaShareEventField::MEDIA ] ?? null ) === $key || ( is_array( $ancestors ) && in_array( $key , $ancestors , true ) ) ;
            $owner = $line[ MediaShareEventField::USER ] ?? null ;
            $sent  = ( $line[ MediaShareEventField::DEPOSIT ] ?? null ) !== null ;

            $kept = match ( true )
            {
                $before !== null => $time < $before && ( $line[ MediaShareEventField::IP ] ?? null ) !== null ,
                $byLink          => ( $line[ MediaShareEventField::LINK ] ?? null ) === $key ,
                $byUser          => $owner === $user && !$sent && $under ,
                default          => is_array( $ancestors ) && in_array( $key , $ancestors , true ) && ( $user === null || $owner !== $user || $sent ) ,
            } ;

            $kept = $kept
                 && ( !is_array( $types ) || in_array( $line[ Schema::ADDITIONAL_TYPE ] ?? null , $types , true ) )
                 && ( $since === null || $time >= $since )
                 && ( $until === null || $time <  $until ) ;

            if ( $kept )
            {
                $matched[] = $line ;
            }
        }

        return $matched ;
    }
}
