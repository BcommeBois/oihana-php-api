<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Why a person is not sent the reminder that was asked for them.
 *
 * @package oihana\api\enums
 * @author  Marc Alcaraz
 */
class LegalSkipReason
{
    use ConstantsTrait ;

    /**
     * They never came in the application : it is their invitation that is sent again.
     */
    public const string NOT_ACTIVATED = 'not_activated' ;

    /**
     * Nothing waits for them : they have just answered, the text is not for them, or their account is disabled or unknown.
     */
    public const string NOT_WAITING = 'not_waiting' ;

    /**
     * They were reminded a short time ago, for this text or for another one.
     */
    public const string REMINDED_RECENTLY = 'reminded_recently' ;
}
