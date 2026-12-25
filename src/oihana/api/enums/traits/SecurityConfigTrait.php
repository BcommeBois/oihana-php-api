<?php

namespace oihana\api\enums\traits ;

/**
 * Maps the `[security]` section of the application configuration. Composed
 * into the application's `Config` enum so every key consumed by the security
 * middleware DI fragments is a typed constant — no magic strings.
 *
 * Scopes the `[security.headers]`, `[security.cors]`, `[security.cookies]`,
 * `[security.body]`, `[security.idempotency]`, `[security.proxies]` and `[security.trustedHosts]`
 * sub-sections consumed by
 * {@see \oihana\api\middlewares\SecurityHeaders},
 * {@see \oihana\api\middlewares\Cors},
 * {@see \oihana\api\middlewares\MaxBodySize},
 * {@see \oihana\api\middlewares\ClientIp},
 * {@see \oihana\api\middlewares\Idempotency} and
 * {@see \oihana\api\middlewares\TrustedHosts}. Future security middlewares
 * (CSRF, etc.) extend this trait with their own keys.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums\traits
 */
trait SecurityConfigTrait
{
    /**
     * `[security.cors] allowCredentials` — emit `Access-Control-Allow-Credentials: true`.
     */
    public const string ALLOW_CREDENTIALS = 'allowCredentials' ;

    /**
     * `[security.cors] allowedHeaders` — list of headers allowed on the request.
     */
    public const string ALLOWED_HEADERS = 'allowedHeaders' ;

    /**
     * `[security.trustedHosts] allowedHosts` — allowlist of trusted `Host`
     * names (exact names or `*.domain.tld` patterns). Empty = guard disabled.
     */
    public const string ALLOWED_HOSTS = 'allowedHosts' ;

    /**
     * `[security.cors] allowedMethods` — list of HTTP methods allowed on the request.
     */
    public const string ALLOWED_METHODS = 'allowedMethods' ;

    /**
     * `[security.cors] allowedOrigins` — list of origins (or `"*"`) allowed to call the API.
     */
    public const string ALLOWED_ORIGINS = 'allowedOrigins' ;

    /**
     * `[security.proxies] allowPrivate` — accept private / reserved ranges as a
     * client IP. `false` keeps only publicly routable addresses.
     */
    public const string ALLOW_PRIVATE = 'allowPrivate' ;

    /**
     * `[security.body]` — request body size guard consumed by
     * {@see \oihana\api\middlewares\MaxBodySize}. Rejects an oversized
     * `Content-Length` with `413 Payload Too Large` before parsing.
     */
    public const string BODY = 'body' ;

    /**
     * `[security.cookies]` — defensive baseline applied to the authentication
     * cookies emitted by `CallbackController`, `LogoutController` and the
     * silent-refresh path of `CheckJwtAuthentication`.
     */
    public const string COOKIES = 'cookies' ;

    /**
     * `[security.headers.coop]` — Cross-Origin-Opener-Policy sub-section.
     */
    public const string COOP = 'coop' ;

    /**
     * `[security.headers.corp]` — Cross-Origin-Resource-Policy sub-section.
     */
    public const string CORP = 'corp' ;

    /**
     * `[security.cors]` — Cross-Origin Resource Sharing sub-section.
     */
    public const string CORS = 'cors' ;

    /**
     * `[security.headers.csp]` — Content-Security-Policy directives map.
     */
    public const string CSP = 'csp' ;

    /**
     * `[security.headers.cspHtml]` — Content-Security-Policy directives map
     * applied to `text/html` responses only (the Twig pages). When empty,
     * the strict `csp` map applies to every response.
     */
    public const string CSP_HTML = 'cspHtml' ;

    /**
     * `[security.headers] cspMode` — `enforced` or `report-only`.
     */
    public const string CSP_MODE = 'cspMode' ;

    /**
     * Sub-key `disabled` used by the Permissions-Policy sub-section to carry
     * the list of feature names denied by default.
     */
    public const string DISABLED = 'disabled' ;

    /**
     * `[security.cors] exposedHeaders` — list of headers exposed to the client JS.
     */
    public const string EXPOSED_HEADERS = 'exposedHeaders' ;

    /**
     * `[security.headers.frameOptions]` — X-Frame-Options sub-section.
     */
    public const string FRAME_OPTIONS = 'frameOptions' ;

    /**
     * `[security.headers]` sub-section name.
     */
    public const string HEADERS = 'headers' ;

