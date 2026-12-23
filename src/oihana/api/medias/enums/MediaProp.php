<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

use xyz\oihana\schema\constants\traits\medias\MediaFolderTrait ;
use xyz\oihana\schema\constants\traits\medias\MediaRecordTrait ;

/**
 * The properties of a media and of a folder that schema.org does not name.
 *
 * Their names come from the constants of the classes that declare them, {@see \xyz\oihana\schema\medias\MediaObject}
 * and {@see \xyz\oihana\schema\medias\MediaFolder} : each name is written once. This class adds what a request gives
 * and no record holds.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaProp
{
    use ConstantsTrait   ,
        MediaFolderTrait ,
        MediaRecordTrait ;

    /**
     * Whether a media is published — the field of a change (`PATCH /medias/{id}`), `true` or `false`, never stored :
     * publishing writes `datePublished` and {@see self::PUBLISHED_BY}, unpublishing removes them.
     */
    public const string PUBLISHED = 'published' ;
}
