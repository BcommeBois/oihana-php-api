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
     * The named size of the copy to read, on the file of a media : `GET /medias/{id}/content?size=thumb`.
     */
    public const string SIZE = 'size' ;
}
