<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The capabilities of the media library, on the object of the media controller : the prefixes checked as
 * `PARAM:<prefix>.<catalogue>`, and {@see self::RIGHTS_UPDATE}, checked as it is ; and, on the object of the controller
 * of the storages, {@see self::RULES_UPDATE}.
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
     * Administers the closed folders without reading them — a whole capability, not a prefix : it is checked as
     * `PARAM:closed.admin`, for every catalogue, and for a user only. It lists the closed folders, never what they hold ;
     * names, changes and removes the users they are shared with, but never himself ; empties them to the trash. Those who
     * manage the folder are told by mail each time.
     */
    public const string CLOSED_ADMIN = 'closed.admin' ;

    /**
     * Reads the original file of a media that has copies — an image of pixels of a catalogue that makes copies —, a
     * whole capability, not a prefix : it is checked as `FIELDS:content.original`, for every catalogue. Without it, only
     * the copies of such a media are read ; the original of a media without copies — of a catalogue without copies, or
     * an SVG, a file that is no image — is read by every reader of its catalogue.
     */
    public const string CONTENT_ORIGINAL = 'content.original' ;

    /**
     * Administers the share links of the whole library — a whole capability, not a prefix : it is checked as
     * `PARAM:links.admin`, for every catalogue, and for a user only. It lists the links, whoever made them, and removes
     * them, even once their object or their author is gone. It never gives their address, nor changes them, nor reads
     * what they open.
     */
    public const string LINKS_ADMIN = 'links.admin' ;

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
     * Publishes the media of a catalogue : a published media of a public catalogue is read without a token.
     */
    public const string PUBLISH = 'publish' ;

    /**
     * Writes the rights of use of a media (`license`, `creditText`, `copyrightHolder`, `expires`) — a whole capability,
     * not a prefix : it is checked as `FIELDS:rights.update`, for every catalogue.
     */
    public const string RIGHTS_UPDATE = 'rights.update' ;

    /**
     * Changes the rules of what it is given to : the room of a storage (`minFreeBytes`, `alertFreeBytes`), the rules of
     * a catalogue — a whole capability, checked as `FIELDS:rules.update` on the object of the controller of the
     * storages, or of the catalogues.
     */
    public const string RULES_UPDATE = 'rules.update' ;

    /**
     * Changes the storage of a catalogue — a whole capability, checked as `FIELDS:storage.update` on the object of the
     * controller of the catalogues.
     */
    public const string STORAGE_UPDATE = 'storage.update' ;

    /**
     * Sends a file into a catalogue.
     */
    public const string UPLOAD = 'upload' ;
}
