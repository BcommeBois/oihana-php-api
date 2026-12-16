<?php

namespace oihana\api\controllers\auth\enums;

use oihana\reflect\traits\ConstantsTrait;
use xyz\oihana\schema\auth\Invitation;

/**
 * Machine-readable reason codes surfaced by {@see \oihana\api\controllers\auth\InvitationValidateController}.
 *
 * The values are emitted as the `reason` field of the JSON error body
 * returned by `GET /invitations/validate?token=<clearCode>`. The Next.js
 * UI consumes them to render the appropriate in-place error state on
 * the `/invitations/confirm` page, or to drive the legacy
 * `/invitations/invalid?reason=...` fallback page when the user lands
 * there through an external link.
 *
 * Reason codes that also correspond to an invitation `actionStatus` value
 * reuse the {@see Invitation::ACTION_STATUS_*} constants — single source
 * of truth for state labels. Reason codes specific to the validate flow
 * (missing token, orphan invitation, etc.) are declared as their own
 * constants.
 *
 * Mirror of {@see PasswordResetValidateReason} for the invitation flow.
 *
 * @package oihana\api\controllers\auth\enums
 * @author  Marc Alcaraz
 */
class InvitationValidateReason
{
    use ConstantsTrait ;

    // -------------------------------------------------------------------------
    // Reasons aligned with Invitation::ACTION_STATUS_* values
    // -------------------------------------------------------------------------

    /**
     * The invitation has already been accepted (user picked a password and
     * the document was marked consumed).
     */
    public const string ACCEPTED  = Invitation::ACTION_STATUS_ACCEPTED  ;

    /**
     * The invitation was cancelled by an admin or through a user-deletion
     * cascade.
     */
    public const string CANCELLED = Invitation::ACTION_STATUS_CANCELLED ;

    /**
     * The invitation passed its `endTime` and is no longer usable.
     */
    public const string EXPIRED = Invitation::ACTION_STATUS_EXPIRED   ;

    /**
     * Defensive default when an invitation is in an unexpected status.
     */
    public const string PENDING = Invitation::ACTION_STATUS_PENDING   ;

    // -------------------------------------------------------------------------
    // Reasons specific to the validate flow (no invitation-status counterpart)
    // -------------------------------------------------------------------------

    /**
     * Unexpected exception raised during the validate flow.
     */
    public const string ERROR = 'error' ;

    /**
     * The invitation exists but its `actionStatus` is neither `pending` nor
     * any other documented value — surfaced so the frontend can render a
     * generic "invalid link" message.
     */
    public const string INVALID_STATUS = 'invalid_status' ;

    /**
     * The `?token=` query parameter is missing or empty.
     */
    public const string MISSING_TOKEN = 'missing_token' ;

    /**
     * No invitation document matched the hashed token.
     */
    public const string NOT_FOUND = 'not_found' ;

    /**
     * The invitation document exists but carries no `object` (user _key).
     * Should never happen in practice; kept as a safety net.
     */
    public const string ORPHAN_INVITATION = 'orphan_invitation' ;

    /**
     * The invited user has no Zitadel `identifier` — cannot proceed with
     * the confirmation flow without a Zitadel `userId`.
     */
    public const string USER_MISSING_IDENTIFIER = 'user_missing_identifier' ;
}
