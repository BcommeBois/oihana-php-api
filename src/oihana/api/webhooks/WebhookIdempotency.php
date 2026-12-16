<?php

namespace oihana\api\webhooks;

use Memcached;

/**
 * Memcached-backed idempotency reservation for webhook event handlers.
 *
 * Webhook providers (Zitadel, Stripe, GitHub, etc.) almost always retry
 * deliveries when the consumer answers slowly, returns 5xx, or even
 * succeeds but the response is lost in transit. The same business event
 * is therefore likely to land twice. The handler must be a no-op on the
 * second hit — otherwise we would, for instance, revoke a user's
 * sessions twice (idempotent in effect, noisy in audit logs) or, worse,
 * send a "your password just changed" email twice.
 *
 * `reserve()` claims an event id atomically using {@see Memcached::add()},
 * which fails if the key already exists. The first caller wins and gets
 * `true` (= proceed with handling) ; every subsequent caller within the
 * TTL gets `false` (= dedupe — skip).
 *
 * The TTL must outlive the longest expected retry tail of the provider.
 * Zitadel retries for up to a few hours by default ; 24 hours leaves
 * comfortable margin without bloating Memcached.
 *
 * @package oihana\api\webhooks
 * @author  Marc Alcaraz
 */
class WebhookIdempotency
{
    /**
     * Default key prefix. Distinguishes idempotency keys from rate-limit
     * keys and any other Memcached key the API might write.
     */
    public const string KEY_PREFIX_DEFAULT = 'webhook:idempotency:' ;

    /**
     * Default TTL in seconds (24 hours).
     */
    public const int TTL_DEFAULT = 86400 ;

    /**
     * @param Memcached $memcached  Memcached instance shared across the
     *                              app — same one used by the rate-limit
     *                              middleware.
     * @param int       $ttl        Reservation lifetime in seconds.
     * @param string    $keyPrefix  Key prefix prepended to every event id.
     *                              Useful when several providers' webhooks
     *                              live in the same Memcached and you want
     *                              to namespace them (e.g. `webhook:zitadel:`).
     */
    public function __construct
    (
        private readonly Memcached $memcached ,
        private readonly int       $ttl       = self::TTL_DEFAULT ,
        private readonly string    $keyPrefix = self::KEY_PREFIX_DEFAULT
    )
    {}

    /**
     * Atomically reserves an event id.
     *
     * @return bool `true` when the caller is the first to claim the id
     *              (= it must proceed with the handler), `false` when
     *              the id is already claimed (= it must dedupe).
     */
    public function reserve( string $eventId ) :bool
    {
        return $this->memcached->add( $this->keyPrefix . $eventId , 1 , $this->ttl ) ;
    }
}
