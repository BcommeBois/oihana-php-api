<?php

namespace tests\oihana\api\medias ;

use Generator ;

use oihana\api\medias\MediaAttacher ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\StreamModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaAttachment ;

use function oihana\api\medias\helpers\mediaBrokenLinkCondition ;
use function oihana\arango\db\functions\document ;
use function oihana\arango\db\operators\notEqual ;

/**
 * The model of the links, in memory : it reads the edges whose start, end, type or property the binds name, the way
 * the links ask for them — and, when the condition of the broken links is given, only those whose start or end is gone ;
 * with that of the uses, only those whose start is there ; a reading that groups them gives their count.
 */
final class MediaLinksModel implements CountModel , DeleteModel , InsertModel , ListModel , StreamModel , UpdateModel
{
    use ReadsDocuments ;

    /**
     * The class of the documents, as `AQL::SCHEMA` gives it to a model ; null : plain objects.
     *
     * @var class-string|null
     */
    public ?string $schema = MediaAttachment::class ;

    /**
     * The edges, by key.
     *
     * @var array<int|string, array<string, mixed>>
     */
    public array $edges = [] ;

    /**
     * The ids of the documents that are gone — resources or media — : the condition of the broken links reads them.
     *
     * @var list<string>
     */
    public array $gone = [] ;

    /**
     * The records of the media, by key : a stream that asks for the media of its links joins them.
     *
     * @var array<int|string, array<string, mixed>>
     */
    public array $medias = [] ;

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

        return $this->document( $edge ) ;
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

        return $this->document( $edge ) ;
    }

    /**
     * Returns the edges the binds name, in the order they were written, with the fields asked.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        if ( isset( $init[ Arango::COLLECT ] ) )
        {
            return $this->grouped() ;
        }

        $binds  = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $broken = in_array( mediaBrokenLinkCondition() , (array) ( $init[ Arango::CONDITIONS ] ?? [] ) , true ) ;
        $kept   = in_array( notEqual( document( 'doc._from' ) , 'null' ) , (array) ( $init[ Arango::CONDITIONS ] ?? [] ) , true ) ;
        $medias = $binds[ MediaAttacher::BIND_MEDIAS ] ?? null ;
        $gone   = $this->gone ;
        $match  =
        [
            MediaAttacher::BIND_FROM     => Schema::_FROM ,
            MediaAttacher::BIND_PROPERTY => 'property' ,
            MediaAttacher::BIND_TO       => Schema::_TO ,
            MediaAttacher::BIND_TYPE     => Schema::ADDITIONAL_TYPE ,
        ] ;

        $edges = array_filter
        (
            $this->edges ,
            static function( array $edge ) use ( $binds , $match , $broken , $gone , $kept , $medias ) :bool
            {
                if ( ( $kept && in_array( $edge[ Schema::_FROM ] ?? null , $gone , true ) ) || ( is_array( $medias ) && !in_array( $edge[ Schema::_TO ] ?? null , $medias , true ) ) )
                {
                    return false ;
                }

                if ( $broken && !in_array( $edge[ Schema::_FROM ] ?? null , $gone , true ) && !in_array( $edge[ Schema::_TO ] ?? null , $gone , true ) )
                {
                    return false ;
                }

                foreach ( $match as $bind => $field )
                {
                    if ( array_key_exists( $bind , $binds ) && !in_array( $edge[ $field ] ?? null , is_array( $binds[ $bind ] ) ? $binds[ $bind ] : [ $binds[ $bind ] ] , true ) )
                    {
                        return false ;
                    }
                }

                return true ;
            }
        ) ;

        $fields = (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ;

        return array_values( array_map( fn( array $edge ) :object => $this->document( $fields === [] ? $edge : array_intersect_key( $edge , $fields ) ) , $edges ) ) ;
    }

    /**
     * Returns the count of the edges of each type and property, as the base groups them : plain rows.
     *
     * @return list<object>
     */
    private function grouped() :array
    {
        $groups = [] ;

        foreach ( $this->edges as $edge )
        {
            $group = json_encode( [ $edge[ Schema::ADDITIONAL_TYPE ] ?? null , $edge[ 'property' ] ?? null ] , JSON_THROW_ON_ERROR ) ;

            $groups[ $group ] ??= (object) [ Schema::ADDITIONAL_TYPE => $edge[ Schema::ADDITIONAL_TYPE ] ?? null , 'property' => $edge[ 'property' ] ?? null , MediaAttacher::COUNT => 0 ] ;
            $groups[ $group ]->{ MediaAttacher::COUNT }++ ;
        }

        return array_values( $groups ) ;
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
     * Returns the edges the binds name, one at a time, each with its media when the reading joins it ; a media gone is null.
     *
     * @param array<mixed> $init
     *
     * @return Generator<int, object>
     */
    public function stream( array $init = [] ) :Generator
    {
        $joined = isset( ( (array) ( $init[ Arango::JOINS ] ?? [] ) )[ 'media' ] ) ;

        foreach ( $this->list( $init ) as $link )
        {
            $to = $link->{ Schema::_TO } ?? null ;

            if ( $joined && is_string( $to ) )
            {
                $link->media = $this->medias[ substr( $to , strlen( 'medias/' ) ) ] ?? null ;
            }

            yield $link ;
        }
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

        return $this->document( $this->edges[ $key ] ) ;
    }
}
