<?php

namespace oihana\api\controllers\auth\enums;

use oihana\reflect\traits\ConstantsTrait;

/**
 * Machine-readable outcome codes surfaced by
 * {@see \oihana\api\controllers\auth\MePasswordController}.
 *
 * Values are persisted on every `password_changed_self` audit log entry
 * under the controller-local `outcome` field, and referenced by the
 * canonical documentation in `docs/fr/auth/password-change.md`.
 *
 * Each outcome maps to a stable HTTP status returned to the caller:
 *
 * | Outcome                       | HTTP status               |
 * | ----------------------------- | ------------------------- |
 * | {@see SUCCESS}                | 204 No Content            |
 * | {@see BAD_REQUEST}            | 400 Bad Request           |
 * | {@see PASSWORD_POLICY}        | 400 Bad Request           |
 * | {@see PASSWORD_NOT_CHANGED}   | 401 Unauthorized          |
 * | {@see WRONG_CURRENT_PASSWORD} | 401 Unauthorized          |
 * | {@see ZITADEL_UNAUTHENTICATED}| 502 Bad Gateway           |
 * | {@see ZITADEL_5XX}            | 502 Bad Gateway           |
 * | {@see ZITADEL_UNREACHABLE}    | 502 Bad Gateway           |
 * | {@see ZITADEL_OTHER}          | 502 Bad Gateway           |
 * | {@see ERROR}                  | 502 Bad Gateway           |
 *
 * @package oihana\api\controllers\auth\enums
 * @author  Marc Alcaraz
 */
class MePasswordChangeOutcome
{
    use ConstantsTrait ;

    // -------------------------------------------------------------------------
    // Constants
    // -------------------------------------------------------------------------

    /**
     * The request body is malformed (one of `currentPassword` or
     * `newPassword` is missing or not a scalar).
     */
    public const string BAD_REQUEST = 'bad_request' ;

    /**
     * The controller caught an unexpected exception (programming error).
     */
    public const string ERROR = 'error' ;

    /**
     * Zitadel rejected the new password because it does not match the
     * password policy (length, complexity, history, etc.). Zitadel's own
     * message is forwarded to the caller verbatim under `body.message`.
     */
    public const string PASSWORD_POLICY = 'password_policy' ;

    /**
     * The new password is the one already stored.
     *
     * Answered with the same `401` as a wrong current password — the caller's
     * form shows both under the password fields — but kept apart in the journal :
     * a wrong current password can be somebody probing an account, the same
     * password twice is a slip of the hand. One constant each, never one
     * borrowed for the other.
     */
    public const string PASSWORD_NOT_CHANGED = 'password_not_changed' ;

    /**
     * Zitadel verified the current password and applied the new one. The
     * webhook `user.human.password.changed` will revoke the user's other
     * sessions shortly afterwards (the originating session is preserved
     * via the keep-current-session reservation).
     */
    public const string SUCCESS = 'success' ;

    /**
     * Zitadel rejected the supplied `currentPassword` as not matching the
     * stored hash, or rejected the change because the new password is
     * identical to the current one. Translated to **401 Unauthorized** so
     * the UI can surface a "wrong current password" error under the
     * dedicated form field.
     */
    public const string WRONG_CURRENT_PASSWORD = 'wrong_current_password' ;

    /**
     * Zitadel returned a 5xx response — its instance is degraded.
     */
    public const string ZITADEL_5XX = 'zitadel_5xx' ;

    /**
     * Zitadel returned a status code that does not match any known case.
     */
    public const string ZITADEL_OTHER = 'zitadel_other' ;

    /**
     * Zitadel rejected the API's own service account Bearer token.
     */
    public const string ZITADEL_UNAUTHENTICATED = 'zitadel_unauthenticated' ;

    /**
     * Zitadel could not be reached at all (transport failure, DNS error,
     * timeout, missing service account credentials).
     */
    public const string ZITADEL_UNREACHABLE = 'zitadel_unreachable' ;
}
