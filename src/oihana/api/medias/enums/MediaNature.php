<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Where the file of a media lives.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaNature
{
    use ConstantsTrait ;

    /**
     * The player of a third-party service, read from its `embedUrl`.
     */
    public const string EMBEDDED = 'embedded' ;

    /**
     * The API keeps the file.
     */
    public const string HOSTED = 'hosted' ;

    /**
     * The file lives elsewhere, at its `contentUrl`.
     */
    public const string REMOTE = 'remote' ;
}
