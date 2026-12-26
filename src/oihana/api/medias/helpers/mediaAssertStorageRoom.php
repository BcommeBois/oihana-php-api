<?php

namespace oihana\api\medias\helpers ;

use oihana\api\medias\MediaRoomAlerter ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\files\exceptions\StorageException ;
use oihana\files\storage\StorageInventory ;

use function oihana\files\formatFileSize ;

/**
 * Refuses a file that would leave a storage with less room than it keeps free, its `minFreeBytes`
 * ({@see Storages::minFreeBytes()}).
 *
 * A file the storage already holds takes no more room : it is never refused. Neither is a file of a storage that keeps
 * nothing free, or cannot tell the room it has left.
 *
 * ```php
 * mediaAssertStorageRoom( $storages , 'disk' , 'files' , $sha256 , 51272 , $alerter ) ;
 * ```
 *
 * @param Storages              $storages  The storages.
 * @param string                $storage   The key of the storage.
 * @param string                $catalogue The key of the catalogue the file is for, named by the refusal.
 * @param string                $sha256    The hash of the file.
 * @param int                   $size      The size of the file, in bytes.
 * @param MediaRoomAlerter|null $alerter   Told of the refusal, to email the team ; null : only the caller knows.
 * @param int                   $pending   The bytes that enter the storage before the file, and are not there yet.
 *
 * @return void
 *
 * @throws MediaRejectedException When there is no room for the file : {@see MediaRejection::STORAGE_FULL}.
 * @throws StorageException       When the storage cannot be read.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\helpers
 */
function mediaAssertStorageRoom( Storages $storages , string $storage , string $catalogue , string $sha256 , int $size , ?MediaRoomAlerter $alerter = null , int $pending = 0 ) :void
{
    $files        = $storages->get( $storage ) ;
    $minFreeBytes = $storages->minFreeBytes( $storage ) ;

    if ( $minFreeBytes === null || !$files instanceof StorageInventory || $files->has( $sha256 ) )
    {
        return ;
    }

    $free = $files->freeBytes() ;

    if ( $free === null )
    {
        return ;
    }

    $free = max( 0 , $free - $pending ) ;

    if ( $free - $size >= $minFreeBytes )
    {
        return ;
    }

    $alerter?->refusedStorage( $storage , $free , $minFreeBytes ) ;

    throw new MediaRejectedException
    (
        MediaRejection::STORAGE_FULL ,
        $catalogue ,
        sprintf
        (
            'The storage "%s" of the catalogue "%s" has %s left, and keeps %s free : the file of %s does not fit.' ,
            $storage ,
            $catalogue ,
            formatFileSize( $free ) ,
            formatFileSize( $minFreeBytes ) ,
            formatFileSize( $size )
        )
    ) ;
}
