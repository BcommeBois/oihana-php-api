<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields of a share of the media library — an edge from a folder or a media to a user or a role — and of the body
 * that makes one.
 *
 * Stored on the edge :
 *
 * ```json
 * {
 *     "_from"     : "medias_folders/200" ,
 *     "_to"       : "users/4711" ,
 *     "catalogue" : "posters" ,
 *     "role"      : "view" ,
 *     "allFiles"  : false ,
 *     "canShare"  : false ,
 *     "expires"   : null ,
 *     "author"    : "1203"
 * }
 * ```
 *
 * Served, the ends are named — `object` and `recipient`, each with its `type` —, and the share says whether it still
 * holds (`status`). A body names its recipient by `recipientType` and `recipient`.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaShareField
{
    use ConstantsTrait ;

    /**
     * Contribute only : the recipient changes every file of the object, not only those he sent. A boolean.
     */
    public const string ALL_FILES = 'allFiles' ;

    /**
     * Contribute only : the recipient may share the object in turn. A boolean.
     */
    public const string CAN_SHARE = 'canShare' ;

    /**
     * The date the share ends, or null for none.
     */
    public const string EXPIRES = 'expires' ;

    /**
     * The date the last mail left waiting for the response was asked, in UTC. Stored, never served.
     */
    public const string MAIL_ASKED = 'mailAsked' ;

    /**
     * What became of the last mail asked, one of {@see MediaShareMailStatus} ; null when none was.
     */
    public const string MAIL_STATUS = 'mailStatus' ;

    /**
     * In a body : the text the mail of the share carries, 500 characters at most. Never stored.
     */
    public const string MESSAGE = 'message' ;

    /**
     * The date the last mail of the share left, in UTC ; null when none did.
     */
    public const string NOTIFIED = 'notified' ;

    /**
     * In a body : whether a mail tells the recipient — a user — of the share. A boolean, false by default.
     */
    public const string NOTIFY = 'notify' ;

    /**
     * The object shared, as it is served : its type ({@see MediaShareObject}), its key, its name.
     */
    public const string OBJECT = 'object' ;

    /**
     * Who receives the share : the key of a user or of a role in a body ; served, its type, its key and its name.
     */
    public const string RECIPIENT = 'recipient' ;

    /**
     * The type of the recipient in a body, one of {@see MediaShareRecipient}.
     */
    public const string RECIPIENT_TYPE = 'recipientType' ;

    /**
     * What the recipient may do, one of {@see MediaShareRole}.
     */
    public const string ROLE = 'role' ;

    /**
     * Whether a share still holds, one of {@see MediaShareStatus}. Served, never stored.
     */
    public const string STATUS = 'status' ;

    /**
     * The type of an end of a share, as it is served.
     */
    public const string TYPE = 'type' ;
}
