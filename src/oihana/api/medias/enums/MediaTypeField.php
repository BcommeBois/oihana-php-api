<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields of a type of file of the media library : what `GET /medias/types` answers for each, and what an entry of
 * `[[medias.extraTypes]]` declares (`mimeType`, `family`, `extensions`).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaTypeField
{
    use ConstantsTrait ;

    /**
     * For a wildcard : the types it covers.
     */
    public const string COVERS = 'covers' ;

    /**
     * The extensions of its files, without their dot : `[ "jpeg" , "jpg" ]`.
     */
    public const string EXTENSIONS = 'extensions' ;

    /**
     * Its family : a value of {@see MediaFamily}.
     */
    public const string FAMILY = 'family' ;

    /**
     * The type : `image/png`, `application/pdf`, or a wildcard, `image/*`.
     */
    public const string MIME_TYPE = 'mimeType' ;

    /**
     * Whether its files are images made of pixels : measured when they come in, held to `maxPixels`.
     */
    public const string PIXELS = 'pixels' ;

    /**
     * Whether the server reads its files : false for an image its ImageMagick cannot open — such a file is refused
     * when it comes in. Always true for a type without pixels.
     */
    public const string READABLE = 'readable' ;

    /**
     * True for a wildcard.
     */
    public const string WILDCARD = 'wildcard' ;
}
