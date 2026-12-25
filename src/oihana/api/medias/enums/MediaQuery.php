<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The parameters of the query of a route of the media library.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaQuery
{
    use ConstantsTrait ;

    /**
     * Whether the caller confirms what would take a media away from the resources that use it :
     * `DELETE /medias/{id}?force=true` ({@see MediaRejection::USED}).
     */
    public const string FORCE = 'force' ;

    /**
     * What is searched in the media : `GET /medias?search=deck`.
     */
    public const string SEARCH = 'search' ;

    /**
     * The named size of the copy to read, on the file of a media : `GET /medias/{id}/content?size=thumb`.
     */
    public const string SIZE = 'size' ;

    /**
     * The order of the media : `GET /links/{token}/medias?sort=-created` ({@see MediaSort}).
     */
    public const string SORT = 'sort' ;

    /**
     * The language of the subtitles to read, on the file of a video : `GET /medias/{id}/content?subtitle=fr`.
     */
    public const string SUBTITLE = 'subtitle' ;

    /**
     * The version of a copy, on the file of a media : `GET /medias/{id}/content?size=thumb&v=3f9a1c2e5b7d4a60` — what
     * makes the copy, so that its address changes with it ({@see \oihana\api\medias\helpers\mediaCopyVersion()}) ; or that
     * of subtitles ({@see \oihana\api\medias\helpers\mediaSubtitleVersion()}).
     */
    public const string VERSION = 'v' ;
}
