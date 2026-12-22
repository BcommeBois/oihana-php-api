<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What the caller may do with a share : the keys of its `can` map, as the routes of the shares serve it.
 *
 * ```json
 * "can" : { "events" : true }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaShareCan
{
    use ConstantsTrait ;

    /**
     * Whether the caller reads the journal of the share (`GET /medias/shares/{id}/events`) : he reads the journal of its
     * object, made the share, or owns the media shared to be seen. Never on a share to a role, nor for its recipient.
     */
    public const string EVENTS = 'events' ;
}
