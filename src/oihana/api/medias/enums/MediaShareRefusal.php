<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why a share of the media library is not made or not changed.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaShareRefusal
{
    use ConstantsTrait ;

    /**
     * The object is already shared with the recipient : the share is changed, not made again. A route answers `409`.
     */
    public const string ALREADY_SHARED = 'alreadyShared' ;

    /**
     * The folder holds too much to be downloaded at once. A route answers `413`.
     */
    public const string ARCHIVE_TOO_LARGE = 'archiveTooLarge' ;

    /**
     * The object lies in a closed folder : only the folder itself is shared. A route answers `409`.
     */
    public const string CLOSED = 'closed' ;

    /**
     * What a link says of the files it takes cannot be read : each cap is a whole number from 1, no higher than that of the
     * library, and a link that lets see has none. A route answers `422`.
     */
    public const string DEPOSIT = 'deposit' ;

    /**
     * What a link says of the downloads cannot be read : whether they are let is a boolean, their cap a whole number from
     * 1, and a link that lets none has no cap — one that takes files says nothing of them. A route answers `422`.
     */
    public const string DOWNLOADS = 'downloads' ;

    /**
     * The link counts its downloads : the file is saved, not shown, else reading it would not count. A route answers `403`.
     */
    public const string DOWNLOAD_ONLY = 'downloadOnly' ;

    /**
     * The address of the recipient of a personal link is not one, or a password goes with it ; or a link that takes files
     * has none. A route answers `422`.
     */
    public const string EMAIL = 'email' ;

    /**
     * The link gave all its downloads : it is no longer announced. A route answers `409`.
     */
    public const string EXHAUSTED = 'exhausted' ;

    /**
     * The share has ended : it is no longer announced. A route answers `409`.
     */
    public const string EXPIRED = 'expired' ;

    /**
     * The end of the share cannot be read, is past, or lies beyond the longest a share may last. A route answers `422`.
     */
    public const string EXPIRES = 'expires' ;

    /**
     * The share is the last one that manages a closed folder without an end : it is neither removed, lowered nor
     * bounded. A route answers `409`.
     */
    public const string LAST_MANAGER = 'lastManager' ;

    /**
     * The mail did not leave ; nothing else changed. A route answers `502`.
     */
    public const string MAIL = 'mail' ;

    /**
     * The caller does not manage the folder the link opens. A route answers `403`.
     */
    public const string MANAGE = 'manage' ;

    /**
     * The message of the mail is not a text, is too long, or goes without a mail. A route answers `422`.
     */
    public const string MESSAGE = 'message' ;

    /**
     * The name of a link is not a text, or is too long.
     */
    public const string NAME = 'name' ;

    /**
     * A mail is asked for a share to a role — one is sent to a user only —, or `notify` is not a boolean. A route
     * answers `422`.
     */
    public const string NOTIFY = 'notify' ;

    /**
     * The catalogue of the object does not let its media out by such a link ({@see MediaExternal}), or takes no file by a
     * link ({@see \oihana\api\medias\MediaSecurity::$deposit}).
     */
    public const string NOT_ALLOWED = 'notAllowed' ;

    /**
     * The share exists, but is not made to the caller nor to one of his roles. A route answers `403`, and tells nothing
     * of the share.
     */
    public const string NOT_RECIPIENT = 'notRecipient' ;

    /**
     * The password of a link is not a text, is too short or too long — or, given to open it, is not its own.
     */
    public const string PASSWORD = 'password' ;

    /**
     * The link would have no password, while its catalogue asks one of every link that is not personal
     * ({@see \oihana\api\medias\MediaSecurity::$passwordRequired}). A route answers `422`.
     */
    public const string PASSWORD_REQUIRED = 'passwordRequired' ;

    /**
     * The link opens nothing for now : it is not announced. A route answers `409`.
     */
    public const string PAUSED = 'paused' ;

    /**
     * The recipient is unknown, disabled, or the caller himself. A route answers `422`.
     */
    public const string RECIPIENT = 'recipient' ;

    /**
     * The rights cannot be read : an unknown role, or `allFiles` / `canShare` with another role than contribute. A route
     * answers `422`.
     */
    public const string RIGHTS = 'rights' ;

    /**
     * The role of a link is not one, or a media would take files. A route answers `422`.
     */
    public const string ROLE = 'role' ;

    /**
     * The caller would give more than he holds. A route answers `403`.
     */
    public const string TOO_MUCH = 'tooMuch' ;

    /**
     * Who administers the closed folders without reading them would open one to himself. A route answers `403`.
     */
    public const string SELF = 'self' ;

    /**
     * The media lies in the trash : what is thrown away is not shared. A route answers `409`.
     */
    public const string TRASHED = 'trashed' ;

    /**
     * The library takes no file by a link for now : nothing would examine it. A route answers `503`.
     */
    public const string UNAVAILABLE = 'unavailable' ;

    /**
     * The link lets see, not download — or the browser could only save the file. A route answers `403`.
     */
    public const string VIEW_ONLY = 'viewOnly' ;
}
