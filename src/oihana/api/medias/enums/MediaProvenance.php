<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * How the file of a hosted media entered the media library.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaProvenance
{
    use ConstantsTrait ;

    /**
     * Sent by someone without an account, through a share link, and examined ({@see \oihana\api\medias\MediaDepositExaminer}).
     */
    public const string DEPOSITED = 'deposited' ;

    /**
     * Made by the API itself, from a template.
     */
    public const string GENERATED = 'generated' ;

    /**
     * Fetched from another source — another application, a service — by a task.
     */
    public const string HARVESTED = 'harvested' ;

    /**
     * Sent by an account or a service, through a route : a file made elsewhere and sent is an upload.
     */
    public const string UPLOADED = 'uploaded' ;
}
