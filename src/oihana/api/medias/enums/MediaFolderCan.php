<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What the caller may do with a folder : the keys of its `can` map, as the routes of the folders serve it.
 *
 * ```json
 * "can" : { "upload" : true , "create" : false , "update" : false , "delete" : false , "share" : false , "close" : false , "events" : false }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaFolderCan
{
    use ConstantsTrait ;

    /**
     * Whether the caller may close it, or open it again : the capability `manage.<key>` — and, in a closed folder, a
     * share that manages it. A service (M2M) never does. An open folder is never closed in a catalogue whose security
     * keeps its folders open ({@see \oihana\api\medias\MediaSecurity::$closedFolders}).
     */
    public const string CLOSE = 'close' ;

    /**
     * Whether the caller may make a folder in it : the capability `manage.<key>`.
     */
    public const string CREATE = 'create' ;

    /**
     * Whether the caller may make a closed folder in it : he may close a folder here ({@see self::CLOSE}), and the
     * security of the catalogue lets its folders be closed ({@see \oihana\api\medias\MediaSecurity::$closedFolders}).
     */
    public const string CREATE_CLOSED = 'createClosed' ;

    /**
     * Whether the caller may delete it, once empty : the capability `manage.<key>`.
     */
    public const string DELETE = 'delete' ;

    /**
     * Whether the caller reads the files sent into it by the share links and that are not in it yet, lets them in or removes
     * them (`GET /medias/folders/{id}/deposits`) : as {@see self::EVENTS}, when the library takes files by a share link.
     */
    public const string DEPOSITS = 'deposits' ;

    /**
     * Whether the caller reads the journal of the share links of the folder and of what it holds
     * (`GET /medias/folders/{id}/events`) : the capability `manage.<key>` outside a closed folder, or a share that
     * manages the folder. The administrator of the closed folders reads it on each closed folder he lists.
     */
    public const string EVENTS = 'events' ;

    /**
     * Whether the caller may share it : the capability `manage.<key>`.
     */
    public const string SHARE = 'share' ;

    /**
     * Whether the caller makes a personal share link to the folder, opened by a code sent to its recipient.
     */
    public const string SHARE_CODE = 'shareCode' ;

    /**
     * Whether the caller makes a personal share link that takes files into the folder : he shares it, sends files into it,
     * and the security of its catalogue lets it ({@see \oihana\api\medias\MediaSecurity::$deposit}).
     */
    public const string SHARE_DEPOSIT = 'shareDeposit' ;

    /**
     * Whether the caller makes a share link to the folder.
     */
    public const string SHARE_LINK = 'shareLink' ;

    /**
     * Whether the caller may rename it or move it : the capability `manage.<key>`.
     */
    public const string UPDATE = 'update' ;

    /**
     * Whether the caller may send a file in it : the capability `upload.<key>`, on an active catalogue — and `publish.<key>`
     * too, on a catalogue that publishes its files as soon as they enter (`autoPublish`), but in a closed folder, where
     * nothing is published.
     */
    public const string UPLOAD = 'upload' ;
}
