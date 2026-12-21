<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaShares ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

/**
 * The documents of a type of end of a share, in memory — folders, media, users or roles — ; and, given edges, the roles
 * of the users : the list reads the edges whose start {@see MediaShares::BIND_MEMBER} names.
 */
final class MediaShareEndsModel implements GetModel , ListModel
{
    /**
     * Creates the documents.
     *
     * @param array<array<string, mixed>> $documents The documents, by key.
     * @param list<array<string, string>>         $edges     The edges, each a start and an end.
     */
    public function __construct
    (
        public array $documents = [] ,
        public array $edges     = []
    )
    {
    }

    /**
     * Whether the document of a key is there.
     *
     * @param array<mixed> $init
     */
    public function exist( array $init = [] ) :bool
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        return is_string( $key ) && isset( $this->documents[ $key ] ) ;
    }

    /**
     * Returns the document of a key, with its key — or, asked by another property, the first that holds the value.
     *
     * @param array<mixed> $init
     */
    public function get( array $init = [] ) :mixed
    {
        $key      = $init[ Arango::VALUE ] ?? null ;
        $property = $init[ Arango::KEY ] ?? Schema::_KEY ;

        if ( is_string( $property ) && $property !== Schema::_KEY )
        {
            $key = array_find_key( $this->documents , static fn( array $document ) :bool => ( $document[ $property ] ?? null ) === $key ) ;
            $key = $key === null ? null : (string) $key ;
        }

        return is_string( $key ) && isset( $this->documents[ $key ] ) ? (object) [ Schema::_KEY => $key , ...$this->documents[ $key ] ] : null ;
    }

    /**
     * Returns the edges whose start the binds name.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $member = ( (array) ( $init[ Arango::BINDS ] ?? [] ) )[ MediaShares::BIND_MEMBER ] ?? null ;

        return array_values
        (
            array_map
            (
                static fn( array $edge ) :object => (object) $edge ,
                array_filter( $this->edges , static fn( array $edge ) :bool => ( $edge[ Schema::_FROM ] ?? null ) === $member )
            )
        ) ;
    }
}
