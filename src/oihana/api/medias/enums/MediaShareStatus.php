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
     * The link gave all the downloads it may give : it opens nothing, until its cap is raised.
     */
    public const string EXHAUSTED = 'exhausted' ;

    /**
     * The end of the share is past : it opens nothing, and goes with the purge once kept long enough.
     */
    public const string EXPIRED = 'expired' ;

    /**
     * The share is kept but opens nothing : its object lies in a closed folder, which is open only to the users it is
     * shared with itself. It opens again once the folder is opened, or the object put elsewhere.
     */
    public const string PAUSED = 'paused' ;
}
