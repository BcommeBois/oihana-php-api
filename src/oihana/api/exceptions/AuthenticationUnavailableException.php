<?php

namespace oihana\api\exceptions;

use Throwable;

use oihana\exceptions\http\Error503;

/**
 * A token the API could not check, because what it needs to check it could not
 * be reached — as opposed to a token it checked and turned down.
 *
 * Verifying a JWT takes the public keys of the identity provider, and renewing
 * one takes its token endpoint. When neither a cached key nor the provider
 * answers, nothing can be said of the token : it may be perfectly good.
 *
 * 🚨 **This is not a session that expired.** Answering `401` here tells every
 * client to drop its session and send the user to the sign-in page — which is
 * served by the very provider that is down. Every account is signed out by an
 * outage their tokens survived. This exception is what lets the middleware
 * answer `503` instead, and the client keep its session and try again.
 *
 * 🔑 **The sentence is fixed.** It names no host, no address and no setting : it
 * goes out in the `details` of the answer.
 *
 * @package oihana\api\exceptions
 * @author  Marc Alcaraz
 */
class AuthenticationUnavailableException extends Error503
{
    /**
     * Creates a new AuthenticationUnavailableException instance.
     *
     * @param Throwable|null $previous What stopped the check, kept for the logs and never shown.
     */
    public function __construct( ?Throwable $previous = null )
    {
        parent::__construct( self::DETAILS , previous : $previous ) ;
    }

    /**
     * The sentence the answer carries.
     */
    public const string DETAILS = 'The authentication could not be verified for now, try again in a moment' ;
}