    /**
     * `[security.idempotency]` — the `Idempotency-Key` guard consumed by
     * {@see \oihana\api\middlewares\Idempotency} : a replayed key gets the first answer again.
     */
    public const string IDEMPOTENCY = 'idempotency' ;

    /**
     * `[security.idempotency] lease` — seconds a running request holds its key.
     */
    public const string LEASE = 'lease' ;

    /**
     * `[security.cors] maxAge` — preflight cache TTL (seconds).
     */
    public const string MAX_AGE = 'maxAge' ;

    /**
     * `[security.body] maxBytes` — maximum accepted request body size in bytes.
     */
    public const string MAX_BYTES = 'maxBytes' ;

    /**
     * `[security.body] multipart` — kill switch of
     * {@see \oihana\api\middlewares\MultipartBodyParsing}, which reads the multipart body of a
     * `PUT`, a `PATCH` or a `DELETE`.
     */
    public const string MULTIPART = 'multipart' ;

    /**
     * `[security.cookies] partitioned` — emit the `Partitioned` cookie
     * attribute (CHIPS) for the authentication cookies. Browsers require
     * `Secure` for this attribute to take effect.
     */
    public const string PARTITIONED = 'partitioned' ;

    /**
     * `[security.headers.corp.paths]` — the Cross-Origin-Resource-Policy by the beginning of a path (`"/files/" =
     * "cross-origin"`), read by {@see \oihana\api\middlewares\SecurityHeaders::CORP_PATHS}.
     */
    public const string PATHS = 'paths' ;

    /**
     * `[security.headers.permissionsPolicy]` — Permissions-Policy sub-section.
     */
    public const string PERMISSIONS_POLICY = 'permissionsPolicy' ;

    /**
     * Sub-key `policy` used by the COOP / CORP / FrameOptions / Referrer-Policy
     * sub-sections to carry their single string value.
     */
    public const string POLICY = 'policy' ;

    /**
     * `[security.cookies] priority` — `Priority` attribute of the authentication
     * cookies. One of `Low`, `Medium`, `High` (see {@see \oihana\http\enums\CookiePriority}).
     * Empty string or `null` skips the attribute.
     */
    public const string PRIORITY = 'priority' ;

    /**
     * `[security.proxies]` — trusted reverse-proxy model consumed by
     * {@see \oihana\api\middlewares\ClientIp} to resolve the real client IP
     * (anti-spoofing of `X-Forwarded-For`).
     */
    public const string PROXIES = 'proxies' ;

    /**
     * `[security.cors] publicPaths` — beginnings of the paths any site may read, without credentials
     * (`[ "/files/" ]`). Every other path keeps `allowedOrigins`.
     */
    public const string PUBLIC_PATHS = 'publicPaths' ;

    /**
     * `[security.headers.referrerPolicy]` — Referrer-Policy sub-section.
     */
    public const string REFERRER_POLICY = 'referrerPolicy' ;

    /**
     * `[security.idempotency] requiredPaths` — path patterns on which a write without an
     * `Idempotency-Key` header is refused with `400`.
     */
    public const string REQUIRED_PATHS = 'requiredPaths' ;

    /**
     * `[security.cookies] sameSite` — `SameSite` attribute of the authentication
     * cookies. One of `Lax`, `Strict`, `None` (see {@see \oihana\http\enums\SameSite}).
     */
    public const string SAME_SITE = 'sameSite' ;

    /**
     * Top-level `[security]` section name in `config.toml`.
     */
    public const string SECURITY = 'security' ;

    /**
     * `[security.trustedHosts]` — `Host` header allowlist consumed by
     * {@see \oihana\api\middlewares\TrustedHosts} to reject Host Header attacks
     * (reset-link / cache poisoning) with `400 Bad Request`.
     */
    public const string TRUSTED_HOSTS = 'trustedHosts' ;

    /**
     * `[security.proxies] trustedProxies` — list of trusted reverse-proxy IPs
     * or CIDR ranges. Empty = trust forwarded headers as-is (legacy / dev).
     */
    public const string TRUSTED_PROXIES = 'trustedProxies' ;

    /**
     * `[security.idempotency] ttl` — seconds a kept response is served again.
     */
    public const string TTL = 'ttl' ;

    /**
     * `[security.proxies] useForwarded` — parse the RFC 7239 `Forwarded` header
     * in addition to `X-Forwarded-For`.
     */
    public const string USE_FORWARDED = 'useForwarded' ;
}
