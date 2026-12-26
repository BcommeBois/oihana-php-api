<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\files\storage\DiskStorage ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\api\medias\RoomStorage ;

use function oihana\api\medias\helpers\mediaAssertStorageRoom ;
use function oihana\files\deleteDirectory ;

/**
 * The room a storage keeps free, before a file enters it.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaAssertStorageRoom' )]
final class MediaAssertStorageRoomTest extends TestCase
{
    /**
     * The hash of a file the storage does not hold.
     */
    private const string UNKNOWN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' ;

    /**
     * The files of the test.
     */
    private string $directory ;

    /**
     * The storage, with the room the test gives it.
     */
    private RoomStorage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-storage-room-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory , 0700 , true ) ;

        $this->storage = new RoomStorage( new DiskStorage( $this->directory ) , free : 1000 ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Whether a file enters.
     */
    private function enters( int $size , ?int $minFreeBytes = 400 , string $sha256 = self::UNKNOWN ) :bool
    {
        $storages = new Storages( [ 'disk' => $this->storage ] , minFreeBytes : $minFreeBytes === null ? [] : [ 'disk' => $minFreeBytes ] ) ;

        try
        {
            mediaAssertStorageRoom( $storages , 'disk' , 'files' , $sha256 , $size ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( [ MediaRejection::STORAGE_FULL , 'files' ] , [ $rejection->reason , $rejection->catalogue ] ) ;
            return false ;
        }

        return true ;
    }

    public function testAFileEntersUntilTheRoomKeptFree() :void
    {
        $this->assertTrue( $this->enters( 600 ) , 'exactly the room left' ) ;
        $this->assertFalse( $this->enters( 601 ) ) ;
    }

    public function testTheFilesThatEnterBeforeTakeTheirRoom() :void
    {
        $storages = new Storages( [ 'disk' => $this->storage ] , minFreeBytes : [ 'disk' => 400 ] ) ;

        mediaAssertStorageRoom( $storages , 'disk' , 'files' , self::UNKNOWN , 500 , pending : 100 ) ;

        $this->expectException( MediaRejectedException::class ) ;
        $this->expectExceptionMessage( 'has 899 B left' ) ;

        mediaAssertStorageRoom( $storages , 'disk' , 'files' , self::UNKNOWN , 500 , pending : 101 ) ;
    }

    public function testAStorageThatKeepsNothingFreeOrCannotTellItsRoomRefusesNothing() :void
    {
        $this->assertTrue( $this->enters( 5000 , null ) ) ;

        $this->storage->free = null ;

        $this->assertTrue( $this->enters( 5000 ) ) ;
    }

    public function testAFileTheStorageHoldsTakesNoMoreRoom() :void
    {
        $file   = $this->directory . '/note.txt' ;
        $sha256 = hash( 'sha256' , 'a note' ) ;

        file_put_contents( $file , 'a note' ) ;

        $this->storage->put( $sha256 , $file ) ;

        $this->assertTrue( $this->enters( 5000 , sha256 : $sha256 ) ) ;
    }
}
