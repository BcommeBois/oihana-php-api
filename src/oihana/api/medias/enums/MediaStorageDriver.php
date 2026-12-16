<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The drivers a storage of the configuration may name.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaStorageDriver
{
    use ConstantsTrait ;

    /**
     * A local disk : {@see \oihana\files\storage\DiskStorage}.
     */
    public const string DISK = 'disk' ;
}
