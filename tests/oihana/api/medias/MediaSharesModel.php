<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\enums\MediaShareField ;
use oihana\api\medias\MediaShares ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaShare ;

/**
 * The model of the shares, in memory : it reads the edges the binds of {@see MediaShares} name — the start, the ends,
 * the shares that still hold, those ended before a date —, the way the shares ask for them. Each edge is written a
 * minute after the one before.
 */
final class MediaSharesModel implements CountModel , DeleteModel , GetModel , InsertModel , ListModel , UpdateModel
{
    use ReadsDocuments ;

    /**
     * The class of the documents, as `AQL::SCHEMA` gives it to a model ; null : plain objects.
     *
     * @var class-string|null
     */
    public ?string $schema = MediaShare::class ;

    /**
     * The edges, by key.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $edges = [] ;

    /**
     * The next key.
     */
    private int $next = 9000 ;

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
     * Removes the edge of a key, or the edges of a list of keys.
     *
     * @param array<mixed> $init
     *
     * @return null|array<object>|object
     */
    public function delete( array $init = [] ) :null|array|object
    {
        $value   = $init[ Arango::VALUE ] ?? null ;
        $removed = [] ;

        foreach ( is_array( $value ) ? $value : [ $value ] as $key )
        {
            if ( is_string( $key ) && isset( $this->edges[ $key ] ) )
            {
                $removed[] = $this->document( $this->edges[ $key ] ) ;
                unset( $this->edges[ $key ] ) ;
            }
        }

        return is_array( $value ) ? $removed : ( $removed[ 0 ] ?? null ) ;
    }

    /**
     * Whether the edge of a key is there.
     *
     * @param array<mixed> $init
     */
    public function exist( array $init = [] ) :bool
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        return is_string( $key ) && isset( $this->edges[ $key ] ) ;
    }

    /**
     * Returns the edge of a key.
     *
     * @param array<mixed> $init
     */
    public function get( array $init = [] ) :mixed
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        return is_string( $key ) && isset( $this->edges[ $key ] ) ? $this->document( $this->edges[ $key ] ) : null ;
    }

    /**
     * Writes an edge, with a key and its dates.
     *
     * @param array<mixed> $init
     */
    public function insert( array $init = [] ) :mixed
    {
        $key  = (string) $this->next++ ;
        $date = sprintf( '2027-01-12T08:%02d:00.000Z' , $this->next - 9000 ) ;
        $edge = [ Schema::_KEY => $key , Schema::CREATED => $date , Schema::MODIFIED => $date ] ;

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $edge[ (string) $name ] = $value ;
        }

        $this->edges[ $key ] = $edge ;

        return $this->document( $edge ) ;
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
        $limit = $init[ Arango::LIMIT ] ?? null ;
        $found = [] ;

        foreach ( $this->edges as $edge )
        {
            $expires = $edge[ MediaShareField::EXPIRES ] ?? null ;
            $expires = is_string( $expires ) ? strtotime( $expires ) : null ;

            $kept = match ( true )
            {
                array_key_exists( MediaShares::BIND_FROM , $binds ) && !in_array( $edge[ Schema::_FROM ] ?? null , (array) $binds[ MediaShares::BIND_FROM ] , true )  => false ,
                array_key_exists( MediaShares::BIND_TO   , $binds ) && !in_array( $edge[ Schema::_TO ] ?? null , (array) $binds[ MediaShares::BIND_TO ] , true )      => false ,
                array_key_exists( MediaShares::BIND_NOW  , $binds ) && $expires !== null && $expires <= strtotime( (string) $binds[ MediaShares::BIND_NOW ] )         => false ,
                array_key_exists( MediaShares::BIND_BEFORE , $binds ) && ( $expires === null || $expires >= strtotime( (string) $binds[ MediaShares::BIND_BEFORE ] ) ) => false ,
                default => true ,
            } ;

            if ( $kept )
            {
                $found[] = $this->document( $edge ) ;
            }
        }

        return is_int( $limit ) ? array_slice( $found , 0 , $limit ) : $found ;
    }

    /**
     * Changes the edge of a key.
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

        return $this->document( $this->edges[ $key ] ) ;
    }
}
