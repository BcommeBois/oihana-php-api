<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Whether a share of the media library still holds.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaShareStatus
{
    use ConstantsTrait ;

    /**
     * The share holds : no end, or an end to come.
     */
    public const string ACTIVE = 'active' ;

    /**
     * The end of the share is past : it opens nothing, and goes with the purge once kept long enough.
     */
    public const string EXPIRED = 'expired' ;
}
