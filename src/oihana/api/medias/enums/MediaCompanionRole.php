<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What a file kept with a media is for ({@see \oihana\api\medias\MediaCompanion}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCompanionRole
{
    use ConstantsTrait ;

    /**
     * The subtitles of a video in a language : a WebVTT, one for each language.
     */
    public const string SUBTITLE = 'subtitle' ;

    /**
     * The picture that shows a media which is not an image : the first page of a PDF, a moment of a video.
     */
    public const string THUMBNAIL = 'thumbnail' ;
}
