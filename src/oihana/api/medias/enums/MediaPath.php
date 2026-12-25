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

    /**
     * The subtitles kept with a video : `POST /medias/{id}/subtitles`, and `DELETE /medias/{id}/subtitles/{inLanguage}`.
     */
    public const string SUBTITLES = '/subtitles' ;

    /**
     * The picture kept with a media that is not an image : `POST` and `DELETE /medias/{id}/thumbnail`.
     */
    public const string THUMBNAIL = '/thumbnail' ;
}
