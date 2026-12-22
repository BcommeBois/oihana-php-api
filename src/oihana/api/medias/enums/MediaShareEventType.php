<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The kinds of the lines of the journal of the shares ({@see \oihana\api\medias\MediaShareEvents}) : the
 * `additionalType` of each line.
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
     * A file downloaded through a link : its media and its size.
     */
    public const string FILE_DOWNLOADED = 'fileDownloaded' ;

    /**
     * A link opened : read without a password, or with the right password or code. Counted where the link counts its
     * openings.
     */
    public const string LINK_OPENED = 'linkOpened' ;

    /**
     * A wrong password given to a link.
     */
    public const string PASSWORD_REFUSED = 'passwordRefused' ;

    /**
     * The entry of a link closed after too many wrong tries : written once, at the first refusal of the window.
     */
    public const string VISITOR_BLOCKED = 'visitorBlocked' ;
}
