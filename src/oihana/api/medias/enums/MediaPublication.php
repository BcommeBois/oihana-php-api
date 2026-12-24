<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What the publication of a media gives now : the `publication` of a record, of a filter and of a count
 * ({@see \oihana\api\medias\helpers\mediaPublication()}). It is worked out, never stored.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaPublication
{
    use ConstantsTrait ;

    /**
     * The media is not published.
     */
    public const string NONE = 'none' ;

    /**
     * The media is published, and is not read without a token : its catalogue is not public, it lies in a closed folder
     * or in the trash, its rights of use have ended, or the API does not keep its file.
     */
    public const string PAUSED = 'paused' ;

    /**
     * The media is published, and read without a token ({@see \oihana\api\medias\helpers\mediaIsPublic()}).
     */
    public const string PUBLIC = 'public' ;
}
