<?php

namespace oihana\api\medias\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What became of the last mail asked for a share. A share for which none was asked has no state.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\enums
 */
class MediaShareMailStatus
{
    use ConstantsTrait ;

    /**
     * The mail did not leave : it may be sent again.
     */
    public const string FAILED = 'failed' ;

    /**
     * The mail is about to leave, once the response is sent.
     */
    public const string PENDING = 'pending' ;

    /**
     * The mail left.
     */
    public const string SENT = 'sent' ;
}
