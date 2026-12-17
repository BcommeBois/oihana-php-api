<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The data a photo tells of itself, as a catalogue keeps them or not (`photoData`) : each is read from the file when it
 * comes in, and kept in the record by the rule of {@see MediaPhotoRule} its catalogue gives — and the sending.
 *
 * | Data          | Read from                                        | Written in the record                         |
 * | :--           | :--                                              | :--                                           |
 * | `author`      | the author and the copyright (IPTC, then EXIF)   | `exifData` : `author`, `copyright`            |
 * | `camera`      | the make and the model of the camera (EXIF)      | `exifData` : `make`, `model`                  |
 * | `caption`     | the caption (IPTC, then EXIF)                    | `caption`, when the sending gives none        |
 * | `dateCreated` | the date of the shot, with its offset (EXIF)     | `dateCreated`, when the sending gives none    |
 * | `keywords`    | the keywords (IPTC)                              | `keywords`, when the sending gives none       |
 * | `location`    | the position : latitude, longitude, altitude     | `contentLocation.geo` — read only with `FIELDS:location.read` |
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaPhotoData
{
    use ConstantsTrait ;

    /**
     * The author and the copyright written in the file.
     */
    public const string AUTHOR = 'author' ;

    /**
     * The make and the model of the camera.
     */
    public const string CAMERA = 'camera' ;

    /**
     * The caption written in the file.
     */
    public const string CAPTION = 'caption' ;

    /**
     * The date of the shot.
     */
    public const string DATE_CREATED = 'dateCreated' ;

    /**
     * The keywords written in the file.
     */
    public const string KEYWORDS = 'keywords' ;

    /**
     * The position of the shot.
     */
    public const string LOCATION = 'location' ;
}
