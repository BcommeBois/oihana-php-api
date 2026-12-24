<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys of the security of a catalogue ({@see \oihana\api\medias\MediaSecurity}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaSecurityField
{
    use ConstantsTrait ;

    /**
     * Whether the share links of the catalogue may let download what they open ; true by default. When false, every link
     * of the catalogue only lets see, whatever it says.
     */
    public const string CAN_DOWNLOAD = 'canDownload' ;

    /**
     * Whether a folder of the catalogue may be closed ; true by default. When false, no folder is made closed, nor closed
     * — those already closed stay so, and may be opened.
     */
    public const string CLOSED_FOLDERS = 'closedFolders' ;

    /**
     * Whether a share link may take files into a folder of the catalogue ; false by default. It is apart from
     * {@see self::EXTERNAL} : such a link lets nothing out. A closed folder asks for {@see MediaExternal::CLOSED} too.
     */
    public const string DEPOSIT = 'deposit' ;

    /**
     * The ways out the catalogue lets, a list of {@see MediaExternal} ; none by default.
     */
    public const string EXTERNAL = 'external' ;

    /**
     * The most days a share with someone without an account lasts ; null for the one of the configuration.
     */
    public const string MAX_EXPIRES = 'maxExpires' ;

    /**
     * Whether the others who manage a closed folder are told by mail when a link to it is made, or resumed ; false by
     * default.
     */
    public const string NOTIFY_MANAGERS = 'notifyManagers' ;

    /**
     * Whether a share link of the catalogue that is not personal must have a password ; false by default. A link without
     * one is paused while it is so.
     */
    public const string PASSWORD_REQUIRED = 'passwordRequired' ;
}
