<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys of the configuration of the media library : the `[medias]` section, each of its
 * `[[medias.storages]]` blocks and each of its `[[medias.catalogues]]` blocks.
 *
 * ```toml
 * [medias]
 * alertFreeBytes = 26843545600 # 25 GiB : the diagnosis alerts below
 * minFreeBytes   = 10737418240 # 10 GiB : no file enters below
 * pruneAfterDays = 7
 *
 * [[medias.storages]]
 * key    = "disk"
 * driver = "disk"
 * root   = "/srv/library/storage"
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
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaConfig
{
    use ConstantsTrait ;

    /**
     * The room left on a storage under which the diagnosis alerts, in bytes, in the `[medias]` section.
     */
    public const string ALERT_FREE_BYTES = 'alertFreeBytes' ;

    /**
     * The list of the catalogues, in the `[medias]` section.
     */
    public const string CATALOGUES = 'catalogues' ;

    /**
     * The driver of a storage, one of {@see MediaStorageDriver}.
     */
    public const string DRIVER = 'driver' ;

    /**
     * What a catalogue does with a file it already holds, one of {@see MediaDuplicates}.
     */
    public const string DUPLICATES = 'duplicates' ;

    /**
     * The identifier of a catalogue or of a storage : lowercase letters, digits and underscores, starting with a letter.
     */
    public const string KEY = 'key' ;

    /**
     * The largest file a catalogue takes, in bytes.
     */
    public const string MAX_BYTES = 'maxBytes' ;

    /**
     * The largest image a catalogue takes, in pixels (width × height) : required when it takes images.
     */
    public const string MAX_PIXELS = 'maxPixels' ;

    /**
     * The room all the files of a catalogue may take, in bytes, its trash included ; no limit when absent.
     */
    public const string MAX_TOTAL_BYTES = 'maxTotalBytes' ;

    /**
     * The types of file a catalogue takes (`image/webp`, or `image/*` for every image).
     */
    public const string MIME_TYPES = 'mimeTypes' ;

    /**
     * The room left on a storage under which no file enters, in bytes, in the `[medias]` section.
     */
    public const string MIN_FREE_BYTES = 'minFreeBytes' ;

    /**
     * The label of a catalogue.
     */
    public const string NAME = 'name' ;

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
     * Whether the media of a catalogue may be read without a token — one of the three conditions of a public read.
     */
    public const string PUBLIC = 'public' ;

    /**
     * The root directory of a storage on a disk.
     */
    public const string ROOT = 'root' ;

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
}
