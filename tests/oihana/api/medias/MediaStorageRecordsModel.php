<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaStorages ;
use oihana\arango\db\enums\AQL ;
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
     * The aggregate of the last grouping by storage, as {@see MediaStorages::usage()} asks it.
     *
     * @var array<mixed>
     */
    public array $aggregate = [] ;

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
     * How many records of each storage are in the trash, by key.
     *
     * @var array<string, int>
     */
    public array $trash = [] ;

    /**
     * The bytes the records of each storage in the trash weigh, by key.
     *
     * @var array<string, int>
     */
    public array $trashBytes = [] ;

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
        $collect         = $init[ Arango::COLLECT ] ?? [] ;
        $aggregate       = is_array( $collect ) ? ( $collect[ AQL::AGGREGATE ] ?? [] ) : [] ;
        $this->aggregate = is_array( $aggregate ) ? $aggregate : [] ;

        $rows = [] ;

        foreach ( $this->counts as $key => $count )
        {
            $rows[] = (object)
            [
                MediaProp::STORAGE         => $key ,
                MediaStorages::COUNT       => $count ,
                MediaStorages::TRASH       => $this->trash[ $key ] ?? 0 ,
                MediaStorages::BYTES       => $this->bytes[ $key ] ?? 0 ,
                MediaStorages::TRASH_BYTES => $this->trashBytes[ $key ] ?? 0 ,
            ] ;
        }

        return $rows ;
    }
}
