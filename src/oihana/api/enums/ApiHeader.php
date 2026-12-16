<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Project-local custom HTTP header names exchanged between the
 * NextJS-server wrapper and the Slim API.
 *
 * Standard HTTP headers (RFC) live in `oihana\enums\http\HttpHeader`
 * (vendor `oihana/php-enums`). This enum is reserved for application-
 * specific headers that are not part of any RFC and therefore should
 * not pollute the vendor surface.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class ApiHeader
{
    use ConstantsTrait ;

    /**
     * Forwarded by the NextJS-server wrapper alongside the Bearer
     * access token. Carries the Zitadel id_token (signed JWT, RS256)
     * so the API can:
     *
     * - validate the `sub` claim against the access token,
     * - capture the `sid` claim to keep ArangoDB session rows in
     *   sync with the Zitadel session source,
     * - match the `sid` against revoked session rows so the
     *   `isSidRevoked` guardrail can refuse a silent-refresh bootstrap
     *   chained to a terminated Zitadel session.
     *
     * Optional: when the header is absent the middleware falls back
     * to the legacy access-token-only flow (used by M2M clients and
     * legacy callers).
     */
    public const string X_ID_TOKEN = 'X-Id-Token' ;
}
