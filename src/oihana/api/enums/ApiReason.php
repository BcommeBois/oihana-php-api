<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Stable codes carried in the `reason` field of API error responses
 * (4xx body envelopes).
 *
 * UI clients should route on these codes — `details` remains a
 * human-readable message that may change without notice. A refusal has a
 * reason when a person can meet it and its status alone does not tell
 * why ; a malformed request, an unknown resource and an unexpected failure
 * have none. {@see ApiRefusalField} names the values some of them add.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class ApiReason
{
    use ConstantsTrait ;

    /**
     * `409`. Another request is running on the same account : an invitation
     * is being sent, or its email address is being changed. Nothing was
     * done ; the person may try again once the other request has ended.
     */
    public const string ACCOUNT_BUSY = 'account_busy' ;

    /**
     * `401`. The caller's account is disabled (`user.status='disabled'`)
     * or has been deleted. The UI should redirect to a dedicated
     * « account disabled » page rather than the generic re-login flow.
     */
    public const string ACCOUNT_DISABLED = 'account_disabled' ;

    /**
     * `503`. The API could not verify the token : the public keys of the
     * identity provider are neither cached nor reachable, or the token
     * endpoint did not answer a renewal. Nothing is known of the token,
     * which may be perfectly good. 🚨 The UI must **keep the session** —
     * this is not `session_expired` — show an outage, and try again after
     * the `Retry-After` delay.
     */
    public const string AUTHENTICATION_UNAVAILABLE = 'authentication_unavailable' ;

    /**
     * `403`. A user attempted to delete their own account via
     * `DELETE /users/{id}`. Lockout protection — DELETE is irreversible
     * and must be blocked at the API layer regardless of the caller's
     * permissions.
     */
    public const string CANNOT_DELETE_SELF = 'cannot_delete_self' ;

    /**
     * `403`. A user attempted to disable their own account via PATCH
     * `{status: 'disabled'}`. Lockout protection — protects the caller
     * (e.g. a superadmin) from a fat-finger lockout. The whole PATCH
     * is rejected, not just the `status` field.
     */
    public const string CANNOT_DISABLE_SELF = 'cannot_disable_self' ;

    /**
     * `400`. What is asked affects everyone, and the request does not hold
     * the phrase that confirms it. Nothing is done. Emitted by
     * {@see \oihana\api\controllers\auth\SessionsController::deleteAll()}.
     */
    public const string CONFIRMATION_REQUIRED = 'confirmation_required' ;

    /**
     * `503`. Nobody receives the messages to the administrators on this
     * instance : its configuration names no recipient. The client keeps
     * what the person wrote.
     */
    public const string CONTACT_UNAVAILABLE = 'contact_unavailable' ;

    /**
     * `409`. A POST or PATCH carrying an email address collided with a
     * user that already owns it (active or pending). Emitted by
     * `POST /users` (creation), `POST /me/email` and
     * `POST /users/{id}/email` (change). The UI should surface a
     * dedicated « adresse déjà utilisée » message rather than a
     * generic conflict toast.
     */
    public const string EMAIL_ALREADY_USED = 'email_already_used' ;

    /**
     * `502`. The mail did not leave : the mail server refused it, or did
     * not answer. An invitation is kept, and sending it again is enough ;
     * a message to the administrators is not kept, the client sends it again.
     */
    public const string EMAIL_NOT_SENT = 'email_not_sent' ;

    /**
     * `400`. The `expiresAt` of a service account (M2M) is neither an
     * ISO 8601 date-time (`2027-01-01T00:00:00Z`) nor an ISO 8601
     * duration (`P30D`). Emitted by `POST /services` and
     * `PATCH /services/{id}` : the value is refused rather than left
     * out, since a service created without the expiration its
     * administrator typed would never expire. The client sends one of
     * the two shapes, or `null` on a PATCH to remove the expiration.
     */
    public const string EXPIRATION_INVALID = 'expiration_invalid' ;

    /**
     * `409`. The draft of a help guide changed since it was read, or somebody
     * wrote one meanwhile. Nothing is written : the client reads it again.
     */
    public const string HELP_DRAFT_CHANGED = 'help_draft_changed' ;

    /**
     * `409`. The help guide has nothing to publish : it has no draft, and it
     * is not a guide taken offline.
     */
    public const string HELP_DRAFT_MISSING = 'help_draft_missing' ;

    /**
     * `409`. A help guide already has this short name.
     */
    public const string HELP_GUIDE_EXISTS = 'help_guide_exists' ;

    /**
     * `409`. The help guide is not online : it cannot be taken offline.
     */
    public const string HELP_GUIDE_NOT_ONLINE = 'help_guide_not_online' ;

    /**
     * `409`. The guides sent to be sorted are not exactly those of the
     * subject, those that are not online included. Nothing is written.
     */
    public const string HELP_ORDER_MISMATCH = 'help_order_mismatch' ;

    /**
     * `400`. The `Idempotency-Key` header is empty, or longer than the
     * accepted length. Emitted by {@see \oihana\api\middlewares\Idempotency} :
     * the key is refused rather than ignored, since an ignored key would
     * let the write run unguarded. The client draws a valid key (a UUID)
     * and sends the action again.
     */
    public const string IDEMPOTENCY_KEY_INVALID = 'idempotency_key_invalid' ;

    /**
     * `429`. The `Idempotency-Key` is claimed by a request carrying the
     * same body that is still running — two tabs, or a retry fired before
     * the first send answered. Emitted by
     * {@see \oihana\api\middlewares\Idempotency} with a `Retry-After`
     * header : the client sends the same request again after that delay
     * and gets the first answer.
     */
    public const string IDEMPOTENCY_KEY_IN_USE = 'idempotency_key_in_use' ;

    /**
     * `400`. The route requires an `Idempotency-Key` header
     * (`[security.idempotency] requiredPaths`) and the write carries none.
     * Emitted by {@see \oihana\api\middlewares\Idempotency}.
     */
    public const string IDEMPOTENCY_KEY_MISSING = 'idempotency_key_missing' ;

    /**
     * `422`. The `Idempotency-Key` was first sent with another body : the
     * client reuses a key for another action. Emitted by
     * {@see \oihana\api\middlewares\Idempotency}. Not a transient failure —
     * the client must draw a new key for a new action.
     */
    public const string IDEMPOTENCY_KEY_REUSED = 'idempotency_key_reused' ;

    /**
     * `409`. The person is already an identity of this account.
     */
    public const string IDENTITY_ALREADY_ATTACHED = 'identity_already_attached' ;

    /**
     * `409`. The person is already the identity of another account : a
     * person belongs to one account only. Also answered by `POST /users`
     * when the account is made from a profile — nothing is created then.
     */
    public const string IDENTITY_ALREADY_TAKEN = 'identity_already_taken' ;

    /**
     * `409`. The account already has an identity of this type, told in
     * `identity_type` : an account has one identity of each type at most.
     * The identity it has must be removed first.
     */
    public const string IDENTITY_TYPE_ALREADY_HELD = 'identity_type_already_held' ;

    /**
     * `401`. The `X-Id-Token` header was attached but failed validation
     * — invalid signature, expired, issuer mismatch, or `sub` mismatch
     * with the access token. Emitted by
     * {@see \oihana\api\middlewares\CheckJwtAuthentication} when the
     * NextJS-server wrapper forwards an id_token that cannot be
     * trusted (anti-tampering guard).
     *
     * The UI should treat this as a hard session failure and force a
     * fresh login — there is no legitimate scenario where a valid
     * access token would come paired with an invalid id_token.
     */
    public const string ID_TOKEN_INVALID = 'id_token_invalid' ;

    /**
     * `400`. The verification code submitted to a confirm endpoint
     * (`POST /me/email/confirm`, future password-reset confirms) is
     * either invalid, expired, or no longer active because the
     * underlying pending request has been cancelled or superseded.
     *
     * The reason is intentionally opaque — the server returns the same
     * code whether the userId is unknown, the code does not match, or
     * the code expired. This prevents user enumeration via timing or
     * status-code differential. The real motive lives in the audit
     * log, not in the response.
     */
    public const string INVALID_OR_EXPIRED_CODE = 'invalid_or_expired_code' ;

    /**
     * `409`. The invitation of this person left less than a minute ago. A
     * new one would make the link already received useless. It may be sent
     * again after a minute.
     */
    public const string INVITATION_JUST_SENT = 'invitation_just_sent' ;

    /**
     * `429`. An invitation was sent as many times as allowed ; `limit` tells
     * how many. It is cancelled and made again, or left to expire after
     * `Retry-After`.
     */
    public const string INVITATION_LIMIT_REACHED = 'invitation_limit_reached' ;

    /**
     * `409`. A text people read or accept already has this short name.
     */
    public const string LEGAL_DOCUMENT_EXISTS = 'legal_document_exists' ;

    /**
     * `409`. The text was published : it is no longer removed, and what
     * it asks of its readers no longer changes. It may be retired.
     */
    public const string LEGAL_DOCUMENT_PUBLISHED = 'legal_document_published' ;

    /**
     * `409`. The text is retired : nothing is written, published nor
     * cancelled until it is restored.
     */
    public const string LEGAL_DOCUMENT_RETIRED = 'legal_document_retired' ;

    /**
     * `409`. The draft is not the one the caller read : somebody changed
     * it, published it, or began one in between. Nothing is written : the
     * client reads it again.
     */
    public const string LEGAL_DRAFT_CHANGED = 'legal_draft_changed' ;

    /**
     * `409`. The text has no draft to publish.
     */
    public const string LEGAL_DRAFT_MISSING = 'legal_draft_missing' ;

    /**
     * `409`. Only the version in force and the one to come are cancelled :
     * this one was replaced, has ended, or is already cancelled.
     */
    public const string LEGAL_VERSION_NOT_CANCELLABLE = 'legal_version_not_cancellable' ;

    /**
     * `409`. The version somebody answers to is no longer the one in
     * force : another one replaced it, or it was cancelled. The UI shows
     * the text again.
     */
    public const string LEGAL_VERSION_NOT_CURRENT = 'legal_version_not_current' ;

    /**
     * `409`. A version already waits for the date it comes into force. It
     * is cancelled before another one is published.
     */
    public const string LEGAL_VERSION_UPCOMING = 'legal_version_upcoming' ;

    /**
     * `403`. The caller tried to mutate a target whose maximum role
     * level is greater than or equal to their own (strict hierarchy
     * rule). Emitted by `LevelHierarchyGuardTrait` on DELETE / PATCH
     * `/users/{id}`, on the roles, the permissions and the identities of
     * a user, and on what is written on a service or given to it, whose
     * owner is compared.
     *
     * Body envelope additionally exposes `actor_level` and
     * `target_level` so the UI can display a contextualised message
     * without a second round-trip.
     */
    public const string LEVEL_HIERARCHY_VIOLATION = 'level_hierarchy_violation' ;

    /**
     * `400`. A service account (M2M) asked for a page size outside its
     * bounds : `?limit=0` (the whole collection), a negative value, a
     * value above the ceiling, or not an integer. Emitted by
     * {@see \oihana\api\middlewares\ServicePagination}. The `details`
     * message gives the accepted bounds (`[auth.services.pagination]`) ;
     * the client pages with `limit` and `offset` instead.
     */
    public const string LIMIT_OUT_OF_RANGE = 'limit_out_of_range' ;

    /**
     * `503`. The API has nothing to send its mails with.
     */
    public const string MAILER_NOT_CONFIGURED = 'mailer_not_configured' ;

    /**
     * `503`. The API is under maintenance. The client waits for the
     * `Retry-After` delay and keeps the session.
     */
    public const string MAINTENANCE = 'maintenance' ;

    /**
     * `400`. The `multipart/form-data` body of a `PUT`, a `PATCH` or a
     * `DELETE` cannot be read. Emitted by
     * {@see \oihana\api\middlewares\MultipartBodyParsing}. In practice,
     * a missing boundary : the client wrote `Content-Type:
     * multipart/form-data` by hand, so its library could not add the
     * `boundary` parameter. The client lets its library write the header.
     */
    public const string MULTIPART_BODY_INVALID = 'multipart_body_invalid' ;

    /**
     * `400`. A service account (M2M) sent an `offset` that is negative,
     * not an integer, or beyond the pagination ceiling
     * (`[pagination] maxLimit`). Emitted by
     * {@see \oihana\api\middlewares\ServicePagination} : left through,
     * such an offset would silently restart at the first page, and a
     * harvester would read it again and again.
     */
    public const string OFFSET_OUT_OF_RANGE = 'offset_out_of_range' ;

    /**
     * `403`. The caller does not hold the permission of the route. Emitted by
     * the `Authorized` middleware. Trying again does not help.
     */
    public const string PERMISSION_DENIED = 'permission_denied' ;

    /**
     * `403`. Nobody gives a permission they do not hold, alone or through a
     * policy. `permission` tells which one is missing, `policy` the policy
     * that holds it, when there is one.
     */
    public const string PERMISSION_NOT_HELD = 'permission_not_held' ;

    /**
     * `403`. The policy is protected : it is not deleted. `policy` tells its
     * name.
     */
    public const string POLICY_PROTECTED = 'policy_protected' ;

    /**
     * `403`. The policy belongs to the system : it is neither renamed nor
     * deleted. `policy` tells its name.
     */
    public const string POLICY_SYSTEM = 'policy_system' ;

    /**
     * `403`. No policy has the key asked, told in `policy`.
     */
    public const string POLICY_UNKNOWN = 'policy_unknown' ;

    /**
     * `422`. The person chosen is not of the type the profile asks for, told
     * in `expected_type`.
     */
    public const string PROFILE_OWNER_MISMATCH = 'profile_owner_mismatch' ;

    /**
     * `422`. An account made from a profile needs both the profile and the
     * person it is for.
     */
    public const string PROFILE_OWNER_REQUIRED = 'profile_owner_required' ;

    /**
     * `422`. Nobody has the key of the person the account is for.
     */
    public const string PROFILE_OWNER_UNKNOWN = 'profile_owner_unknown' ;

    /**
     * `422`. The profile already gives the role of the account : no other role
     * is asked with it.
     */
    public const string PROFILE_SETS_THE_ROLE = 'profile_sets_the_role' ;

    /**
     * `422`. No profile has the key asked.
     */
    public const string PROFILE_UNKNOWN = 'profile_unknown' ;

    /**
     * `422`. The profile gives no role : it must be completed first.
     */
    public const string PROFILE_WITHOUT_ROLE = 'profile_without_role' ;

    /**
     * `403`. A destructive operation targeted a user explicitly marked
     * as `protected: true` in the `users` collection. Emitted by
     * `DELETE /users/{id}`, `PATCH /users/{id}` (`status='disabled'`)
     * and the edge-removal route on `user_has_roles` when the target
     * is a protected user.
     *
     * The flag is materialised by the `auth:protect:user` command and
     * is reserved for the bootstrap superadmin and any future system
     * account that must survive every cleanup operation. The rule
     * cannot be opted out of via permissions.
     */
    public const string PROTECTED_USER = 'protected_user' ;

    /**
     * `429`. The caller exceeded the request quota of its rate-limit rule
     * for the current window. Emitted by the `RateLimit` middleware, with a
     * `Retry-After` header : the client waits that many seconds, then sends
     * the same request again.
     */
    public const string RATE_LIMITED = 'rate_limited' ;

    /**
     * `410`. This version of the API is retired, for good. `details` names the
     * version to use instead. Sending the request again changes nothing.
     */
    public const string RETIRED = 'retired' ;

    /**
     * `403`. The level of the role is out of reach of the caller. `actor_level`
     * tells the level of the caller, `role_level` that of the role, or the one
     * asked for it. A caller gives a role, changes it and changes what is
     * given to it up to their own level, and deletes a role below it only.
     * The highest level of all is reserved to who holds it.
     */
    public const string ROLE_LEVEL_TOO_HIGH = 'role_level_too_high' ;

    /**
     * `409`. Another role has this name.
     */
    public const string ROLE_NAME_ALREADY_USED = 'role_name_already_used' ;

    /**
     * `403`. The role is protected : it is not deleted, and neither its level
     * nor its `default` flag changes. `role` tells its name.
     */
    public const string ROLE_PROTECTED = 'role_protected' ;

    /**
     * `403`. The role belongs to the system : it is neither renamed nor
     * deleted. `role` tells its name.
     */
    public const string ROLE_SYSTEM = 'role_system' ;

    /**
     * `403`. No role has the key asked, told in `role`.
     */
    public const string ROLE_UNKNOWN = 'role_unknown' ;

    /**
     * `404`. No route matches the address : the client built it wrong. A `404`
     * without this reason tells that the resource does not exist, or is not
     * for the caller.
     */
    public const string ROUTE_NOT_FOUND = 'route_not_found' ;

    /**
     * `401`. The service account (M2M) has expired : its `expiresAt` is
     * past, or cannot be read. Emitted by `CheckJwtAuthentication`. The
     * client asks for the service to be renewed ; its keyfile stays the
     * same as long as the key itself has not expired.
     */
    public const string SERVICE_EXPIRED = 'service_expired' ;

    /**
     * `401`. The service account (M2M) is disabled (`active = false`), by an
     * administrator or by its owner. Emitted by `CheckJwtAuthentication`.
     * Retrying does not help : the client asks for the service to be
     * enabled again.
     */
    public const string SERVICE_INACTIVE = 'service_inactive' ;

    /**
     * `403`. The service account (M2M) restricts its client addresses
     * (`allowedIPs`) and the caller's address is not one of them — or could
     * not be resolved, which refuses too. Emitted by
     * `CheckJwtAuthentication`. The client calls from an allowed address,
     * or asks for its new address to be added.
     */
    public const string SERVICE_IP_NOT_ALLOWED = 'service_ip_not_allowed' ;

    /**
     * `409`. Someone else renewed the key of the service at the same moment :
     * theirs is the one that works, and nothing was changed.
     */
    public const string SERVICE_KEY_CHANGED = 'service_key_changed' ;

    /**
     * `403`. The caller owns as many services as allowed ; `limit` tells how
     * many. One is deleted before another is made.
     */
    public const string SERVICE_LIMIT_REACHED = 'service_limit_reached' ;

    /**
     * `409`. The service has no Zitadel account : it has no key to renew.
     */
    public const string SERVICE_NOT_LINKED = 'service_not_linked' ;

    /**
     * `403`. The service belongs to someone else.
     */
    public const string SERVICE_NOT_OWNED = 'service_not_owned' ;

    /**
     * `401`. The session is naturally expired, the refresh failed, the
     * user logged out explicitly, or the session is unknown. The UI
     * should redirect to the standard re-login flow.
     */
    public const string SESSION_EXPIRED = 'session_expired' ;

    /**
     * `403`. A third-party tried to mutate a user that holds the
     * `superadmin` role through the public API. Emitted by
     * `DELETE /users/{id}`, `PATCH /users/{id}` and the role-removal
     * route `DELETE /users/{id}/roles/{superadminKey}` whenever the
     * target user holds `superadmin`.
     *
     * The rule is asymmetric :
     *
     * - Creating a superadmin is allowed (POST `/users` + role, or
     *   `POST /users/{id}/roles/{superadminKey}`) for any caller that
     *   already holds `superadmin` — the level hierarchy authorises
     *   equality.
     * - Mutating an existing superadmin (DELETE, PATCH, role-removal)
     *   is **never** allowed via the public API, even by another
     *   superadmin.
     * - The owner of the account always retains write access via
     *   `PATCH /me`.
     *
     * Destructive operations on a superadmin are reserved for the
     * dedicated CLI command `bun auth:superadmin:delete`, which
     * enforces an audit log, a free-text `--reason` and a fresh
     * superadmin token in `--actor-token`. The rule cannot be opted
     * out of via permissions.
     */
    public const string SUPERADMIN_IMMUTABLE_VIA_API = 'superadmin_immutable_via_api' ;

    /**
     * `401`. The user's tokens were invalidated by a bulk session
     * revocation flow (`tokensInvalidBefore` cutoff set on the user).
     * Returned by {@see \oihana\api\middlewares\CheckJwtAuthentication}
     * when the access token's `iat` claim falls before the cutoff,
     * even when the token is still cryptographically valid and the
     * local session row is still `active=true` (Option B self-service
     * trade-off — the originating session is excluded from the Arango
     * soft-delete but blocked here).
     *
     * Aligned with the vendor `SessionRevocationReason::TOKENS_REVOKED`
     * value : both carry the literal string `'tokens_revoked'` so the
     * HTTP reason field and the Arango stamp stay in sync.
     */
    public const string TOKENS_REVOKED = 'tokens_revoked' ;

    /**
     * `409`. The user already chose a password : a reset is what they need, not
     * an invitation.
     */
    public const string USER_ALREADY_ACTIVATED = 'user_already_activated' ;

    /**
     * `422`. The user has no Zitadel account : no invitation can be made.
     */
    public const string USER_WITHOUT_ACCOUNT = 'user_without_account' ;

    /**
     * `422`. The user has no email address : no invitation can be sent.
     */
    public const string USER_WITHOUT_EMAIL = 'user_without_email' ;

    /**
     * `503`. The Zitadel management client is not configured — the
     * service account key file is missing or unreadable — and the
     * mutation needs it : the user is linked to a Zitadel account
     * that would drift from Arango. Nothing is written ; the cause is
     * logged when the client is built.
     */
    public const string ZITADEL_NOT_CONFIGURED = 'zitadel_not_configured' ;

    /**
     * `502`. Zitadel refused what it was asked, or did not answer : an account,
     * a service, a new key, the code of a reset or of an invitation. Nothing
     * changed ; the client may try again.
     */
    public const string ZITADEL_REFUSED = 'zitadel_refused' ;

    /**
     * `502`. A session revocation initiated locally (admin clicking
     * "revoke" on `/users/{id}/sessions` or a user clicking "log out
     * everywhere else" on `/me/sessions`) succeeded on the Arango
     * side but the propagation to Zitadel via Sessions API v2
     * (`DELETE /v2/sessions/{sessionId}`) failed (transport error,
     * 5xx, timeout). The local row is left flagged `active=false`,
     * but the Zitadel-side refresh token is still alive until the
     * IdP catches up — the admin should retry, or rely on the
     * `auth:sessions:retry-zitadel-revocations` cron / `bun flush`
     * hook to replay the failure asynchronously. UI should surface
     * a transient-error toast indicating partial success.
     */
    public const string ZITADEL_REVOCATION_FAILED = 'zitadel_revocation_failed' ;

    /**
     * `502`. A rollback call to Zitadel (typically restoring the
     * previous email when an admin or the user himself cancels a
     * pending change via DELETE) could not complete. Arango still
     * holds the in-flight `pendingEmail` so the operation can be
     * retried — UI should surface a transient-error toast.
     */
    public const string ZITADEL_ROLLBACK_FAILED = 'zitadel_rollback_failed' ;

    /**
     * `502`. A user-facing mutation that requires Zitadel synchronisation
     * (PATCH names on a user, future flows on email / phone) failed at
     * the OIDC layer — Zitadel returned a 4xx that we cannot map to a
     * caller-facing reason, a 5xx, a transport error, or no response at
     * all. The Arango side is left untouched (we run Zitadel first by
     * design — see `users-lifecycle-ui.md`) so the caller can simply
     * retry once the OIDC layer recovers.
     */
    public const string ZITADEL_SYNC_FAILED = 'zitadel_sync_failed' ;

    /**
     * `502`. The Zitadel verification call failed for a reason other
     * than « invalid code » (transport, 5xx, parse error). Emitted by
     * the public `POST /me/email/confirm` endpoint when Zitadel is
     * unreachable or returns an unexpected payload. The UI should
     * propose a « réessayer » action rather than « lien invalide ».
     */
    public const string ZITADEL_VERIFY_FAILED = 'zitadel_verify_failed' ;
}
