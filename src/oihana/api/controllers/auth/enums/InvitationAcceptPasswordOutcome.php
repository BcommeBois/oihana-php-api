<?php

namespace oihana\api\controllers\auth\enums;

use oihana\reflect\traits\ConstantsTrait;

/**
 * Machine-readable outcome codes surfaced by
 * {@see \oihana\api\controllers\auth\InvitationAcceptPasswordController}.
 *
 * Values are persisted on every `password_set_via_invitation` audit log
 * entry under the controller-local `outcome` field, and referenced by the
 * canonical documentation in `docs/fr/auth/invitations.md`.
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
 * @package oihana\api\controllers\auth\enums
 * @author  Marc Alcaraz
 */
class InvitationAcceptPasswordOutcome
{
    use ConstantsTrait ;

    // -------------------------------------------------------------------------
    // Success
    // -------------------------------------------------------------------------

    /**
     * Zitadel accepted the verification code and applied the new password.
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
     * forwarded to the caller verbatim under `body.message`.
     */
    public const string PASSWORD_POLICY = 'password_policy' ;

    /**
     * Zitadel rejected the verification code as missing, malformed,
     * already consumed, or expired. Translated to **410 Gone** so the
     * UI can prompt the user to request a fresh activation link.
     */
    public const string INVALID_CODE = 'invalid_code' ;

    // -------------------------------------------------------------------------
    // Identity-provider side errors (502 family)
    // -------------------------------------------------------------------------

    /**
     * Zitadel rejected the API's own service account Bearer token.
     * Typically signals a misconfiguration (rotated key not redeployed,
     * service account disabled, etc.). Surfaced as 502 so it is not
     * confused with a user-correctable issue.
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
     * Catches contract drift so we can detect and document new failure
     * modes after they are observed in production.
     */
    public const string ZITADEL_OTHER = 'zitadel_other' ;

    /**
     * The controller caught an unexpected exception (e.g. a programming
     * error). Treated as 502 to keep the UI contract stable.
     */
    public const string ERROR = 'error' ;
}
