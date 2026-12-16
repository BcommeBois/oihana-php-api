<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys of the configuration of the media library : the `[medias]` section and each of its
 * `[[medias.catalogues]]` blocks.
 *
 * ```toml
 * [[medias.catalogues]]
 * key       = "posters"
 * name      = "Posters"
 * mimeTypes = [ "image/*" ]
 * maxBytes  = 10485760
 * public    = true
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
     * The identifier of a catalogue : lowercase letters, digits and underscores, starting with a letter.
     */
    public const string KEY = 'key' ;

    /**
     * The largest file a catalogue takes, in bytes.
     */
    public const string MAX_BYTES = 'maxBytes' ;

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
}
