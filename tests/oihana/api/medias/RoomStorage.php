<?php

namespace tests\oihana\api\medias ;

use oihana\files\storage\DiskStorage ;
use oihana\files\storage\Storage ;
use oihana\files\storage\StorageInventory ;

/**
 * A storage on a disk whose room is set by the test : it stores and reads as a disk, and tells the room it is told.
 */
final class RoomStorage implements Storage , StorageInventory
{
    /**
     * Creates the storage.
     *
     * @param DiskStorage $disk  The disk it stores on.
     * @param int|null    $free  The room it says it has left.
     * @param int|null    $total The size it says its medium has.
     * @param bool        $local Whether it gives the path of its files, as a disk does.
     */
    public function __construct
    (
        private readonly DiskStorage $disk ,
        public ?int                  $free  = null ,
        public ?int                  $total = null ,
        public bool                  $local = true
    )
    {
    }

    public function delete( string $key ) :bool
    {
        return $this->disk->delete( $key ) ;
    }

    public function freeBytes() :?int
    {
        return $this->free ;
    }

    public function has( string $key ) :bool
    {
        return $this->disk->has( $key ) ;
    }

    public function keys() :iterable
    {
        return $this->disk->keys() ;
    }

    public function modified( string $key ) :?int
    {
        return $this->disk->modified( $key ) ;
    }

    public function open( string $key ) :mixed
    {
        return $this->disk->open( $key ) ;
    }

    public function path( string $key ) :?string
    {
        return $this->local ? $this->disk->path( $key ) : null ;
    }

    public function put( string $key , string $file ) :bool
    {
        return $this->disk->put( $key , $file ) ;
    }

    public function size( string $key ) :int
    {
        return $this->disk->size( $key ) ;
    }

    public function totalBytes() :?int
    {
        return $this->total ;
    }
}
