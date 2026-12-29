<?php

namespace oihana\api\enums\traits;

/**
 * Configuration constants for the authentication and authorization system.
 *
 * Provides keys for the TOML configuration sections related to:
 * - General auth settings (enabled, passthrough, seeds, roles, services)
 * - Zitadel identity provider (issuer, JWKS, apps, service account, webhooks)
 * - Casbin RBAC policy engine
 * - Rate limiting
 * - Audit logs and sessions, with how long each is kept
 * - Invitations and forgotten passwords
 *
 * @package oihana\api\enums\traits
 * @author  Marc Alcaraz
 */
trait AuthConfigTrait
{
    // ------- Auth

    /**
     * `[auth]` — the section of the authentication and of the authorization.
     */
    public const string AUTH = 'auth' ;

    /**
     * `[auth.api]` — what the API is called : {@see self::IDENTIFIER}, and the name people read.
     */
    public const string AUTH_API = 'api' ;

    /**
     * `[auth.casbin]` — the settings of Casbin, which decides the permissions : {@see self::MODEL}.
     */
    public const string CASBIN = 'casbin' ;

    /**
     * `enabled` — whether what a section sets is on. Shared by every section that can be switched off.
     */
    public const string ENABLED = 'enabled' ;

    /**
     * `[auth.api] identifier` — the Casbin domain : the policies are written and read under it. Changing it leaves without
     * permission everyone whose policies were written under the former one.
     */
    public const string IDENTIFIER = 'identifier' ;

    /**
     * `[auth.casbin] model` — the file of the Casbin model, which tells how a request is matched to a policy.
     */
    public const string MODEL = 'model' ;

    /**
     * `[auth] passthrough` — the paths of the authentication itself, answered without a token nor a permission. Each one is exact,
     * or a pattern : `:name` for one segment, `*`, `**`.
     */
    public const string PASSTHROUGH = 'passthrough' ;

    /**
     * How many seconds a client is told to wait (`Retry-After`) when the API
     * could not verify its token because the identity provider did not answer.
     */
    public const string UNAVAILABLE_RETRY_AFTER = 'unavailableRetryAfter' ;

    /**
     * List of seed file names or paths to import into the auth catalog.
     * Accepts a single string (`seeds = "auth-seed"`) or an array
     * (`seeds = ["auth-seed", "business-seed", "/abs/path.toml"]`).
     * Each entry is resolved via {@see self::SEEDS_PATH} when relative.
     */
    public const string SEEDS = 'seeds' ;

    /**
     * Optional base directory used to resolve relative entries of
     * {@see self::SEEDS}. Defaults to the project's `configs/` folder
     * when omitted.
     */
    public const string SEEDS_PATH = 'seedsPath' ;

    // ------- Services (M2M service-account quota)
    //
    // `[auth.services]` sub-section. Pulled by the `/me/services` and
    // `/services` DI fragments to wire the self-service quota and the
    // default token expiration on the controllers.

    /**
     * `[auth.services] defaultExpiration` — how long a service made without `expiresAt` stays valid, as an ISO 8601 duration
     * (`P1Y`). Empty : until it is disabled or deleted.
     */
    public const string DEFAULT_EXPIRATION = 'defaultExpiration' ;

    /**
     * `[auth.services] selfServiceQuota` — how many services one user may own through `POST /me/services`.
     */
    public const string SELF_SERVICE_QUOTA = 'selfServiceQuota' ;

    /**
     * `[auth.services]` — the settings of the service accounts (M2M).
     */
    public const string SERVICES = 'services' ;

    // ------- The log of the service accounts
    //
    // `[auth.services.log]` sub-section, read by the `m2m` logger and the
    // ServiceAccessLog middleware : `enabled`, `maxQueryLength` (characters)
    // and `retention` (days a file is kept).

    /**
     * `[auth.services.log]` — the settings of the log of the service accounts.
     */
    public const string LOG = 'log' ;

    /**
     * `[auth.services.log] maxQueryLength` — how many characters of the query string are written. Defaults to
     * {@see \oihana\api\middlewares\ServiceAccessLog::DEFAULT_MAX_QUERY_LENGTH}.
     */
    public const string MAX_QUERY_LENGTH = 'maxQueryLength' ;

    /**
     * `[auth.services.log] retention` — how many days a file of the log is kept. Defaults to
     * {@see \oihana\api\middlewares\ServiceAccessLog::DEFAULT_RETENTION}.
     */
    public const string RETENTION = 'retention' ;

    // ------- Zitadel

    /**
     * `[zitadel]` — the section of the identity provider.
     */
    public const string ZITADEL = 'zitadel' ;

    /**
     * `[zitadel.apps]` — the applications declared at the identity provider : {@see self::PKCE_CLIENT_ID}.
     */
    public const string APPS = 'apps' ;

    /**
     * `[zitadel] issuer` — the address of the identity provider, and the `iss` a token must carry.
     */
    public const string ISSUER = 'issuer' ;

    /**
     * `[zitadel] jwks_uri` — the address of the public keys the signature of a token is checked with.
     */
    public const string JWKS_URI = 'jwks_uri' ;

    /**
     * `[zitadel.apps] pkce_client_id` — the client id of the application people sign in with, through a browser.
     */
    public const string PKCE_CLIENT_ID = 'pkce_client_id' ;

    /**
     * `[zitadel] project_id` — the project of the API at the identity provider, and the audience a token is issued for.
     */
    public const string PROJECT_ID = 'project_id' ;

    /**
     * `[zitadel] service_account` — the path of the key file of the account the API manages the identity provider with. A secret :
     * the file stays out of the repository.
     */
    public const string SERVICE_ACCOUNT = 'service_account' ;

