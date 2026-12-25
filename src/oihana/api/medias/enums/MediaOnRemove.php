<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What becomes of a media when a property lets it go : its resource is removed, or the media is taken out or replaced
 * ({@see \oihana\api\medias\MediaReleaser}).
 *
 * Only a file sent for the resource ({@see MediaLinkField::OWN}), which no other resource uses, may leave the media library.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaOnRemove
{
    use ConstantsTrait ;

    /**
     * The media stays in the media library. The default.
     */
    public const string KEEP = 'keep' ;

    /**
     * The media is erased at once, its file too when no other record holds it : a personal data.
     */
    public const string PURGE = 'purge' ;

    /**
     * The media goes to the trash, for the days its catalogue keeps it.
     */
    public const string TRASH = 'trash' ;
}
