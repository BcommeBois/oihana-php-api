<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys of the configuration of the media library : the `[medias]` section, each of its
 * `[[medias.storages]]` blocks and each of its `[[medias.catalogues]]` blocks.
 *
 * ```toml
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
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaConfig
{
    use ConstantsTrait ;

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
     * The types of file a catalogue takes (`image/webp`, or `image/*` for every image).
     */
    public const string MIME_TYPES = 'mimeTypes' ;

    /**
     * The label of a catalogue.
     */
    public const string NAME = 'name' ;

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
