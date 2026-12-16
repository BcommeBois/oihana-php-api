<?php

namespace oihana\api\auth\casbin ;

use Memcached ;
use Throwable ;

use Psr\Log\LoggerInterface ;

use oihana\interfaces\Invalidable ;

/**
 * The version of the authorization policy, shared by every PHP worker through
 * Memcached.
 *
 * Every cached Casbin decision ({@see MemcachedEnforcer}) carries this version in
 * its key : raising it orphans the whole cache at once, with no key to list and
 * nothing to delete. It is raised by every write into the `rbac` collection —
 * the model declares this service under `Arango::INVALIDATES`, so a policy added
 * by the API, removed by a cascade or rewritten by `auth:sync:policies` takes
 * effect on the next request.
 *
 * **Fail-open by design** : an unreachable Memcached answers a version that
 * never matches, so every decision is computed and nothing is served stale.
 *
 * @package oihana\api\auth\casbin
 * @author  Marc Alcaraz
 */
class PolicyVersion implements Invalidable
{
    /**
     * Creates a new PolicyVersion instance.
     *
     * @param Memcached            $cache  The shared Memcached connection.
     * @param LoggerInterface|null $logger Optional logger.
     */
    public function __construct( protected Memcached $cache , protected ?LoggerInterface $logger = null )
    {
    }

    /**
     * The Memcached key holding the version.
     */
    public const string KEY = 'casbin:policy:version' ;

    /**
     * Returns the current version, seeding it from the clock when none exists.
     *
     * The seed is `add`ed, never `set` : two workers racing on a cold cache both
     * read the one that won, rather than each keeping its own.
     *
     * @return int
     */
    public function current() :int
    {
        try
        {
            $version = $this->cache->get( self::KEY ) ;

            if ( is_numeric( $version ) && (int) $version > 0 )
            {
                return (int) $version ;
            }

            $this->cache->add( self::KEY , time() ) ;

            $version = $this->cache->get( self::KEY ) ;

            return is_numeric( $version ) && (int) $version > 0 ? (int) $version : 0 ;
        }
        catch ( Throwable $exception )
        {
            $this->logger?->warning( 'PolicyVersion : the version cannot be read, ' . $exception->getMessage() ) ;
            return 0 ;
        }
    }

    /**
     * Raises the version : every cached decision is orphaned at once.
     *
     * @return void
     */
    public function invalidate() :void
    {
        try
        {
            if ( $this->cache->increment( self::KEY ) === false )
            {
                $this->cache->set( self::KEY , time() ) ;
            }
        }
        catch ( Throwable $exception )
        {
            $this->logger?->warning( 'PolicyVersion : the version cannot be raised, ' . $exception->getMessage() ) ;
        }
    }
}
