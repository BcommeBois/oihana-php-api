<?php

namespace oihana\api\medias\exceptions ;

use RuntimeException ;
use Throwable ;

use oihana\api\medias\enums\MediaStorageRefusal ;

/**
 * A change of a storage refused, though its fields can be read : what a route answers `403` or `409` for, and a
 * command prints.
 *
 * ```php
 * try
 * {
 *     $storages->archive( 'disk' ) ;
 * }
 * catch ( MediaStorageRefusedException $exception )
 * {
 *     $exception->reason ;  // 'inUse'
 *     $exception->storage ; // 'disk'
 * }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\exceptions
 */
class MediaStorageRefusedException extends RuntimeException
{
    /**
     * Creates the refusal.
     *
     * @param string         $reason   Why : a value of {@see MediaStorageRefusal}.
     * @param string         $storage  The key of the storage.
     * @param string         $message  What the refusal says.
     * @param Throwable|null $previous The cause.
     */
    public function __construct
    (
        public readonly string $reason  ,
        public readonly string $storage ,
        string                 $message ,
        ?Throwable             $previous = null
    )
    {
        parent::__construct( $message , 0 , $previous ) ;
    }
}
