<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The kinds of the lines of the journal of the shares ({@see \oihana\api\medias\MediaShareEvents}) : the
 * `additionalType` of each line. The visitor of a link writes all of them but {@see FILE_READ} and {@see LINK_SIGNED},
 * which a user writes.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaShareEventType
{
    use ConstantsTrait ;

    /**
     * A folder, or a part of it, downloaded in a zip archive through a link : the files it holds and its size.
     */
    public const string ARCHIVE_DOWNLOADED = 'archiveDownloaded' ;

    /**
     * A wrong code given to a personal link.
     */
    public const string CODE_REFUSED = 'codeRefused' ;

    /**
     * A code sent to the recipient of a personal link.
     */
    public const string CODE_SENT = 'codeSent' ;

    /**
     * A file sent by a link let into its folder : its media, and the user who decided when the examiner could not.
     */
    public const string DEPOSIT_ADMITTED = 'depositAdmitted' ;

    /**
     * A file sent by a link that never enters its folder, and why.
     */
    public const string DEPOSIT_REFUSED = 'depositRefused' ;

    /**
     * A file received by a link, before it is examined, and its size.
     */
    public const string FILE_DEPOSITED = 'fileDeposited' ;

    /**
     * A file downloaded through a link : its media and its size.
     */
    public const string FILE_DOWNLOADED = 'fileDownloaded' ;

    /**
     * A file opened by a user who reads it through the shares alone, or in a closed folder : its original, or the
     * largest copy of an image, and its size.
     */
    public const string FILE_READ = 'fileRead' ;

    /**
     * A link opened : read without a password, or with the right password or code. Counted where the link counts its
     * openings.
     */
    public const string LINK_OPENED = 'linkOpened' ;

    /**
     * A signed link to a file asked by a user who reads it through the shares alone, or in a closed folder : the link
     * opens the file without an account, so its asking is all the journal knows of it.
     */
    public const string LINK_SIGNED = 'linkSigned' ;

    /**
     * A wrong password given to a link.
     */
    public const string PASSWORD_REFUSED = 'passwordRefused' ;

    /**
     * The entry of a link closed after too many wrong tries : written once, at the first refusal of the window.
     */
    public const string VISITOR_BLOCKED = 'visitorBlocked' ;
}
