<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys of the identity of a file at the source it came from.
 *
 * A file brought in from another service keeps what that service says of it, so a later pass
 * finds it again (`name` and `identifier`) and tells whether it changed (`dateModified` and
 * `checksum`) :
 *
 * ```json
 * "source" : { "name" : "gallery" , "identifier" : "albums/42/sunset.jpg" , "dateModified" : "2026-01-05T08:00:00Z" , "checksum" : "9f2c4e1a" }
 * ```
 *
 * A file sent by hand has no source.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaSource
{
    use ConstantsTrait ;

    /**
     * The checksum the source gives the file — compared with the one it gave the pass before, never with the
     * `sha256` of the media : nothing says both are computed the same way.
     */
    public const string CHECKSUM = 'checksum' ;

    /**
     * The date the source last changed the file.
     */
    public const string DATE_MODIFIED = 'dateModified' ;

    /**
     * The identifier of the file at the source.
     */
    public const string IDENTIFIER = 'identifier' ;

    /**
     * The name of the source.
     */
    public const string NAME = 'name' ;
}
