<?php

namespace oihana\api\auth\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * What {@see \oihana\api\auth\LoginAlerter} did of an event.
 *
 * @package oihana\api\auth\enums
 * @author  Marc Alcaraz
 */
class LoginAlertOutcome
{
    use ConstantsTrait ;

    /**
     * The alert was given.
     */
    public const string ALERTED = 'alerted' ;

    /**
     * The wrong password was counted, and there are too few of them to alert.
     */
    public const string COUNTED = 'counted' ;

    /**
     * The alert of the wrong passwords is turned off.
     */
    public const string DISABLED = 'disabled' ;

    /**
     * The API locked the account itself, to close its sessions.
     */
    public const string EXPECTED = 'expected' ;

    /**
     * An alert was already given for this account a short time ago.
     */
    public const string SILENCED = 'silenced' ;
}
