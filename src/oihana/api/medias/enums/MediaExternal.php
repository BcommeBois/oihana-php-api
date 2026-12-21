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
     * A personal share link to a closed folder, made by who manages it. Neither {@see self::CODE} nor {@see self::LINK}
     * gives it.
     */
    public const string CLOSED = 'closed' ;

    /**
     * A personal share link to anything but a closed folder : its recipient alone opens it, with a code sent to his address.
     */
    public const string CODE = 'code' ;

    /**
     * A share link : whoever holds its address opens it, with its password when it has one.
     */
    public const string LINK = 'link' ;
}
