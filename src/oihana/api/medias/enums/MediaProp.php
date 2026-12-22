<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The properties of a media that schema.org does not name.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaProp
{
    use ConstantsTrait ;

    /**
     * The path of a media or of a folder : the keys of the folders above it, from the root of its catalogue to its
     * parent — `[]` at the root. Written by the API only, read as joins (`_key`, `name`).
     */
    public const string ANCESTORS = 'ancestors' ;

    /**
     * Served with a path that is cut : `true` when folders of the path are hidden from the caller — he reads the media
     * or the folder through a share, from the folder shared downwards. Absent when the path is whole.
     */
    public const string ANCESTORS_TRUNCATED = 'ancestorsTruncated' ;

    /**
     * Served only : what the caller may do with the media or the folder — {@see MediaCan}, {@see MediaFolderCan}.
     */
    public const string CAN = 'can' ;

    /**
     * The key of the catalogue of the media — the catalogue holds its rules, and decides who reads it.
     */
    public const string CATALOGUE = 'catalogue' ;

    /**
     * Whether a folder is closed : what it holds is read only by the users it is shared with, one by one — never by the
     * catalogue, a role, nor a share made above it or below it.
     */
    public const string CLOSED = 'closed' ;

    /**
     * The date a folder was last closed : a link let into it by who manages it holds for that closing only
     * ({@see \oihana\api\medias\MediaShareLinks}). It is never served.
     */
    public const string CLOSED_DATE = 'closedDate' ;

    /**
     * The nearest closed folder a media or a folder lies in : its key, null when there is none — a closed folder lies in
     * itself. Written by the API only, everywhere `ancestors` is ; read as a join (`_key`, `name`).
     */
    public const string CLOSED_IN = 'closedIn' ;

    /**
     * Served only : the catalogue of the media, named — its key, its name, its labels and its color —, whether the
     * caller reads it or not. {@see self::CATALOGUE} stays its key.
     */
    public const string IN_CATALOGUE = 'inCatalogue' ;

    /**
     * The rules the security of its catalogue sets on the share links of a folder or a media
     * ({@see \oihana\api\medias\MediaSecurity}) : `passwordRequired` and `canDownload`. It is computed, and served only
     * to who may make a link to it, ordinary or personal : he does not always read the catalogue. `passwordRequired`
     * concerns the ordinary links only.
     */
    public const string LINK_RULES = 'linkRules' ;

    /**
     * Where the file lives, one of {@see MediaNature}.
     */
    public const string NATURE = 'nature' ;

    /**
     * Whether the others who manage a closed folder are told by mail when a share link to it is made, or resumed, as its
     * catalogue asks ({@see \oihana\api\medias\MediaSecurity::$notifyManagers}). It is computed, and served only to who
     * may make such a link : he does not always read the catalogue.
     */
    public const string NOTIFIES_MANAGERS = 'notifiesManagers' ;

    /**
     * Whether a media is published — the field of a change (`PATCH /medias/{id}`), `true` or `false`, never stored :
     * publishing writes `datePublished` and {@see self::PUBLISHED_BY}, unpublishing removes them.
     */
    public const string PUBLISHED = 'published' ;

    /**
     * Who published the media : the `_key` of the user — null when a service (M2M) published it.
     */
    public const string PUBLISHED_BY = 'publishedBy' ;

    /**
     * How the file entered the media library, one of {@see MediaProvenance}.
     */
    public const string PROVENANCE = 'provenance' ;

    /**
     * When a media of the trash will be purged : the day it went to the trash, plus the days its catalogue keeps it.
     * Computed by the list of the trash, never stored.
     */
    public const string PURGE_DATE = 'purgeDate' ;

    /**
     * The service (M2M) that made the record — a media sent, a folder made — : the `_key` of the service, null when
     * a person made it. Written once, never changed.
     */
    public const string SERVICE = 'service' ;

    /**
     * The identity of the file at the source it came from, with the keys of {@see MediaSource}.
     */
    public const string SOURCE = 'source' ;

    /**
     * The key of the storage that keeps the file of a hosted media. Internal : never returned.
     */
    public const string STORAGE = 'storage' ;

    /**
     * When the media went to the trash — a date, absent or null while it is not there.
     */
    public const string TRASHED = 'trashed' ;

    /**
     * Who put the media in the trash : the `_key` of the user — null when a service (M2M) or the console put it
     * there.
     */
    public const string TRASHED_BY = 'trashedBy' ;
}
