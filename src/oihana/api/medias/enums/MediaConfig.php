<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys of the configuration of the media library : the `[medias]` section, its `[medias.embeds]`, `[medias.links]` and
 * `[medias.public]` sections, each of its `[[medias.storages]]` blocks, each of its `[[medias.catalogues]]` blocks and
 * each size of a catalogue.
 *
 * ```toml
 * [medias]
 * alertFreeBytes = 26843545600       # 25 GiB : the diagnosis alerts below
 * chmod          = "2770"            # the mode of a directory the command makes
 * chown          = "deploy:www-data" # its owner and its group
 * minFreeBytes   = 10737418240       # 10 GiB : no file enters below
 * pruneAfterDays = 7
 *
 * [medias.embeds]
 * services = [ "youtube" , "vimeo" ] # the sites whose media a catalogue may take without their file
 *
 * [medias.links]
 * secret = "…"    # signs the links ; empty, no link is made and none opens
 * ttl    = 3600   # a link lives an hour unless told
 * maxTtl = 604800 # and a week at most
 *
 * [medias.public]
 * maxAge = 3600   # a published file is kept an hour by a browser or a proxy
 *
 * [[medias.storages]]
 * key    = "disk"
 * driver = "disk"
 * root   = "/srv/library/storage"
 * cache  = "/srv/library/copies"
 *
 * [[medias.catalogues]]
 * key        = "posters"
 * name       = "Posters"
 * mimeTypes  = [ "image/*" ]
 * maxBytes   = 10485760
 * maxPixels  = 40000000
 * duplicates = "reuse"
 * storage    = "disk"
 * public     = true
 * maxTotalBytes = 5368709120 # 5 GiB for all its files
 * photoData  = { location = "keep" , author = "drop" }
 * copies     = "demand"
 * formats    = [ "webp" ]
 * quality    = 80
 * captures   = [ { additionalType = "voice" , maxDuration = 300 } , { additionalType = "photo" } ]
 * sizes      = [ { name = "thumb" , width = 160 , height = 160 , fit = "cover" } , { name = "medium" , width = 640 } ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaConfig
{
    use ConstantsTrait ;

    /**
     * The section of the alerts of the room (`[medias.alerts]`) : `emails`, the recipients, when they are not those of
     * the alerts of the scheduled jobs.
     */
    public const string ALERTS = 'alerts' ;

    /**
     * The room left on a storage under which the diagnosis alerts, in bytes, in the `[medias]` section.
     */
    public const string ALERT_FREE_BYTES = 'alertFreeBytes' ;

    /**
     * The most bytes of the archive of a folder opened by a share link, in the table of the shares
     * ({@see \oihana\api\medias\MediaArchiver::MAX_BYTES} when absent).
     */
    public const string ARCHIVE_MAX_BYTES = 'archiveMaxBytes' ;

    /**
     * The most files of such an archive ({@see \oihana\api\medias\MediaArchiver::MAX_FILES} when absent).
     */
    public const string ARCHIVE_MAX_FILES = 'archiveMaxFiles' ;

    /**
     * The root directory of the copies of a storage — the images made smaller of its originals ; without it, the
     * catalogues of the storage make no copies.
     */
    public const string CACHE = 'cache' ;

    /**
     * The list of the catalogues, in the `[medias]` section.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The mode a directory of a storage is given when the command makes it, in octal (`2770`), in the `[medias]`
     * section.
     */
    public const string CHMOD = 'chmod' ;

    /**
     * The owner and the group a directory of a storage is given when the command makes it (`user:group`), in the
     * `[medias]` section.
     */
    public const string CHOWN = 'chown' ;

    /**
     * How long the code that opens a personal share link lives, in seconds, in the table of the shares
     * ({@see \oihana\api\medias\MediaShareLinkCodes::TTL} when absent).
     */
    public const string CODE_TTL = 'codeTtl' ;

    /**
     * When a catalogue makes the copies of its images, one of {@see MediaCopies}.
     */
    public const string COPIES = 'copies' ;

    /**
     * The driver of a storage, one of {@see MediaStorageDriver}.
     */
    public const string DRIVER = 'driver' ;

    /**
     * What a catalogue does with a file it already holds, one of {@see MediaDuplicates}.
     */
    public const string DUPLICATES = 'duplicates' ;

    /**
     * The section of the sites whose media enter without their file, `[medias.embeds]` : {@see self::SERVICES}.
     */
    public const string EMBEDS = 'embeds' ;

    /**
     * The days a share link lasts when who makes it does not say, in the table of the shares.
     */
    public const string EXPIRES = 'expires' ;

    /**
     * The types of file an instance adds to those the media library knows, in the `[medias]` section : a list of
     * tables `mimeType`, `family`, `extensions` ({@see \oihana\api\medias\MediaTypes}). A type of
     * {@see \oihana\api\medias\MediaTypes::DENIED} is never added.
     */
    public const string EXTRA_TYPES = 'extraTypes' ;


    /**
     * How an image is fitted into a size of a catalogue, one of {@see \oihana\files\enums\ImageFit} ; `contain` when
     * absent.
     */
    public const string FIT = 'fit' ;

    /**
     * The formats of the copies of a catalogue, in the order it prefers them (`[ "webp" ]` when absent).
     */
    public const string FORMATS = 'formats' ;

    /**
     * The height of a size of a catalogue, in pixels ; the width alone limits the copy when absent.
     */
    public const string HEIGHT = 'height' ;

    /**
     * How many days a line of the journal of the media library is kept.
     */
    public const string HISTORY_DAYS = 'historyDays' ;

    /**
     * The identifier of a catalogue or of a storage : lowercase letters, digits and underscores, starting with a letter.
     */
    public const string KEY = 'key' ;

    /**
     * The section of the signed links, `[medias.links]` : {@see self::SECRET}, {@see self::TTL}, {@see self::MAX_TTL}.
     */
    public const string LINKS = 'links' ;

    /**
     * The secret that makes the addresses of the share links, in the table of the shares.
     */
    public const string LINK_SECRET = 'linkSecret' ;

    /**
     * The address of the page a share link opens, with `{token}` in it, in the table of the shares.
     */
    public const string LINK_URL = 'linkUrl' ;

    /**
     * How long a browser or a proxy keeps a file read without a token by its publication, in seconds — the time a
     * media unpublished may still be seen.
     */
    public const string MAX_AGE = 'maxAge' ;

    /**
     * The largest file a catalogue takes, in bytes.
     */
    public const string MAX_BYTES = 'maxBytes' ;

    /**
     * The most days a share link lasts, in the table of the shares.
     */
    public const string MAX_EXPIRES = 'maxExpires' ;

    /**
     * The largest image a catalogue takes, in pixels (width × height) : required when it takes images.
     */
    public const string MAX_PIXELS = 'maxPixels' ;

    /**
     * The room all the files of a catalogue may take, in bytes, its trash included ; no limit when absent.
     */
    public const string MAX_TOTAL_BYTES = 'maxTotalBytes' ;

    /**
     * The longest a signed link lives, in seconds.
     */
    public const string MAX_TTL = 'maxTtl' ;

    /**
     * The types of file a catalogue takes (`image/webp`, or `image/*` for every image).
     */
    public const string MIME_TYPES = 'mimeTypes' ;

    /**
     * The room left on a storage under which no file enters, in bytes, in the `[medias]` section.
     */
    public const string MIN_FREE_BYTES = 'minFreeBytes' ;

    /**
     * The label of a catalogue ; the name of one of its sizes — lowercase letters, digits and underscores, starting with
     * a letter.
     */
    public const string NAME = 'name' ;

    /**
     * How long the password of a share link is not asked again, in seconds, in the table of the shares.
     */
    public const string PASS_TTL = 'passTtl' ;

    /**
     * What a catalogue keeps of the data a photo tells of itself : a rule of {@see MediaPhotoRule} by data of
     * {@see MediaPhotoData}. A data it does not name follows its default — `keep`, but `location`, `ask`.
     */
    public const string PHOTO_DATA = 'photoData' ;

    /**
     * How many days a file no record holds stays on its storage before the diagnosis may remove it, in the `[medias]`
     * section.
     */
    public const string PRUNE_AFTER_DAYS = 'pruneAfterDays' ;

    /**
     * Whether the media of a catalogue may be read without a token — one of the three conditions of a public read ;
     * and the section `[medias.public]`, that holds {@see self::MAX_AGE}.
     */
    public const string PUBLIC = 'public' ;

    /**
     * The quality of the copies of a catalogue, from 1 to 100 (80 when absent).
     */
    public const string QUALITY = 'quality' ;

    /**
     * The root directory of a storage on a disk.
     */
    public const string ROOT = 'root' ;

    /**
     * The secret that signs the links : empty, no link is made, and none opens.
     */
    public const string SECRET = 'secret' ;

    /**
     * The section of the media library in the configuration : `[medias]`.
     */
    public const string SECTION = 'medias' ;

    /**
     * The security of a catalogue ({@see MediaSecurityField}).
     */
    public const string SECURITY = 'security' ;

    /**
     * The names of the sites an instance keeps, in the section of the embeds ({@see \oihana\api\medias\embeds\MediaEmbeds}).
     * Every site the media library reads when absent.
     */
    public const string SERVICES = 'services' ;

    /**
     * The table of the shares.
     */
    public const string SHARES = 'shares' ;

    /**
     * The named sizes of the copies of a catalogue : a list of `{ name, width, height?, fit? }`.
     */
    public const string SIZES = 'sizes' ;

    /**
     * The storage of a catalogue : the key of one of the `[[medias.storages]]` ; the only one when absent.
     */
    public const string STORAGE = 'storage' ;

    /**
     * The list of the storages, in the `[medias]` section.
     */
    public const string STORAGES = 'storages' ;

    /**
     * How many days a media of the catalogue stays in the trash before it is purged.
     */
    public const string TRASH_DAYS = 'trashDays' ;

    /**
     * How long a signed link lives when its maker does not say, in seconds.
     */
    public const string TTL = 'ttl' ;

    /**
     * The types of file an instance takes, in the `[medias]` section : some of those the media library knows, named or
     * by `image/*`, `audio/*`, `video/*` ({@see \oihana\api\medias\MediaTypes}). Every type it knows when absent.
     */
    public const string TYPES = 'types' ;

    /**
     * The width of a size of a catalogue, in pixels.
     */
    public const string WIDTH = 'width' ;
}
