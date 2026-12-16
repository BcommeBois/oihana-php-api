<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Stable codes carried in the `reason` field of API error responses
 * (4xx body envelopes).
 *
 * UI clients should route on these codes — `details` remains a
 * human-readable message that may change without notice. The set is
 * deliberately small and grows only when a 4xx response calls for an
 * UX path distinct from the generic re-login or generic-error one.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class ApiReason
{
    use ConstantsTrait ;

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
     * `409`. A POST or PATCH carrying an email address collided with a
     * user that already owns it (active or pending). Emitted by
     * `POST /users` (creation), `POST /me/email` and
     * `POST /users/{id}/email` (change). The UI should surface a
     * dedicated « adresse déjà utilisée » message rather than a
     * generic conflict toast.
     */
    public const string EMAIL_ALREADY_USED = 'email_already_used' ;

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
     * `409`. A destructive operation would have left the system without
     * any active superadmin. Emitted by `DELETE /users/{id}`,
     * `PATCH /users/{id}` (`status='disabled'`) and the edge-removal
     * route that strips a `superadmin` role from a user when the target
     * is the last user holding that role.
     *
     * The rule cannot be opted out of — it is a hard lockout protection,
     * not a permission check. The UI should surface a dedicated
     * « dernier superadmin » message and propose to provision another
     * superadmin first.
     */
    public const string LAST_SUPERADMIN = 'last_superadmin' ;

    /**
     * `403`. The caller tried to mutate a target whose maximum role
     * level is greater than or equal to their own (strict hierarchy
     * rule). Emitted by `LevelHierarchyGuardTrait` on DELETE / PATCH
     * `/users/{id}` and on level-sensitive edge mutations.
     *
     * Body envelope additionally exposes `actor_level` and
     * `target_level` so the UI can display a contextualised message
     * without a second round-trip. The rule can be opted out of with
     * the `users:bypass.level.hierarchy` capability — reserved to
     * service / compliance accounts.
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
     * `503`. The Zitadel management client is not configured — the
     * service account key file is missing or unreadable — and the
     * mutation needs it : the user is linked to a Zitadel account
     * that would drift from Arango. Nothing is written ; the cause is
     * logged when the client is built.
     */
    public const string ZITADEL_NOT_CONFIGURED = 'zitadel_not_configured' ;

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
