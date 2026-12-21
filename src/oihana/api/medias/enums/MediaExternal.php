<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The ways a catalogue of the media library lets its media reach someone without an account
 * ({@see \oihana\api\medias\MediaSecurity}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaExternal
{
    use ConstantsTrait ;

    /**
     * A share link : whoever holds its address opens it, with its password when it has one.
     */
    public const string LINK = 'link' ;
}
