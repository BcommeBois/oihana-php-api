<?php

namespace oihana\api\controllers\auth\enums;

use oihana\reflect\traits\ConstantsTrait;
use xyz\oihana\schema\auth\PasswordReset;

/**
 * Machine-readable reason codes surfaced by {@see \oihana\api\controllers\auth\PasswordResetValidateController}.
 *
 * The values are emitted as the `reason` field of the JSON error body
 * returned by `GET /password-reset/validate?token=<clearCode>`. The NextJS
 * UI consumes them to render the appropriate in-place error state.
 *
 * Reason codes that also correspond to a `password_resets.actionStatus`
 * value reuse the {@see PasswordReset::ACTION_STATUS_*} constants — single
 * source of truth for state labels. Reason codes specific to the validate
 * flow (missing token, orphan, etc.) are declared as their own constants.
 *
 * @package oihana\api\controllers\auth\enums
 * @author  Marc Alcaraz
 */
class PasswordResetValidateReason
{
    use ConstantsTrait ;

    // -------------------------------------------------------------------------
    // Reasons aligned with PasswordReset::ACTION_STATUS_* values
    // -------------------------------------------------------------------------

    /**
     * The reset request was cancelled (admin or user-deletion cascade).
     */
    public const string CANCELLED = PasswordReset::ACTION_STATUS_CANCELLED ;

    /**
     * The verification code has already been consumed — a new password
     * was successfully picked through this token. The user must request
     * a fresh reset link.
     */
    public const string CONSUMED  = PasswordReset::ACTION_STATUS_CONSUMED  ;

    /**
     * The reset request passed its `endTime` and is no longer usable.
     */
    public const string EXPIRED   = PasswordReset::ACTION_STATUS_EXPIRED   ;

    /**
     * Defensive default when a reset request is in an unexpected status.
     */
    public const string PENDING   = PasswordReset::ACTION_STATUS_PENDING   ;

    // -------------------------------------------------------------------------
    // Reasons specific to the validate flow (no actionStatus counterpart)
    // -------------------------------------------------------------------------

    /**
     * Unexpected exception raised during the validate flow.
     */
    public const string ERROR = 'error' ;

    /**
     * The reset request exists but carries an `actionStatus` value the
     * controller does not know how to handle.
     */
    public const string INVALID_STATUS = 'invalid_status' ;

    /**
     * The `?token=` query parameter is missing or empty.
     */
    public const string MISSING_TOKEN = 'missing_token' ;

    /**
     * No reset request matched the hashed token.
     */
    public const string NOT_FOUND = 'not_found' ;

    /**
     * The reset request exists but carries no `object` (user _key).
     * Should never happen in practice; kept as a safety net.
     */
    public const string ORPHAN = 'orphan' ;

    /**
     * The target user has no Zitadel `identifier` — cannot proceed with
     * the confirmation flow without a Zitadel `userId`.
     */
    public const string USER_MISSING_IDENTIFIER = 'user_missing_identifier' ;
}
