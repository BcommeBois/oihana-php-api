<?php

declare( strict_types = 1 );

namespace oihana\api\helpers\urls ;

use oihana\enums\Char;

/**
 * Tells whether a value can follow the API base URL in a `Location` header : a path of this API,
 * and nothing that a browser could read as another site.
 *
 * A value is accepted when it is a string that starts with a single `/`, holds no backslash and no
 * control character. Starting with a single `/` already rules out any scheme (`https:`,
 * `javascript:`) and any host (`@site.example`, `site.example`).
 *
 * The three refusals beyond the leading slash protect the day the base URL is empty, when the value
 * becomes the whole `Location` :
 *
 * - `//site.example` is a scheme-relative URL : the browser leaves for that site ;
 * - browsers read `\` as `/`, so `/\site.example` is the same URL ;
 * - 🚨 browsers strip tabs and line breaks from a URL before parsing it, so `/<tab>/site.example`
 *   becomes `//site.example` — and a PSR-7 header accepts a tab.
 *
 * @param mixed $candidate The value to check, typically a query parameter or a session entry.
 *
 * @return bool True when the value is a path of this API.
 *
 * @phpstan-assert-if-true =string $candidate
 *
 * @example
 * ```php
 * isSafeRedirectPath( '/products?limit=1#top' ) ; // true
 * isSafeRedirectPath( '@site.example'         ) ; // false (not a path)
 * isSafeRedirectPath( '//site.example'        ) ; // false (another site)
 * isSafeRedirectPath( "/\t/site.example"      ) ; // false (control character)
 * isSafeRedirectPath( [ '/products' ]         ) ; // false (not a string)
 * ```
 */
function isSafeRedirectPath( mixed $candidate ) :bool
{
    return is_string( $candidate )
        && str_starts_with( $candidate , Char::SLASH )
        && !str_starts_with( $candidate , Char::DOUBLE_SLASH )
        && !str_contains( $candidate , Char::BACK_SLASH )
        && preg_match( '/[\x00-\x1F\x7F]/' , $candidate ) === 0 ;
}
