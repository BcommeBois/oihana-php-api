<?php

namespace oihana\api\enums\traits;

/**
 * Configuration constants for the authentication and authorization system.
 *
 * Provides keys for the TOML configuration sections related to:
 * - General auth settings (enabled, passthrough, seed, etc.)
 * - Zitadel identity provider (issuer, JWKS, apps, service account)
 * - Casbin RBAC policy engine
 *
 * @package oihana\api\enums\traits
 * @author  Marc Alcaraz
 */
trait AuthConfigTrait
{
    // ------- Auth

    public const string AUTH        = 'auth' ;
    public const string AUTH_API    = 'api' ;
    public const string CASBIN      = 'casbin' ;
    public const string ENABLED     = 'enabled' ;
    public const string IDENTIFIER  = 'identifier' ;
    public const string MODEL       = 'model' ;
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

    public const string DEFAULT_EXPIRATION = 'defaultExpiration' ;
    public const string SELF_SERVICE_QUOTA = 'selfServiceQuota' ;
    public const string SERVICES           = 'services' ;

    // ------- The log of the service accounts
    //
    // `[auth.services.log]` sub-section, read by the `m2m` logger and the
    // ServiceAccessLog middleware : `enabled`, `maxQueryLength` (characters)
    // and `retention` (days a file is kept).

    public const string LOG              = 'log' ;
    public const string MAX_QUERY_LENGTH = 'maxQueryLength' ;
    public const string RETENTION        = 'retention' ;

    // ------- Zitadel

    public const string ZITADEL         = 'zitadel' ;
    public const string APPS            = 'apps' ;
    public const string ISSUER          = 'issuer' ;
    public const string JWKS_URI        = 'jwks_uri' ;
    public const string PKCE_CLIENT_ID  = 'pkce_client_id' ;
    public const string PROJECT_ID      = 'project_id' ;
    public const string SERVICE_ACCOUNT = 'service_account' ;

    // Zitadel webhooks (Actions / Targets). [zitadel.webhooks] groups one
    // subsection per Cible configured in the Zitadel console — each
    // [zitadel.webhooks.<key>] carries event / label / route / secret.
    // The catalog (oihana\zitadel\webhooks\ZitadelWebhookCatalog) parses
    // this section at boot. Each WEBHOOK_* constant below is the canonical
    // <key> identifying one webhook descriptor.
    public const string WEBHOOKS                  = 'webhooks' ;
    public const string WEBHOOK_PASSWORD_CHANGED  = 'password_changed' ;

    // ------- Roles

    public const string ROLES     = 'roles'    ;
    public const string MIN_LEVEL = 'minLevel' ;
    public const string MAX_LEVEL = 'maxLevel' ;

    /**
     * Name of the role automatically assigned to a freshly created user
     * (and whose permissions are copied onto a freshly created role).
     * Read from the `[auth.roles]` TOML section ; falls back to the
     * controllers' own default when the key is absent.
     */
    public const string DEFAULT_ROLE = 'defaultRole' ;

    // ------- Rate Limiting

    public const string RATE_LIMIT = 'rateLimit' ;
    public const string ROUTES     = 'routes' ;

    // ------- Audit
    //
    // Retention keys (ANONYMIZE_AFTER / PURGE_AFTER) are shared with the
    // Sessions section below — both `[audit]` and `[sessions]` use the same
    // `anonymizeAfter` / `purgeAfter` key names.

    public const string AUDIT         = 'audit' ;
    public const string EXCLUDE_PATHS = 'excludePaths' ;

    // ------- Sessions

    public const string SESSIONS        = 'sessions' ;
    public const string DURATION        = 'duration' ;
    public const string MAX_PER_USER    = 'maxPerUser' ;
    public const string ANONYMIZE_AFTER = 'anonymizeAfter' ;
    public const string PURGE_AFTER     = 'purgeAfter' ;

    // ------- Invitations

    public const string INVITATIONS    = 'invitations'    ;
    public const string EXPIRATION     = 'expiration'     ;
    public const string MAX_RESEND     = 'maxResend'      ;
    public const string REDIRECT_URL   = 'redirectUrl'    ;
    public const string ACTIVATION_URL = 'activationUrl'  ;
    public const string ERROR_URL      = 'errorUrl'       ;

    // ------- Password reset (custom flow — MJML mail + NextJS UI)

    public const string PASSWORD_RESET = 'passwordReset' ;
    public const string TTL_SECONDS    = 'ttlSeconds'    ;
    public const string CONFIRM_URL    = 'confirmUrl'    ;
}
