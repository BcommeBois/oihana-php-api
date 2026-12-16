<?php

declare( strict_types = 1 );

namespace oihana\api\helpers\routing ;

use oihana\enums\Char;

/**
 * Normalises a URL path for comparison: trims any trailing slash and collapses an empty string
 * down to the root `/`, so `/foo` and `/foo/` are interchangeable.
 *
 * @param string $value The raw path or pattern.
 *
 * @return string The normalised form.
 *
 * @example
 * ```php
 * normalizeUrlPath( '/login/' ) ; // '/login'
 * normalizeUrlPath( ''        ) ; // '/'
 * normalizeUrlPath( '///'     ) ; // '/'
 * ```
 */
function normalizeUrlPath( string $value ) :string
{
    $trimmed = rtrim( $value , Char::SLASH ) ;
    return $trimmed === Char::EMPTY ? Char::SLASH : $trimmed ;
}
