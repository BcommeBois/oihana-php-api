<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The families the types of file of the media library are sorted in : what a list of the types groups them by.
 *
 * A family is a label, not a rule : a type is taken by a catalogue for itself, or by one of the wildcards
 * `image/*`, `audio/*` and `video/*` ({@see \oihana\api\medias\MediaTypes::WILDCARDS}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaFamily
{
    use ConstantsTrait ;

    /**
     * A file kept whole : a ZIP archive.
     */
    public const string ARCHIVE = 'archive' ;

    /**
     * A sound : MP3, WAV, OGG…
     */
    public const string AUDIO = 'audio' ;

    /**
     * A document : a PDF, a text, a sheet, a presentation.
     */
    public const string DOCUMENT = 'document' ;

    /**
     * An image : a photo, a drawing.
     */
    public const string IMAGE = 'image' ;

    /**
     * A video : MP4, WebM, MOV.
     */
    public const string VIDEO = 'video' ;

    /**
     * The families, in the order a list shows them.
     */
    public const array ORDER =
    [
        self::IMAGE    ,
        self::DOCUMENT ,
        self::AUDIO    ,
        self::VIDEO    ,
        self::ARCHIVE  ,
    ] ;
}
