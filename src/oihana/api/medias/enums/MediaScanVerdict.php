<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What an examiner says of a file ({@see \oihana\api\medias\MediaScanner}). Only {@see self::CLEAN} lets a file in.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaScanVerdict
{
    use ConstantsTrait ;

    /**
     * The whole file was examined, and nothing was found.
     */
    public const string CLEAN = 'clean' ;

    /**
     * Something harmful was found.
     */
    public const string INFECTED = 'infected' ;

    /**
     * The file was not examined, or not whole : it is encrypted, too large, or too long to open. Nothing says it is harmful,
     * nothing says it is not : someone decides.
     */
    public const string UNEXAMINED = 'unexamined' ;
}
