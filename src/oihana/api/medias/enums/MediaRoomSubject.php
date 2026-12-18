<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What the room of the media library is measured on : the `@type` of the `object` of a line of the journal
 * ({@see \oihana\api\medias\MediaHistory}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaRoomSubject
{
    use ConstantsTrait ;

    /**
     * A catalogue, its files against its `maxTotalBytes`.
     */
    public const string CATALOGUE = 'MediaCatalogue' ;

    /**
     * A storage, the free room of its disk.
     */
    public const string STORAGE = 'MediaStorage' ;

    /**
     * The copies of a storage, the free room of their disk.
     */
    public const string STORAGE_COPIES = 'MediaStorageCopies' ;
}
