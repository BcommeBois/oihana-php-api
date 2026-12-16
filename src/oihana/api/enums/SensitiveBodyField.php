<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Request body fields that carry a secret and must never be persisted as-is.
 *
 * The audit trail copies the body of every successful write : these fields are removed from the
 * copy before it is stored (see {@see \oihana\api\middlewares\AuditLog::DEFAULT_SENSITIVE_FIELDS}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class SensitiveBodyField
{
    use ConstantsTrait ;

    /**
     * The one-time verification code of an email change confirmation.
     */
    public const string CODE = 'code' ;

    /**
     * The current password, sent to prove the caller's identity before a change.
     */
    public const string CURRENT_PASSWORD = 'currentPassword' ;

    /**
     * The new password of a self-service password change.
     */
    public const string NEW_PASSWORD = 'newPassword' ;

    /**
     * The password set by an invitation acceptance or a password reset.
     */
    public const string PASSWORD = 'password' ;

    /**
     * The verification code of an invitation acceptance or a password reset.
     */
    public const string VERIFICATION_CODE = 'verificationCode' ;
}
