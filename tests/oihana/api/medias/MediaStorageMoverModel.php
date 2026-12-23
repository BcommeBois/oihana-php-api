<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaStorageMover ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

/**
 * The model of the records, in memory, as a move of the files of a storage reads them : the records of a storage, in
 * the trash or not ; the records of a storage that hold a hash ; and the changes it writes.
 */
final class MediaStorageMoverModel implements CountModel , ListModel , UpdateModel
{
    use HoldsFiles ;

    /**
     * The records, by key.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $records = [] ;

    /**
     * The changes written, in order.
     *
     * @var list<array<mixed>>
     */
    public array $updates = [] ;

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
                static fn( array $record ) :bool => self::holds( $record , $binds[ MediaStorageMover::BIND_STORAGE ] ?? null , $binds[ MediaStorageMover::BIND_SHA256 ] ?? null )
            )
        ) ;
    }

    /**
     * Returns the records of a storage, in the trash or not, with the fields asked only.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $binds  = (array) ( $init[ Arango::BINDS        ] ?? [] ) ;
        $fields = (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ;
        $found  = [] ;

        foreach ( $this->records as $key => $record )
        {
            if ( ( $record[ MediaProp::STORAGE ] ?? null ) === ( $binds[ MediaStorageMover::BIND_STORAGE ] ?? null ) )
            {
                $found[] = (object) array_intersect_key( [ Schema::_KEY => (string) $key , ...$record ] , $fields ) ;
            }
        }

        return $found ;
    }

    /**
     * Changes the record of a key.
     *
     * @param array<mixed> $init
     */
    public function update( array $init = [] ) :mixed
    {
        $this->updates[] = $init ;

        $key = (string) ( $init[ Arango::VALUE ] ?? '' ) ;

        $this->records[ $key ] = [ ...( $this->records[ $key ] ?? [] ) , ...(array) ( $init[ Arango::DOC ] ?? [] ) ] ;

        return (object) $this->records[ $key ] ;
    }
}
