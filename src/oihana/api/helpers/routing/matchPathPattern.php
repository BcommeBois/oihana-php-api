<?php

declare( strict_types = 1 );

namespace oihana\api\helpers\routing ;

use oihana\enums\Char;

/**
 * Matches a request path against a path pattern.
 *
 * Supports four syntaxes, from the most strict to the most flexible:
 *
 * - **Exact** — a plain pattern like `/login` matches only `/login`.
 *   This is the default for any pattern containing no `:` or `*` : a pattern is never a prefix,
 *   so `/` matches the root alone.
 * - **Named parameter** — `:name` stands for a single non-slash segment.
 *   Example: `/users/:id/sessions` matches `/users/42/sessions` but
 *   neither `/users//sessions` nor `/users/42/sessions/9`.
 * - **Segment wildcard** — `*` matches one segment (no slash).
 *   Example: `/assets/*` matches `/assets/logo.svg` but not
 *   `/assets/img/logo.svg`.
 * - **Deep wildcard** — `**` matches any substring including slashes.
 *   Example: `/assets/**` matches `/assets/logo.svg` and
 *   `/assets/img/dark/bg.webp`.
 *
 * Both pattern and path are normalised via {@see normalizeUrlPath()}
 * before comparison, so trailing slashes never influence the result.
 *
 * Implementation notes:
 * - Patterns without `:` or `*` take the fast path (string equality) —
 *   no regex compilation.
 * - `**` is substituted before `*` so the greedy case wins over the
 *   segment one when both are present in the same pattern.
 * - `preg_quote()` escapes the colon prefix to `\:`, which is why the
 *   named-parameter pattern looks for a literal backslash-colon.
 *
 * @param string $pattern The declared pattern.
 * @param string $path    The incoming request path.
 *
 * @return bool True when the path is covered by the pattern.
 *
 * @example
 * ```php
 * matchPathPattern( '/login'              , '/login' ) ;                 // true
 * matchPathPattern( '/login'              , '/login/google' ) ;          // false (exact)
 * matchPathPattern( '/'                   , '/products' ) ;              // false (exact)
 * matchPathPattern( '/users/:id/sessions' , '/users/42/sessions' ) ;     // true
 * matchPathPattern( '/users/:id/sessions' , '/users/42/sessions/5' ) ;   // false
 * matchPathPattern( '/assets/*'           , '/assets/logo.svg' ) ;       // true
 * matchPathPattern( '/assets/*'           , '/assets/img/logo.svg' ) ;   // false
 * matchPathPattern( '/assets/**'          , '/assets/img/logo.svg' ) ;   // true
 * ```
 */
function matchPathPattern( string $pattern , string $path ) :bool
{
    if( $pattern === Char::EMPTY )
    {
        return false ;
    }

    $pattern = normalizeUrlPath( $pattern ) ;
    $path    = normalizeUrlPath( $path    ) ;

    // Fast path: plain string equality (also covers the root `/` case).
    if( $pattern === $path )
    {
        return true ;
    }

    // Fast path: no placeholder syntax → no possible match beyond equality.
    if( !str_contains( $pattern , Char::COLON ) && !str_contains( $pattern , Char::ASTERISK ) )
    {
        return false ;
    }

    $regex = preg_quote( $pattern , Char::HASH ) ;

    // `:name` → one non-slash segment.
    // preg_quote escapes `:` to `\:`, so the source pattern looks for
    // a literal backslash followed by a colon, then a standard PHP
    // identifier (letter/underscore + word characters).
    $regex = (string) preg_replace( '#\\\\:[a-zA-Z_]\w*#' , '[^/]+' , $regex ) ;

    // `**` → deep wildcard (crosses slashes). Must run BEFORE `*`.
    $regex = str_replace( '\*\*' , '.*' , $regex ) ;

    // `*` → single-segment wildcard (one or more non-slash characters).
    $regex = str_replace( '\*' , '[^/]+' , $regex ) ;

    return (bool) preg_match( '#^' . $regex . '$#' , $path ) ;
}
