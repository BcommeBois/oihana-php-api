<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What a share of the media library opens : a folder — and all it holds — or one media.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaShareObject
{
    use ConstantsTrait ;

    /**
     * A folder, and everything under it.
     */
    public const string FOLDER = 'folder' ;

    /**
     * One media.
     */
    public const string MEDIA = 'media' ;
}
