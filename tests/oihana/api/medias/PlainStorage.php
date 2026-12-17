<?php

namespace tests\oihana\api\medias ;

use oihana\files\storage\DiskStorage ;
use oihana\files\storage\Storage ;

/**
 * A storage that neither lists nor measures itself, as an object storage without a listing : it stores on a disk, and
 * is a {@see Storage} only.
 */
final readonly class PlainStorage implements Storage
{
    /**
     * Creates the storage.
     *
     * @param DiskStorage $disk The disk it stores on.
     */
    public function __construct( private DiskStorage $disk )
    {
    }

    public function delete( string $key ) :bool
    {
        return $this->disk->delete( $key ) ;
    }

    public function has( string $key ) :bool
    {
        return $this->disk->has( $key ) ;
    }

    public function open( string $key ) :mixed
    {
        return $this->disk->open( $key ) ;
    }

    public function path( string $key ) :?string
    {
        return $this->disk->path( $key ) ;
    }

    public function put( string $key , string $file ) :bool
    {
        return $this->disk->put( $key , $file ) ;
    }

    public function size( string $key ) :int
    {
        return $this->disk->size( $key ) ;
    }
}
