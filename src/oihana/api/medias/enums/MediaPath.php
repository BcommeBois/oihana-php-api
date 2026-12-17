<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The ends of the addresses of a media, written after its key : `/medias/42` + {@see self::CONTENT} is the address of
 * its file.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaPath
{
    use ConstantsTrait ;

    /**
     * The file of a media, under the rule of reading : `GET /medias/{id}/content`.
     */
    public const string CONTENT = '/content' ;
}