    // Zitadel webhooks (Actions / Targets). [zitadel.webhooks] groups one
    // subsection per Cible configured in the Zitadel console — each
    // [zitadel.webhooks.<key>] carries event / label / route / secret.
    // The catalog (oihana\zitadel\webhooks\ZitadelWebhookCatalog) parses
    // this section at boot. Each WEBHOOK_* constant below is the canonical
    // <key> identifying one webhook descriptor.

    /**
     * `[zitadel.webhooks]` — the calls received from the identity provider, one sub-section each.
     */
    public const string WEBHOOKS = 'webhooks' ;

    /**
     * `[zitadel.webhooks.password_changed]` — the call received when a password changes.
     */
    public const string WEBHOOK_PASSWORD_CHANGED = 'password_changed' ;

    /**
     * `[zitadel.webhooks.password_failed]` — the call received when a wrong password is given.
     */
    public const string WEBHOOK_PASSWORD_FAILED = 'password_failed' ;

    /**
     * `[zitadel.webhooks.user_locked]` — the call received when an account is locked.
     */
    public const string WEBHOOK_USER_LOCKED = 'user_locked' ;

    // ------- Roles

    /**
     * `[auth.roles]` — the bounds of the level of a role, and the default role.
     */
    public const string ROLES = 'roles' ;

    /**
     * `[auth.roles] minLevel` — the lowest level a role may take, whoever asks.
     */
    public const string MIN_LEVEL = 'minLevel' ;

    /**
     * `[auth.roles] maxLevel` — the highest level a role may take, whoever asks.
     */
    public const string MAX_LEVEL = 'maxLevel' ;

    /**
     * Name of the role automatically assigned to a freshly created user
     * (and whose permissions are copied onto a freshly created role).
     * Read from the `[auth.roles]` TOML section ; falls back to the
     * controllers' own default when the key is absent.
     */
    public const string DEFAULT_ROLE = 'defaultRole' ;

    // ------- Rate Limiting

    /**
     * `[rateLimit]` — how many requests a client may send in a given time.
     */
    public const string RATE_LIMIT = 'rateLimit' ;

    /**
     * `routes` — what a section sets by route, or by kind of route : `[rateLimit.routes]`, `[security.body.routes]`.
     */
    public const string ROUTES = 'routes' ;

    // ------- Audit
    //
    // Retention keys (ANONYMIZE_AFTER / PURGE_AFTER) are shared with the
    // Sessions section below — both `[audit]` and `[sessions]` use the same
    // `anonymizeAfter` / `purgeAfter` key names.

    /**
     * `[audit]` — the settings of the audit logs.
     */
    public const string AUDIT = 'audit' ;

    /**
     * `[audit] excludePaths` — the paths no audit log is written for, as glob patterns (`/logs*`).
     */
    public const string EXCLUDE_PATHS = 'excludePaths' ;

    /**
     * `[audit] objectAfter` — how many days what was sent, `object`, is kept in an audit log. `0`, or no key : until the
     * anonymization. {@see \oihana\api\commands\auth\AuthAuditAnonymizeCommand::OBJECT_AFTER}
     */
    public const string OBJECT_AFTER = 'objectAfter' ;

    // ------- Sessions

    /**
     * `[sessions]` — the settings of the sessions.
     */
    public const string SESSIONS = 'sessions' ;

    /**
     * `[sessions] duration` — how long a session lasts, in seconds.
     */
    public const string DURATION = 'duration' ;

    /**
     * `[sessions] maxPerUser` — how many sessions a user may have open. Not applied : nothing in this library reads it.
     */
    public const string MAX_PER_USER = 'maxPerUser' ;

    /**
     * `anonymizeAfter` — how many days a row keeps what tells a person : in `[audit]`, from the day it was written ; in
     * `[sessions]`, from the day the session was revoked.
     */
    public const string ANONYMIZE_AFTER = 'anonymizeAfter' ;

    /**
     * `purgeAfter` — how many days a row is kept before it is deleted, in `[audit]` as in `[sessions]`.
     */
    public const string PURGE_AFTER = 'purgeAfter' ;

    // ------- Invitations

    /**
     * `[invitations]` — the settings of the invitations sent to the new users.
     */
    public const string INVITATIONS = 'invitations' ;

    /**
     * `expiration` — how many hours an invitation, or a request to change an email, may be answered.
     */
    public const string EXPIRATION = 'expiration' ;

    /**
     * `[invitations] maxResend` — how many times an invitation may be sent again.
     */
    public const string MAX_RESEND = 'maxResend' ;

    /**
     * `[invitations] redirectUrl` — where the user goes once the account is activated. An invitation may give its own.
     */
    public const string REDIRECT_URL = 'redirectUrl' ;

    /**
     * `[invitations] activationUrl` — the former address of the page of activation. Nothing in this library reads it :
     * {@see self::CONFIRM_URL} took its place.
     */
    public const string ACTIVATION_URL = 'activationUrl' ;

    /**
     * `[invitations] errorUrl` — the former address of the page of an invitation that cannot be used. Nothing in this library
     * reads it : the page asks `GET /invitations/validate`, which gives the reason.
     */
    public const string ERROR_URL = 'errorUrl' ;

    // ------- Password reset (custom flow — MJML mail + NextJS UI)

    /**
     * `[passwordReset]` — the settings of the forgotten password.
     */
    public const string PASSWORD_RESET = 'passwordReset' ;

    /**
     * `[passwordReset] ttlSeconds` — how long the code of a forgotten password may be used, in seconds.
     */
    public const string TTL_SECONDS = 'ttlSeconds' ;

    /**
     * `confirmUrl` — the address of the page the link of an email opens, in `[invitations]` as in `[passwordReset]`. `{token}` is
     * replaced by the code.
     */
    public const string CONFIRM_URL = 'confirmUrl' ;
}
