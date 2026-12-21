<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys of the security of a catalogue ({@see \oihana\api\medias\MediaSecurity}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaSecurityField
{
    use ConstantsTrait ;

    /**
     * The ways out the catalogue lets, a list of {@see MediaExternal} ; none by default.
     */
    public const string EXTERNAL = 'external' ;

    /**
     * The most days a share with someone without an account lasts ; null for the one of the configuration.
     */
    public const string MAX_EXPIRES = 'maxExpires' ;

    /**
     * Whether the others who manage a closed folder are told by mail when a link to it is made, or resumed ; false by
     * default.
     */
    public const string NOTIFY_MANAGERS = 'notifyManagers' ;
}
