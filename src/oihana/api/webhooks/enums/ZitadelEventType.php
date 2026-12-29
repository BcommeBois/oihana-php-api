<?php

namespace oihana\api\webhooks\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The events of Zitadel the API receives.
 *
 * @package oihana\api\webhooks\enums
 * @author  Marc Alcaraz
 */
class ZitadelEventType
{
    use ConstantsTrait ;

    /**
     * The password of a person changed, whatever the way.
     */
    public const string PASSWORD_CHANGED = 'user.human.password.changed' ;

    /**
     * A wrong password was given for an account. Nothing is sent for a name that does not exist, nor for a locked account.
     */
    public const string PASSWORD_CHECK_FAILED = 'user.human.password.check.failed' ;

    /**
     * An account was locked : too many wrong passwords or codes, or a call of the API of Zitadel.
     */
    public const string USER_LOCKED = 'user.locked' ;
}
