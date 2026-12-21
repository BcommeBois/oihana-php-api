<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What is told of an archive before it is asked for ({@see \oihana\api\medias\MediaArchiver::measure()}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaArchiveField
{
    use ConstantsTrait ;

    /**
     * Whether the archive is given : it holds a file, and is within the limits.
     */
    public const string ALLOWED = 'allowed' ;

    /**
     * The most bytes it should weigh ; null when it holds too many files to be measured.
     */
    public const string BYTES = 'bytes' ;

    /**
     * How many files it holds.
     */
    public const string FILES = 'files' ;
}
