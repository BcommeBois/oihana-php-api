<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The names of the values of `exifData`, the chosen part of what the file of a photo tells — never the whole EXIF :
 *
 * ```json
 * "exifData" : [ { "name" : "make" , "value" : "Fictive" } , { "name" : "model" , "value" : "Model One" } ]
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaExifData
{
    use ConstantsTrait ;

    /**
     * The author written in the file.
     */
    public const string AUTHOR = 'author' ;

    /**
     * The copyright written in the file.
     */
    public const string COPYRIGHT = 'copyright' ;

    /**
     * The make of the camera.
     */
    public const string MAKE = 'make' ;

    /**
     * The model of the camera.
     */
    public const string MODEL = 'model' ;
}
