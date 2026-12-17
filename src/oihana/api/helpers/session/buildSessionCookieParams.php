<?php

namespace oihana\api\helpers\session ;

use oihana\enums\http\UriScheme ;
use oihana\http\enums\SameSite ;
use oihana\http\enums\SessionCookieParam ;

/**
 * Builds the hardened parameters for PHP's native session cookie
 * (`PHPSESSID`), ready to be passed to {@see session_set_cookie_params()}
 * **before** {@see session_start()}.
 *
 * The native session is load-bearing for the PKCE login flow: it carries
 * the `state`, the `code_verifier` and the `id_token` across the OAuth
 * handshake. Hardening its cookie therefore protects real secrets, not an
 * empty container.
 *
 * Attributes:
 *
 * - **`Secure`** — derived from `$baseUrl` (`true` only when it starts with
 *   `https`), exactly like the application cookies.
 * - **`HttpOnly`** — always `true`: the session id is never readable from
 *   JavaScript.
 * - **`SameSite=Lax`** — **forced, not configurable**. The OAuth callback
 *   (`/callback`) is a top-level GET navigation initiated by the identity
 *   provider's redirect. `Lax` is sent on such navigations; `Strict` would
 *   be dropped when the provider is cross-site, leaving `$_SESSION` empty
 *   at the callback and breaking the `state` check (login failure). `Lax`
 *   is the correct, universal setting for an OAuth-handshake session cookie.
 * - **`Path=/`** — scope over the whole API.
 *
 * `Priority` and `Partitioned` are intentionally absent: PHP's
 * `session_set_cookie_params()` API does not support them. `Domain` is left
 * unset so the cookie stays host-only (the safer default — it is not
 * broadened across sub-domains).
 *
 * **Kill switch** — `$enabled = false` returns `[]`, so the caller skips
 * `session_set_cookie_params()` entirely and PHP's `php.ini`
 * (`session.cookie_*`) defaults apply. Shares the
 * `[security.cookies] enabled` switch with the application cookies.
 *
 * @param string $baseUrl The application base URL. Used to derive `Secure`
 *                        (https only).
 * @param bool   $enabled When `false`, returns an empty array (no hardening).
 *
 * @return ($enabled is true
 *     ? array{lifetime: int, path: non-empty-string, secure: bool, httponly: bool, samesite: 'Lax'}
 *     : array{}
 * ) Parameters ready for {@see session_set_cookie_params()}, or an empty
 *      array when hardening is disabled.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\helpers\session
 */
function buildSessionCookieParams( string $baseUrl , bool $enabled = true ) :array
{
    if( !$enabled )
    {
        return [] ;
    }

    return
    [
        SessionCookieParam::LIFETIME  => 0 ,
        SessionCookieParam::PATH      => '/' ,
        SessionCookieParam::SECURE    => str_starts_with( $baseUrl , UriScheme::HTTPS ) ,
        SessionCookieParam::HTTP_ONLY => true ,
        SessionCookieParam::SAME_SITE => SameSite::LAX ,
    ] ;
}
