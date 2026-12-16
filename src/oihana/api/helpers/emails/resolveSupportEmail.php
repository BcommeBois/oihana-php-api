<?php

namespace oihana\api\helpers\emails ;

use oihana\api\enums\Config ;

/**
 * Resolves the contact address shown in transactional emails (password reset,
 * password changed, email change, invitation…).
 *
 * Returns the first non-blank candidate, in order of preference:
 *
 *  1. `$emailConfig['supportEmail']` — an explicit support address;
 *  2. `$emailConfig['from']`         — a sender declared in the email block;
 *  3. `$smtpConfig['from']`          — the SMTP envelope sender.
 *
 * A value is "blank" when it is null, not a string, or trims to the empty
 * string. This is the key difference from a plain `??` chain: an explicit
 * `supportEmail = ""` in the config is treated as unset and falls back to the
 * sender, instead of yielding an empty `mailto:` in the rendered email.
 *
 * @param array<string,mixed> $emailConfig The `[emails]` config block.
 * @param array<string,mixed> $smtpConfig  The `[smtp]` config block.
 *
 * @return string The resolved address, or '' when no candidate is set.
 *
 * @package oihana\api\helpers\emails
 * @author  Marc Alcaraz
 */
function resolveSupportEmail( array $emailConfig , array $smtpConfig ) :string
{
    $candidates =
    [
        $emailConfig[ Config::SUPPORT_EMAIL ] ?? null ,
        $emailConfig[ Config::FROM          ] ?? null ,
        $smtpConfig [ Config::FROM          ] ?? null ,
    ] ;

    foreach( $candidates as $candidate )
    {
        if( is_string( $candidate ) && trim( $candidate ) !== '' )
        {
            return trim( $candidate ) ;
        }
    }

    return '' ;
}
