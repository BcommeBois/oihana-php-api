<?php

namespace oihana\api\controllers\traits;

use oihana\enums\Char;

use function oihana\api\helpers\urls\isSafeRedirectPath;

/**
 * Resolves the path the login flow sends the browser back to once the user is signed in.
 *
 * The consumer glues the path after its base URL. A value that is not a path of this API falls back
 * to the root, so `?redirect=@site.example` can never turn `https://api.example.com` into
 * `https://api.example.com@site.example`, which a browser reads as the site `site.example`.
 *
 * Relies on the PSR-3 `$logger` property of the consumer, which every
 * `oihana\controllers\Controller` provides.
 *
 * @package oihana\api\controllers\traits
 * @author  Marc Alcaraz
 */
trait RedirectPathTrait
{
    /**
     * Returns the candidate when it is a path of this API, the root otherwise.
     *
     * An absent or empty candidate falls back silently : nothing was asked. A refused one is logged as
     * a warning, JSON-encoded so that a line break slipped into the value cannot forge a log line.
     *
     * @param mixed $candidate The requested path : the `redirect` query parameter, or its session copy.
     *
     * @return string A path that starts with a single `/`.
     */
    protected function redirectPath( mixed $candidate ) :string
    {
        if( $candidate === null || $candidate === Char::EMPTY )
        {
            return Char::SLASH ;
        }

        if( isSafeRedirectPath( $candidate ) )
        {
            return $candidate ;
        }

        $this->logger?->warning( 'Redirect refused, the root is used instead: ' . json_encode( $candidate , JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) ) ;

        return Char::SLASH ;
    }
}
