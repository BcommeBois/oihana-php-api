<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What an import does to a storage : what {@see \oihana\api\medias\MediaStorages::import()} returns, by key.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaStorageChange
{
    use ConstantsTrait ;

    /**
     * The storage is not in the base : it is written.
     */
    public const string CREATED = 'created' ;

    /**
     * The storage is in the base as the import gives it : nothing is written.
     */
    public const string UNCHANGED = 'unchanged' ;

    /**
     * The storage is in the base, otherwise : its fields are written.
     */
    public const string UPDATED = 'updated' ;
}
