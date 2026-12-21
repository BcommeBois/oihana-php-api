<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What the caller may do with a media : the keys of its `can` map, as the routes of the media serve it.
 *
 * ```json
 * "can" : { "update" : true , "trash" : true , "restore" : false , "purge" : false , "share" : true , "link" : true }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCan
{
    use ConstantsTrait ;

    /**
     * Whether the caller may make a signed link to its file : a hosted media he reads.
     */
    public const string LINK = 'link' ;

    /**
     * Whether the caller may delete it for good : a media of the trash, and the capability `manage.<key>`.
     */
    public const string PURGE = 'purge' ;

    /**
     * Whether the caller may take it out of the trash : a media of the trash, and the capability `manage.<key>`.
     */
    public const string RESTORE = 'restore' ;

    /**
     * Whether the caller may share it : the capability `manage.<key>`, or its owner.
     */
    public const string SHARE = 'share' ;

    /**
     * Whether the caller makes a personal share link to the media, opened by a code sent to its recipient.
     */
    public const string SHARE_CODE = 'shareCode' ;

    /**
     * Whether the caller makes a share link to the media.
     */
    public const string SHARE_LINK = 'shareLink' ;

    /**
     * Whether the caller may throw it in the trash : a media out of the trash, and the capability `manage.<key>`.
     */
    public const string TRASH = 'trash' ;

    /**
     * Whether the caller may change its record : a media out of the trash, and the capability `manage.<key>`.
     */
    public const string UPDATE = 'update' ;
}
