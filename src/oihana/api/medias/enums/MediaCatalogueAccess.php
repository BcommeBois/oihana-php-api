<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The fields of the access of a catalogue that are its own : who holds its capabilities, as
 * {@see \oihana\api\medias\MediaCatalogueRights::holders()} reads it. The others — `roles`, `policies`, `users`,
 * `services`, `permissions` — are those of the schema.
 *
 * ```json
 * { "_key" : "7" , "name" : "seller" , "rights" : [ "catalogue" , "upload" ] , "blocked" : true }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaCatalogueAccess
{
    use ConstantsTrait ;

    /**
     * Whether a role holds a capability of the catalogue but cannot read the media library itself : the right of the
     * route that lists the media is missing, so its capabilities open nothing.
     */
    public const string BLOCKED = 'blocked' ;

    /**
     * The capabilities of the catalogue a holder is given, by what they open : `catalogue`, `upload`, `manage`,
     * `publish`.
     */
    public const string RIGHTS = 'rights' ;
}
