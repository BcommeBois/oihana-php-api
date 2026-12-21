<?php

namespace oihana\api\mail\helpers;

use oihana\api\enums\Config;
use oihana\enums\mail\SmtpSecurity;

/**
 * Builds a Symfony Mailer SMTP DSN from an `[smtp]` configuration section.
 *
 * Behaviour:
 * - `string` → returned as-is (already a DSN), or `null` when empty.
 * - `array`  → built from `host` / `port` / `username` / `password` / `secure` /
 *              `timeout`.
 *              An explicit, non-empty `dsn` key short-circuits and is returned
 *              verbatim ; a missing or empty `host` yields `null` (no SMTP).
 * - `null` → `null`.
 *
 * The optional `secure` key maps onto the DSN scheme and default port via
 * {@see SmtpSecurity}: `ssl` / `smtps` → `smtps://` (port 465), `none` /
 * `plain` → `smtp://` (port 25), and anything else — including an absent or
 * unknown value — falls back to STARTTLS (`smtp://`, port 587). An explicit
 * `port` always overrides the scheme default. Credentials are URL-encoded.
 *
 * The optional `timeout` is the longest each step of the exchange with the server
 * lasts, in seconds — not the whole sending ; a value that is not a positive number
 * is ignored, and PHP's `default_socket_timeout` applies. A ready DSN carries its own.
 *
 * @param array<array-key,mixed>|string|null $smtp The `[smtp]` config section,
 *                                                 a ready DSN string, or `null`.
 *
 * @return string|null The SMTP DSN, or `null` when no `host` / `dsn` is set.
 *
 * @package oihana\api\mail\helpers
 * @author  Marc Alcaraz (eKameleon)
 */
function buildSmtpDsn( array|string|null $smtp ) :?string
{
    if( is_string( $smtp ) )
    {
        return $smtp !== '' ? $smtp : null ;
    }

    if( $smtp === null )
    {
        return null ;
    }

    $dsn = $smtp[ Config::DSN ] ?? null ;

    if( is_string( $dsn ) && $dsn !== '' )
    {
        return $dsn ;
    }

    $host = $smtp[ Config::HOST ] ?? null ;

    if( !is_string( $host ) || $host === '' )
    {
        return null ;
    }

    $secure = $smtp[ Config::SECURE ] ?? null ;
    $secure = is_string( $secure ) ? $secure : null ;

    $port = $smtp[ Config::PORT ] ?? null ;
    $port = ( is_int( $port ) || ( is_string( $port ) && $port !== '' ) )
          ? $port
          : SmtpSecurity::defaultPort( $secure ) ;

    $user = $smtp[ Config::USERNAME ] ?? null ;
    $user = is_string( $user ) ? $user : null ;

    $password = $smtp[ Config::PASSWORD ] ?? null ;
    $password = is_string( $password ) ? $password : null ;

    $userinfo = '' ;

    if( $user !== null && $user !== '' )
    {
        $userinfo = rawurlencode( $user ) ;

        if( $password !== null )
        {
            $userinfo .= ':' . rawurlencode( $password ) ;
        }

        $userinfo .= '@' ;
    }

    $timeout = $smtp[ Config::TIMEOUT ] ?? null ;
    $query   = is_numeric( $timeout ) && (float) $timeout > 0
             ? '?' . http_build_query( [ Config::TIMEOUT => $timeout ] )
             : '' ;

    return SmtpSecurity::scheme( $secure ) . '://' . $userinfo . $host . ':' . $port . $query ;
}
