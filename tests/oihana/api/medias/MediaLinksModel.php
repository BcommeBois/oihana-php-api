<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaAttacher ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

/**
 * The model of the links, in memory : it reads the edges whose start, end, type or property the binds name, the way
 * the links ask for them.
 */
final class MediaLinksModel implements CountModel , DeleteModel , InsertModel , ListModel , UpdateModel
{
    /**
     * The edges, by key.
     *
     * @var array<int|string, array<string, mixed>>
     */
    public array $edges = [] ;

    /**
     * The next key.
     */
    private int $next = 7000 ;

    /**
     * Counts the edges the binds name.
     *
     * @param array<mixed> $init
     */
    public function count( array $init = [] ) :int
    {
        return count( $this->list( $init ) ) ;
    }

    /**
     * Removes the edge of a key.
     *
     * @param array<mixed> $init
     */
    public function delete( array $init = [] ) :?object
    {
        $key  = $init[ Arango::VALUE ] ?? null ;
        $edge = is_string( $key ) ? ( $this->edges[ $key ] ?? null ) : null ;

        if ( $edge === null )
        {
            return null ;
        }

        unset( $this->edges[ $key ] ) ;

        return (object) $edge ;
    }

    /**
     * Writes an edge, with a key.
     *
     * @param array<mixed> $init
     */
    public function insert( array $init = [] ) :mixed
    {
        $key  = (string) $this->next++ ;
        $edge = [ Schema::_KEY => $key ] ;

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $edge[ (string) $name ] = $value ;
        }

        $this->edges[ $key ] = $edge ;

        return (object) $edge ;
    }

    /**
     * Returns the edges the binds name, in the order they were written.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $binds = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $match =
        [
            MediaAttacher::BIND_FROM     => Schema::_FROM ,
            MediaAttacher::BIND_PROPERTY => 'property' ,
            MediaAttacher::BIND_TO       => Schema::_TO ,
            MediaAttacher::BIND_TYPE     => Schema::ADDITIONAL_TYPE ,
        ] ;

        $edges = array_filter
        (
            $this->edges ,
            static function( array $edge ) use ( $binds , $match ) :bool
            {
                foreach ( $match as $bind => $field )
                {
                    if ( array_key_exists( $bind , $binds ) && ( $edge[ $field ] ?? null ) !== $binds[ $bind ] )
                    {
                        return false ;
                    }
                }

                return true ;
            }
        ) ;

        return array_values( array_map( static fn( array $edge ) :object => (object) $edge , $edges ) ) ;
    }

    /**
     * Returns the edges of a start and a property, by position : their ends and their origins.
     *
     * @return list<string>
     */
    public function order( string $from , string $property ) :array
    {
        $edges = array_filter( $this->edges , static fn( array $edge ) :bool => $edge[ Schema::_FROM ] === $from && $edge[ 'property' ] === $property ) ;

        usort( $edges , static fn( array $a , array $b ) :int => $a[ 'position' ] <=> $b[ 'position' ] ) ;

        return array_map( static fn( array $edge ) :string => ( is_int( $edge[ 'position' ] ) ? $edge[ 'position' ] : -1 ) . ':' . ( is_string( $edge[ Schema::_TO ] ) ? $edge[ Schema::_TO ] : '' ) , $edges ) ;
    }

    /**
     * Changes the fields of the edge of a key.
     *
     * @param array<mixed> $init
     */
    public function update( array $init = [] ) :mixed
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        if ( !is_string( $key ) || !isset( $this->edges[ $key ] ) )
        {
            return null ;
        }

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $this->edges[ $key ][ (string) $name ] = $value ;
        }

        return (object) $this->edges[ $key ] ;
    }
}
