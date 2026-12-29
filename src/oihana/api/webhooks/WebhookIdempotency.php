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
 * Only a key that exists makes a duplicate : when Memcached does not answer, the event is handled — twice is better than
 * never. A handler that fails calls `release()`, so that the next delivery is handled.
 *
 * The TTL must outlive the longest expected retry tail of the provider.
 * 24 hours leave a comfortable margin without bloating Memcached.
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
     * What Memcached answers when the key exists : the first code with its text protocol, the second with the binary one.
     */
    private const array CLAIMED = [ Memcached::RES_NOTSTORED , Memcached::RES_DATA_EXISTS ] ;

    /**
     * Gives an event id back : its handler failed, and the next delivery must be handled.
     *
     * @param string $eventId The event id.
     *
     * @return void
     */
    public function release( string $eventId ) :void
    {
        $this->memcached->delete( $this->keyPrefix . $eventId ) ;
    }

    /**
     * Atomically reserves an event id.
     *
     * @param string $eventId The event id.
     *
     * @return bool `true` when the caller must handle the event : it is the first to claim the id, or Memcached does not
     *              answer. `false` when the id is already claimed (= it must dedupe).
     */
    public function reserve( string $eventId ) :bool
    {
        return $this->memcached->add( $this->keyPrefix . $eventId , 1 , $this->ttl )
            || !in_array( $this->memcached->getResultCode() , self::CLAIMED , true ) ;
    }
}
