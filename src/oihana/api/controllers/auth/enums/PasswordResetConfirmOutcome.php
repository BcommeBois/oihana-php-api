<?php

namespace oihana\api\controllers\auth\enums;

use oihana\reflect\traits\ConstantsTrait;

/**
 * Machine-readable outcome codes surfaced by
 * {@see \oihana\api\controllers\auth\PasswordResetConfirmController}.
 *
 * Values are persisted on every `password_reset_confirmed` audit log
 * entry under the controller-local `outcome` field, and referenced by
 * the canonical documentation in `docs/fr/auth/password-reset.md`.
 *
 * Each outcome maps to a stable HTTP status returned to the caller:
 *
 * | Outcome                       | HTTP status               |
 * | ----------------------------- | ------------------------- |
 * | {@see SUCCESS}                | 204 No Content            |
 * | {@see BAD_REQUEST}            | 400 Bad Request           |
 * | {@see PASSWORD_POLICY}        | 400 Bad Request           |
 * | {@see INVALID_CODE}           | 410 Gone                  |
 * | {@see ZITADEL_UNAUTHENTICATED}| 502 Bad Gateway           |
 * | {@see ZITADEL_5XX}            | 502 Bad Gateway           |
 * | {@see ZITADEL_UNREACHABLE}    | 502 Bad Gateway           |
 * | {@see ZITADEL_OTHER}          | 502 Bad Gateway           |
 * | {@see ERROR}                  | 502 Bad Gateway           |
 *
 * Shape mirrors {@see InvitationAcceptPasswordOutcome} on purpose — both
 * flows proxy the same Zitadel endpoint
 * (`POST /v2/users/{userId}/password` with `verificationCode`) and exhibit
 * the exact same failure modes. Kept as a separate enum so the audit
 * field is unambiguous when filtering on `password_reset_confirmed`
 * vs `password_set_via_invitation` events.
 *
 * @package oihana\api\controllers\auth\enums
 * @author  Marc Alcaraz
 */
class PasswordResetConfirmOutcome
{
    use ConstantsTrait ;

    // -------------------------------------------------------------------------
    // Success
    // -------------------------------------------------------------------------

    /**
     * Zitadel accepted the verification code and applied the new password.
     * The matching `password_resets` document is marked as `consumed` and
     * every active session of the target user is revoked inline.
     */
    public const string SUCCESS = 'success' ;

    // -------------------------------------------------------------------------
    // Caller-side errors
    // -------------------------------------------------------------------------

    /**
     * The request body is malformed (one of `userId`, `verificationCode`
     * or `password` is missing or not a scalar).
     */
    public const string BAD_REQUEST = 'bad_request' ;

    /**
     * Zitadel rejected the password because it does not match the password
     * policy (length, complexity, history, etc.). Zitadel's own message is
     * forwarded to the caller verbatim under `details`.
     */
    public const string PASSWORD_POLICY = 'password_policy' ;

    /**
     * Zitadel rejected the verification code as missing, malformed,
     * already consumed, or expired. Translated to **410 Gone** so the
     * UI can prompt the user to request a fresh reset link.
     */
    public const string INVALID_CODE = 'invalid_code' ;

    // -------------------------------------------------------------------------
    // Identity-provider side errors (502 family)
    // -------------------------------------------------------------------------

    /**
     * Zitadel rejected the API's own service account Bearer token.
     * Surfaced as 502 so it is not confused with a user-correctable issue.
     */
    public const string ZITADEL_UNAUTHENTICATED = 'zitadel_unauthenticated' ;

    /**
     * Zitadel returned a 5xx response — its instance is degraded.
     */
    public const string ZITADEL_5XX = 'zitadel_5xx' ;

    /**
     * Zitadel could not be reached at all (transport failure, DNS error,
     * timeout, missing service account credentials).
     */
    public const string ZITADEL_UNREACHABLE = 'zitadel_unreachable' ;

    /**
     * Zitadel returned a status code that does not match any known case.
     */
    public const string ZITADEL_OTHER = 'zitadel_other' ;

    /**
     * The controller caught an unexpected exception. Treated as 502 to
     * keep the UI contract stable.
     */
    public const string ERROR = 'error' ;
}
