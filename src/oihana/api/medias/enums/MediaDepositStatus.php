<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Where a file sent by a share link stands ({@see \oihana\api\medias\MediaDeposits}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaDepositStatus
{
    use ConstantsTrait ;

    /**
     * It is a media of the folder. Its record stays until its day of purge, without its file.
     */
    public const string ADMITTED = 'admitted' ;

    /**
     * The examiner could not look into it : someone decides.
     */
    public const string HELD = 'held' ;

    /**
     * It waits to be examined, or for the room or the folder it is let into.
     */
    public const string PENDING = 'pending' ;

    /**
     * It never enters the folder. Its file stays until its day of purge, and nobody opens it.
     */
    public const string REFUSED = 'refused' ;
}
