<?php

namespace oihana\api\helpers\session ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\auth\Session ;

use function oihana\http\helpers\ips\anonymizeIp ;

/**
 * Returns what a session becomes once anonymized : the attributes to write over the ones it has.
 *
 * What tells whose session it was goes : the key of the account, its identifier at the identity provider, the user agent, the
 * hash of the token, the metadata. The IP keeps its network only. The application, the dates and the reason of the revocation
 * stay, so that the sessions can still be counted.
 *
 * 🔑 **The identifier is cleared, never replaced by a hash.** Whoever holds the list of the accounts computes the hash of each
 * one, and finds the name again.
 *
 * @param object $session The session, as it is stored.
 *
 * @return array<string, object|string|null> The attributes to write. A `null` has to reach the store : a write that leaves the
 *                                           nulls out would clear nothing.
 *
 * @example
 * ```php
 * anonymizedSession( (object) [ 'userId' => '42' , 'ip' => '203.0.113.42' , 'clientId' => 'the-application' ] ) ;
 * // [ 'identifier' => null , 'ip' => '203.0.113.0' , 'metadata' => {} , 'tokenHash' => null , 'userAgent' => null , 'userId' => null ]
 * ```
 *
 * @package oihana\api\helpers\session
 * @author  Marc Alcaraz
 */
function anonymizedSession( object $session ) :array
{
    return
    [
        Schema::IDENTIFIER  => null ,
        Session::IP         => anonymizeIp( isset( $session->ip ) ? (string) $session->ip : null ) ,
        Session::METADATA   => (object) [] ,
        Session::TOKEN_HASH => null ,
        Session::USER_AGENT => null ,
        Session::USER_ID    => null ,
    ] ;
}
