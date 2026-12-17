<?php

namespace oihana\api\helpers\cookies ;

use oihana\enums\http\UriScheme ;
use oihana\http\enums\CookieOption ;
use oihana\http\enums\CookiePriority ;
use oihana\http\enums\SameSite ;

/**
 * Builds the defensive cookie attributes shared by every project site
 * that emits the authentication cookies (`zitadel_access_token` and
 * `zitadel_refresh_token`).
 *
 * Centralises three otherwise duplicated concerns :
 *
 * 1. **Derivation from the configured `baseUrl`** — `Domain` is taken
 *    from the host part, `Secure` is `true` only when the URL starts
 *    with `https`. Both attributes follow the deployment, not the
 *    configuration file.
 * 2. **Project hardening baseline** — when `$enabled` is `true`, the
 *    helper layers `SameSite=Strict`, `Priority=High`, `Partitioned`
 *    and `Path=/` on top of the vendor defaults (`HttpOnly=true`,
 *    `SameSite=Lax`, no `Priority`, no `Partitioned`). These are the
 *    four attributes the audit identified as missing or too permissive
 *    on the three call sites.
 * 3. **Per-environment overrides** — `$overrides` is merged last, so a
 *    `config.toml` can downgrade `SameSite` to `Lax` for a development
 *    setup where NextJS and the API live under different eTLD+1
 *    (typical of `localhost:3010` ↔ `my-api.localhost`).
 *
 * **Kill switch semantics** : `$enabled = false` short-circuits the
 * hardening pass. Only `Domain` + `Secure` are returned, leaving the
 * vendor defaults (`HttpOnly=true`, `SameSite=Lax`, `Path=/`) to take
 * over. Used as a break-glass when a baseline attribute breaks an
 * unexpected client.
 *
 * Example (typical production call site):
 * ```php
 * use function oihana\api\helpers\cookies\buildAuthCookieOptions ;
 * use function oihana\http\helpers\cookies\buildSetCookieHeader ;
 *
 * $cookieOptions = buildAuthCookieOptions( $this->baseUrl ) ;
 *
 * $response = $response->withHeader
 * (
 *     HttpHeader::SET_COOKIE ,
 *     buildSetCookieHeader( 'access_token' , $accessToken , 3600 , $cookieOptions ) ,
 * ) ;
 * // access_token=…; Path=/; Max-Age=3600; SameSite=Strict; HttpOnly;
 * //   Secure; Domain=api.example.com; Priority=High; Partitioned
 * ```
 *
 * Example with a TOML-driven override (development without HTTPS) :
 * ```php
 * $cookieOptions = buildAuthCookieOptions
 * (
 *     'http://localhost:8000' ,
 *     [ CookieOption::SAME_SITE => SameSite::LAX ] ,
 * ) ;
 * // Domain=localhost; Path=/; SameSite=Lax; HttpOnly; (no Secure; no Partitioned effect)
 * ```
 *
 * Example with the kill switch off :
 * ```php
 * $cookieOptions = buildAuthCookieOptions( $this->baseUrl , [] , enabled : false ) ;
 * // Domain=api.example.com; Secure  (vendor defaults : HttpOnly=true, SameSite=Lax)
 * ```
 *
 * @param string                                 $baseUrl   The application
 *      base URL. Used to derive `Domain` (host) and `Secure` (https only).
 * @param array<string, bool|string|null>        $overrides Optional per-key
 *      overrides keyed with `oihana\http\enums\CookieOption` constants.
 *      Only `SAME_SITE`, `PRIORITY`, `PARTITIONED` and `PATH` are honored —
 *      `DOMAIN` and `SECURE` are always derived from `$baseUrl`. A `null`
 *      entry skips the override (keeps the baseline default).
 * @param bool                                   $enabled   When `false`,
 *      skips the project hardening baseline and returns only the
 *      derived `Domain` + `Secure` pair. Vendor defaults of
 *      {@see \oihana\http\helpers\cookies\buildSetCookieHeader} then
 *      apply on the call site.
 *
 * @return ($enabled is true
 *     ? array{domain: string, secure: bool, path: string, sameSite: string, priority: string, partitioned: bool}
 *     : array{domain: string, secure: bool}
 * ) Options ready to be passed to
 *      {@see \oihana\http\helpers\cookies\buildSetCookieHeader} or
 *      {@see \oihana\http\helpers\cookies\expireSetCookieHeader}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\helpers\cookies
 */
function buildAuthCookieOptions( string $baseUrl , array $overrides = [] , bool $enabled = true ) :array
{
    $domain = parse_url( $baseUrl , PHP_URL_HOST ) ?: '' ;
    $secure = str_starts_with( $baseUrl , UriScheme::HTTPS ) ;

    if( !$enabled )
    {
        return
        [
            CookieOption::DOMAIN => $domain ,
            CookieOption::SECURE => $secure ,
        ] ;
    }

    // Pull overrides individually so the returned shape stays strictly
    // typed for PHPStan. Each override is silently dropped when it is
    // null (`?? null` chain) or when it does not match the expected
    // scalar type — protects against malformed TOML entries.

    $pathOverride        = $overrides[ CookieOption::PATH        ] ?? null ;
    $sameSiteOverride    = $overrides[ CookieOption::SAME_SITE   ] ?? null ;
    $priorityOverride    = $overrides[ CookieOption::PRIORITY    ] ?? null ;
    $partitionedOverride = $overrides[ CookieOption::PARTITIONED ] ?? null ;

    return
    [
        CookieOption::DOMAIN      => $domain ,
        CookieOption::SECURE      => $secure ,
        CookieOption::PATH        => is_string( $pathOverride        ) ? $pathOverride        : '/'                  ,
        CookieOption::SAME_SITE   => is_string( $sameSiteOverride    ) ? $sameSiteOverride    : SameSite::STRICT     ,
        CookieOption::PRIORITY    => is_string( $priorityOverride    ) ? $priorityOverride    : CookiePriority::HIGH ,
        CookieOption::PARTITIONED => is_bool  ( $partitionedOverride ) ? $partitionedOverride : true                 ,
    ] ;
}
