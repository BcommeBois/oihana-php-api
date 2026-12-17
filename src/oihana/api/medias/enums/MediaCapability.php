<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The capabilities of the media library, on the object of the media controller : the prefixes checked as
 * `PARAM:<prefix>.<catalogue>`, and {@see self::RIGHTS_UPDATE}, checked as it is.
 *
 * The reading of a catalogue keeps its own prefix, {@see MediaProp::CATALOGUE}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCapability
{
    use ConstantsTrait ;

    /**
     * Reads the original file of a media whose catalogue makes copies — a whole capability, not a prefix : it is
     * checked as `FIELDS:content.original`, for every catalogue. Without it, only the copies of such a media are read ;
     * the original of a catalogue without copies is read by every reader of the catalogue.
     */
    public const string CONTENT_ORIGINAL = 'content.original' ;

    /**
     * Reads the position of a photo (`contentLocation`) — a whole capability, not a prefix : it is checked as
     * `FIELDS:location.read`, for every catalogue. Without it, a record is read without its position.
     */
    public const string LOCATION_READ = 'location.read' ;

    /**
     * Manages the media of a catalogue : changes a record, puts it in the trash, restores it, purges it.
     */
    public const string MANAGE = 'manage' ;

    /**
     * Writes the rights of use of a media (`license`, `creditText`, `copyrightHolder`, `expires`) — a whole capability,
     * not a prefix : it is checked as `FIELDS:rights.update`, for every catalogue.
     */
    public const string RIGHTS_UPDATE = 'rights.update' ;

    /**
     * Sends a file into a catalogue.
     */
    public const string UPLOAD = 'upload' ;
}
