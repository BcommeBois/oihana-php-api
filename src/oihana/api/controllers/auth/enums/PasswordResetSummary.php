<?php

namespace oihana\api\controllers\auth\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * The keys of the summary {@see \oihana\api\controllers\auth\traits\PasswordResetTrait::performPasswordReset()}
 * answers : what the reset of a password actually did. The controllers read it back, and the public
 * route logs it.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\controllers\auth\enums
 */
class PasswordResetSummary
{
    use ConstantsTrait ;

    /**
     * Whether the e-mail carrying the link was sent.
     */
    public const string EMAIL_SENT = 'emailSent' ;

    /**
     * The number of sessions revoked on the way.
     */
    public const string SESSIONS_REVOKED = 'sessionsRevoked' ;

    /**
     * Whether Zitadel handed out a verification code.
     */
    public const string ZITADEL = 'zitadel' ;
}
