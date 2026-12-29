<?php

namespace oihana\api\auth ;

use Memcached ;

/**
 * The locks the API sets itself.
 *
 * To close every session of an account, the API locks it in Zitadel, then unlocks it at once : Zitadel tells that lock as it
 * tells one that follows too many wrong passwords. The API writes here that it is about to lock an account, and the alert of
 * the locks looks here first.
 *
 * One announcement excuses one lock. It is forgotten after {@see self::TTL} seconds.
 *
 * @package oihana\api\auth
 * @author  Marc Alcaraz
 */
class ExpectedAccountLocks
{
    /**
     * Creates the list of the expected locks.
     *
     * @param Memcached $memcached What keeps them.
     */
    public function __construct( private readonly Memcached $memcached ) {}

    /**
     * What every key begins with.
     */
    public const string KEY_PREFIX = 'account:lock:expected:' ;

    /**
     * The seconds an announcement is kept : Zitadel tells a lock a little after it.
     */
    public const int TTL = 300 ;

    /**
     * Tells that the API is about to lock an account.
     *
     * @param string $identifier The identifier of the account in Zitadel.
     *
     * @return void
     */
    public function expect( string $identifier ) :void
    {
        $this->memcached->set( self::KEY_PREFIX . $identifier , 1 , self::TTL ) ;
    }

    /**
     * Takes the announcement of a lock back : used once, or when the lock was not set.
     *
     * @param string $identifier The identifier of the account in Zitadel.
     *
     * @return bool Whether a lock was expected.
     */
    public function take( string $identifier ) :bool
    {
        return $this->memcached->delete( self::KEY_PREFIX . $identifier ) ;
    }
}
