<?php

namespace oihana\api\enums ;

use oihana\reflect\traits\ConstantsTrait ;

/**
 * Query parameters that carry a secret and must never be written as-is in a log.
 *
 * No route of the API reads a secret from the query string, but a client can put one there by
 * mistake (`?access_token=…`). The log of the service accounts masks the value of these
 * parameters, matched without regard to case
 * (see {@see \oihana\api\middlewares\ServiceAccessLog}).
 *
 * @author  Marc Alcaraz
 * @package oihana\api\enums
 */
class SensitiveQueryParameter
{
    use ConstantsTrait ;

    /**
     * An OAuth access token (RFC 6750 § 2.3).
     */
    public const string ACCESS_TOKEN = 'access_token' ;

    /**
     * An API key.
     */
    public const string API_KEY = 'api_key' ;

    /**
     * The secret of an OAuth client.
     */
    public const string CLIENT_SECRET = 'client_secret' ;

    /**
     * An OAuth authorization code, or a verification code.
     */
    public const string CODE = 'code' ;

    /**
     * An OpenID Connect id_token.
     */
    public const string ID_TOKEN = 'id_token' ;

    /**
     * A password.
     */
    public const string PASSWORD = 'password' ;

    /**
     * An OAuth refresh token.
     */
    public const string REFRESH_TOKEN = 'refresh_token' ;

    /**
     * A token of any kind.
     */
    public const string TOKEN = 'token' ;
}
