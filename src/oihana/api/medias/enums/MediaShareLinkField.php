<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The properties of a share link ({@see \oihana\api\medias\MediaShareLinks}), as it is kept, as it is served to who
 * made it, and as it is served to who opens it.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaShareLinkField
{
    use ConstantsTrait ;

    /**
     * What downloading the whole folder read would give, with the keys of {@see MediaArchiveField}.
     */
    public const string ARCHIVE = 'archive' ;

    /**
     * How many bytes were deposited through the link ; null for a link that takes no file.
     */
    public const string BYTES = 'bytes' ;

    /**
     * How many bytes the link still takes, for who opens it.
     */
    public const string BYTES_LEFT = 'bytesLeft' ;

    /**
     * Whether what the link opens may be downloaded ; else it is only seen.
     */
    public const string CAN_DOWNLOAD = 'canDownload' ;

    /**
     * Whether who reads the link may resume it : it is personal, paused for {@see MediaSharePause::CLOSED_AGAIN} or
     * {@see MediaSharePause::NOT_MANAGER}, and they manage its closed folder.
     */
    public const string CAN_RESUME = 'canResume' ;

    /**
     * The closing of the folder the link was let into ({@see MediaProp::CLOSED_DATE}) : another closing pauses it. It is
     * never served.
     */
    public const string CLOSED_DATE = MediaProp::CLOSED_DATE ;

    /**
     * The code that opens a personal link, as its recipient types it. It is never kept.
     */
    public const string CODE = 'code' ;

    /**
     * Whether the link asks for a code sent by mail, for who opens it.
     */
    public const string CODE_REQUIRED = 'codeRequired' ;

    /**
     * How many files were downloaded through the link.
     */
    public const string DOWNLOADS = 'downloads' ;

    /**
     * How many downloads the link still gives, for who opens it ; null without a cap.
     */
    public const string DOWNLOADS_LEFT = 'downloadsLeft' ;

    /**
     * The address of the recipient of a personal link, who opens it with a code sent there ; null for a link anyone who
     * holds its address opens. Served whole to who made the link, partly hidden to who opens it.
     */
    public const string EMAIL = 'email' ;

    /**
     * The end of the link : it always has one.
     */
    public const string EXPIRES = MediaShareField::EXPIRES ;

    /**
     * How many files were deposited through the link ; null for a link that takes none.
     */
    public const string FILES = 'files' ;

    /**
     * How many files the link still takes, for who opens it.
     */
    public const string FILES_LEFT = 'filesLeft' ;

    /**
     * The folder read through the link, with its path from the folder of the link.
     */
    public const string FOLDER = 'folder' ;

    /**
     * The folders that lie in the folder read.
     */
    public const string FOLDERS = 'folders' ;

    /**
     * Whether the link asks for a password, for who made it. The password itself is never served.
     */
    public const string HAS_PASSWORD = 'hasPassword' ;

    /**
     * The date a mail was last asked for the link, before it left.
     */
    public const string MAIL_ASKED = MediaShareField::MAIL_ASKED ;

    /**
     * What became of the last mail of the link, one of {@see MediaShareMailStatus} ; null when none was asked.
     */
    public const string MAIL_STATUS = MediaShareField::MAIL_STATUS ;

    /**
     * The date the link was last opened ; null when it never was.
     */
    public const string LAST_OPENED = 'lastOpened' ;

    /**
     * The largest file the link takes, in bytes, for who opens it.
     */
    public const string MAX_BYTES = MediaConfig::MAX_BYTES ;

    /**
     * The most downloads the link gives ; null without a cap.
     */
    public const string MAX_DOWNLOADS = 'maxDownloads' ;

    /**
     * The most files the link takes ; null for a link that takes none.
     */
    public const string MAX_FILES = 'maxFiles' ;

    /**
     * The most bytes the link takes, all its files together ; null for a link that takes none.
     */
    public const string MAX_TOTAL_BYTES = 'maxTotalBytes' ;

    /**
     * The types of file the link takes, for who opens it : those of the catalogue.
     */
    public const string MIME_TYPES = MediaConfig::MIME_TYPES ;

    /**
     * The date the last mail of the link left.
     */
    public const string NOTIFIED = MediaShareField::NOTIFIED ;

    /**
     * The object the link opens : kept as its key, served with its type, its key and its name.
     */
    public const string OBJECT = MediaShareField::OBJECT ;

    /**
     * How many times the link was opened.
     */
    public const string OPENED = 'opened' ;

    /**
     * The proof that the password was given, for the readings that follow.
     */
    public const string PASS = 'pass' ;

    /**
     * The password : given as a text, kept as its hash only.
     */
    public const string PASSWORD = 'password' ;

    /**
     * Whether the link asks for a password, for who opens it.
     */
    public const string PASSWORD_REQUIRED = 'passwordRequired' ;

    /**
     * The path of a folder, from the folder of the link downwards.
     */
    public const string PATH = 'path' ;

    /**
     * Why the link is paused, one of {@see MediaSharePause} ; null when it is not. Served to who governs the link, never
     * to who opens it.
     */
    public const string PAUSE_REASON = 'pauseReason' ;

    /**
     * The seconds before another code may be asked for.
     */
    public const string RETRY_AFTER = 'retryAfter' ;

    /**
     * What the link gives : {@see MediaShareRole::VIEW}, to see what it opens, or {@see MediaShareRole::DEPOSIT}, to send
     * files into the folder without seeing any. A link that says nothing lets see. It never changes.
     */
    public const string ROLE = MediaShareField::ROLE ;

    /**
     * What makes the address of the link its own : drawn at random, and drawn again to give it a new address. Without
     * the secret of the configuration it opens nothing ; it is never served.
     */
    public const string SALT = 'salt' ;

    /**
     * The state of the link, one of {@see MediaShareStatus}.
     */
    public const string STATUS = MediaShareField::STATUS ;

    /**
     * The token of the link, the last part of its address.
     */
    public const string TOKEN = 'token' ;

    /**
     * How long the code sent lives, in seconds.
     */
    public const string TTL = 'ttl' ;

    /**
     * Whether the file of a media is shown in the page, by its address without `download=1`.
     */
    public const string VIEWABLE = 'viewable' ;

    /**
     * The user who answers for a link to a closed folder : who made it there, or resumed it last. The link opens while
     * they manage the folder. Kept as the key of the user ; served to who governs the link as a join, as the `author`, and
     * null for a link whose object lies in no closed folder.
     */
    public const string VOUCHED_BY = 'vouchedBy' ;
}
