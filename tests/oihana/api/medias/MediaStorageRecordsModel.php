<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaStorages ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\ListModel ;

/**
 * The records of the media as {@see MediaStorages} reads them, in memory : how many records each storage keeps, and
 * their bytes.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
final class MediaStorageRecordsModel implements CountModel , ListModel
{
    /**
     * The bytes the records of each storage weigh, by key.
     *
     * @var array<string, int>
     */
    public array $bytes = [] ;

    /**
     * How many records each storage keeps, by key.
     *
     * @var array<string, int>
     */
    public array $counts = [] ;

    /**
     * Counts the records of the storage bound in {@see MediaStorages::BIND_STORAGE}.
     *
     * @param array<mixed> $init
     */
    public function count( array $init = [] ) :int
    {
        $binds = $init[ Arango::BINDS ] ?? [] ;
        $key   = is_array( $binds ) ? ( $binds[ MediaStorages::BIND_STORAGE ] ?? null ) : null ;

        return is_string( $key ) ? ( $this->counts[ $key ] ?? 0 ) : 0 ;
    }

    /**
     * Returns the rows a grouping by storage gives.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $rows = [] ;

        foreach ( $this->counts as $key => $count )
        {
            $rows[] = (object)
            [
                MediaProp::STORAGE   => $key ,
                MediaStorages::COUNT => $count ,
                MediaStorages::BYTES => $this->bytes[ $key ] ?? 0 ,
            ] ;
        }

        return $rows ;
    }
}
