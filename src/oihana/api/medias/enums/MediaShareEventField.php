<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields of a line of the journal of the shares ({@see \oihana\api\medias\MediaShareEvents}), stored or served, and
 * the filters of its routes.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaShareEventField
{
    use ConstantsTrait ;

    /**
     * The keys of the folders above what the line is about, and the folder itself : what the journal of a folder reads.
     */
    public const string ANCESTORS = 'ancestors' ;

    /**
     * The wrong tries a link took before its entry was closed.
     */
    public const string ATTEMPTS = 'attempts' ;

    /**
     * The size of what was sent, in bytes ; null when it is not known.
     */
    public const string BYTES = 'bytes' ;

    /**
     * The key of the catalogue.
     */
    public const string CATALOGUE = 'catalogue' ;

    /**
     * The files an archive holds.
     */
    public const string FILES = 'files' ;

    /**
     * The key of the folder the line is about, or of the one that holds its media.
     */
    public const string FOLDER = 'folder' ;

    /**
     * The address of the visitor, erased before the line ({@see \oihana\api\medias\MediaShareEvents::forget()}).
     */
    public const string IP = 'ip' ;

    /**
     * The key of the link.
     */
    public const string LINK = 'link' ;

    /**
     * The key of the media.
     */
    public const string MEDIA = 'media' ;

    /**
     * The filter of the lines written since a moment, included.
     */
    public const string SINCE = 'since' ;

    /**
     * The moment of a line, served.
     */
    public const string TIME = 'time' ;

    /**
     * The kind of a line, served ; the filter of the kinds, separated by commas.
     */
    public const string TYPE = 'type' ;

    /**
     * The filter of the lines written before a moment, excluded.
     */
    public const string UNTIL = 'until' ;

    /**
     * The user a line is about : the `_key` of who read a file or asked a signed link ; served with its names.
     */
    public const string USER = 'user' ;
}
