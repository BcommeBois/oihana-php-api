<?php

namespace tests\oihana\api\help ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

/**
 * Searches kept in memory : written once by their key, counted, and listed from a number of searches on, as
 * {@see \oihana\api\help\HelpUnansweredSearches} asks.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
final class HelpSearchesModel extends Documents
{
    /**
     * Creates the model.
     *
     * @param array<string, array<string, mixed>> $rows The searches, by their key.
     */
    public function __construct( public array $rows = [] )
    {
    }

    /**
     * What the last write asked.
     *
     * @var array<array-key, mixed>
     */
    public array $written = [] ;

    /**
     * @param array<array-key, mixed> $init
     */
    public function count( array $init = [] ) :int
    {
        return count( $this->rows ) ;
    }

    /**
     * @param array<array-key, mixed> $init
     */
    public function delete( array $init = [] ) :?object
    {
        $removed = null ;

        foreach( (array) $init[ Arango::VALUE ] as $key )
        {
            $removed = isset( $this->rows[ $key ] ) ? (object) $this->rows[ $key ] : $removed ;

            unset( $this->rows[ $key ] ) ;
        }

        return $removed ;
    }

    /**
     * @param array<array-key, mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $from  = array_values( $init[ Arango::BINDS ] ?? [] )[ 0 ] ?? 0 ;
        $shown = array_filter( $this->rows , static fn( array $row ) :bool => $row[ 'count' ] >= $from ) ;

        return array_values( array_map( static fn( array $row ) :object => (object) array_intersect_key( $row , $init[ Arango::QUERY_FIELDS ] ) , $shown ) ) ;
    }

    /**
     * Writes a search, as the base does with `OLD.count + 1`.
     *
     * @param array<array-key, mixed> $init
     */
    public function upsert( array $init = [] ) :object
    {
        $this->written = $init ;

        $key = $init[ Arango::SEARCH ][ Schema::_KEY ] ;
        $old = $this->rows[ $key ] ?? null ;
        $new = $init[ Arango::INSERT ] ;

        $this->rows[ $key ] = $old === null ? $new : [ ...$new , 'search' => $old[ 'search' ] , 'count' => $old[ 'count' ] + 1 ] ;

        return (object) $this->rows[ $key ] ;
    }
}
