<?php

namespace oihana\api\auth\casbin ;

use Memcached ;
use Throwable ;

use Casbin\Enforcer ;
use Casbin\Exceptions\CasbinException ;
use Casbin\Model\Model ;
use Casbin\Persist\Adapter ;

use Psr\Log\LoggerInterface ;

/**
 * A Casbin enforcer that loads its policy only when a decision has to be
 * computed, and serves the computed decisions from Memcached under a policy
 * version.
 *
 * 🔑 **Why.** The plain enforcer reloads the whole `rbac` collection — thousands
 * of lines — and rebuilds its role links on **every** request, to answer a
 * question whose answer only changes at an administration action. Measured :
 * about fifty milliseconds per request, on every route a token authenticates.
 *
 * 🔑 **How.** The enforcer is built with its model only : no adapter at that
 * point, so Casbin loads nothing. `enforce()` and
 * `getImplicitPermissionsForUser()` look Memcached up first, under a key carrying
 * the {@see PolicyVersion} ; on a miss the policy is loaded, once per process,
 * the decision computed and written back. Every write — a policy added or
 * removed, a user or a role deleted — loads the policy first, so Casbin updates
 * a complete model, then raises the version so that no worker keeps a stale
 * decision.
 *
 * 🚨 **Three guarantees the callers rely on.** A write updates the model in memory
 * **and** the store in the same request (Casbin `autoSave`), so the caller that
 * just wrote reads right ; the version is raised **after** the write succeeded,
 * never before ; and a decision is kept only under the version its policy was
 * loaded with. A request that is running when a right changes ends with the policy
 * it read, and the next one reads the new policy.
 *
 * **Fail-open on the cache, never on the decision** : an unreachable Memcached
 * means every decision is computed, exactly as before.
 *
 * @package oihana\api\auth\casbin
 * @author  Marc Alcaraz
 */
class MemcachedEnforcer extends Enforcer
{
    /**
     * Creates a new MemcachedEnforcer instance.
     *
     * @param Model                $model   The Casbin model, already loaded from its file.
     * @param Adapter              $adapter The policy adapter, consulted on the first decision only.
     * @param Memcached            $store   The shared Memcached connection. Named apart from Casbin's own `$cache`.
     * @param PolicyVersion        $version The policy version the cached decisions are keyed on.
     * @param int                  $ttl     The lifetime of a cached decision, in seconds — a safety net under the version.
     * @param LoggerInterface|null $log     Optional logger. Named apart from Casbin's own `$logger`.
     *
     * @throws CasbinException
     */
    public function __construct
    (
        Model                    $model ,
        Adapter                  $adapter ,
        protected Memcached        $store ,
        protected PolicyVersion    $version ,
        protected int              $ttl = self::DEFAULT_TTL ,
        protected ?LoggerInterface $log = null ,
    )
    {
        parent::__construct( $model ) ; // model only : Casbin loads no policy without an adapter.
        $this->setAdapter( $adapter ) ;
    }

    /**
     * The default lifetime of a cached decision, in seconds.
     */
    public const int DEFAULT_TTL = 300 ;

    /**
     * The prefix of every cache key.
     */
    public const string PREFIX = 'casbin:' ;

    /**
     * The kinds of cached decisions.
     */
    protected const string DECISION    = 'decision' ;
    protected const string PERMISSIONS = 'permissions' ;

    /**
     * The key a cached value is stored under, so that a cached `false` is told
     * from a miss.
     */
    protected const string VALUE = 'value' ;

    /**
     * The version of the policy when this process loaded it, or `null` when it did not.
     */
    protected ?int $loadedVersion = null ;

    /**
     * @inheritDoc
     *
     * @throws CasbinException
     */
    public function addGroupingPolicy( ...$params ) :bool
    {
        return $this->write( fn() :bool => parent::addGroupingPolicy( ...$params ) ) ;
    }

    /**
     * @inheritDoc
     *
     * @throws CasbinException
     */
    public function addPolicy( ...$params ) :bool
    {
        return $this->write( fn() :bool => parent::addPolicy( ...$params ) ) ;
    }

    /**
     * @inheritDoc
     *
     * @throws CasbinException
     */
    public function deleteRole( string $role ) :bool
    {
        return $this->write( fn() :bool => parent::deleteRole( $role ) ) ;
    }

    /**
     * @inheritDoc
     *
     * @throws CasbinException
     */
    public function deleteUser( string $user ) :bool
    {
        return $this->write( fn() :bool => parent::deleteUser( $user ) ) ;
    }

    /**
     * Decides, from the cache when it already knows.
     *
     * @param mixed ...$rvals The request values : subject, domain, object, action.
     *
     * @return bool
     *
     * @throws CasbinException
     */
    public function enforce( ...$rvals ) :bool
    {
        $version = $this->version->current() ;
        $key     = $this->key( self::DECISION , $rvals , $version ) ;
        $hit     = $this->read( $key ) ;

        if ( is_bool( $hit ) )
        {
            return $hit ;
        }

        $this->load() ;

        $allowed = parent::enforce( ...$rvals ) ;

        $this->store( $key , $allowed , $version ) ;

        return $allowed ;
    }

    /**
     * Lists the implicit permissions of a user, from the cache when it already knows.
     *
     * @param string $user      The subject.
     * @param string ...$domain The domain.
     *
     * @return array<int, array<int, string>>
     *
     * @throws CasbinException
     */
    public function getImplicitPermissionsForUser( string $user , string ...$domain ) :array
    {
        $version = $this->version->current() ;
        $key     = $this->key( self::PERMISSIONS , [ $user , ...$domain ] , $version ) ;
        $hit     = $this->read( $key ) ;

        if ( is_array( $hit ) )
        {
            return self::tuples( $hit ) ;
        }

        $this->load() ;

        $permissions = self::tuples( parent::getImplicitPermissionsForUser( $user , ...$domain ) ) ;

        $this->store( $key , $permissions , $version ) ;

        return $permissions ;
    }

    /**
     * Loads the policy and remembers it : the next decision will not load it again.
     *
     * The version is read before the policy : a write that lands while the policy is being read leaves the two apart, and
     * no decision is kept.
     *
     * @return void
     *
     * @throws CasbinException
     */
    public function loadPolicy() :void
    {
        $version = $this->version->current() ;

        parent::loadPolicy() ;

        $this->loadedVersion = $version ;
    }

    /**
     * @inheritDoc
     *
     * @throws CasbinException
     */
    public function removeGroupingPolicy( ...$params ) :bool
    {
        return $this->write( fn() :bool => parent::removeGroupingPolicy( ...$params ) ) ;
    }

    /**
     * @inheritDoc
     *
     * @throws CasbinException
     */
    public function removePolicy( ...$params ) :bool
    {
        return $this->write( fn() :bool => parent::removePolicy( ...$params ) ) ;
    }

    /**
     * Builds the cache key of a decision : the prefix, the policy version, the
     * kind, and a digest of the request values.
     *
     * @param string                  $kind    The kind of decision.
     * @param array<array-key, mixed> $parts   The request values.
     * @param int                     $version The policy version.
     *
     * @return string
     */
    protected function key( string $kind , array $parts , int $version ) :string
    {
        return self::PREFIX . $version . ':' . $kind . ':' . hash( 'xxh128' , (string) json_encode( $parts ) ) ;
    }

    /**
     * Loads the policy from the adapter, once per process.
     *
     * @return void
     *
     * @throws CasbinException
     */
    protected function load() :void
    {
        if ( $this->loadedVersion === null )
        {
            $this->loadPolicy() ;
        }
    }

    /**
     * Reads a cached decision : `null` on a miss, on a cache failure, or on a
     * value that is not the one this class wrote.
     *
     * @param string $key The cache key.
     *
     * @return mixed
     */
    protected function read( string $key ) :mixed
    {
        try
        {
            $entry = $this->store->get( $key ) ;

            return is_array( $entry ) && array_key_exists( self::VALUE , $entry ) ? $entry[ self::VALUE ] : null ;
        }
        catch ( Throwable $exception )
        {
            $this->log?->warning( 'MemcachedEnforcer : the cache cannot be read, ' . $exception->getMessage() ) ;
            return null ;
        }
    }

    /**
     * Writes a decision to the cache, wrapped so that a `false` is told from a miss.
     *
     * 🚨 A decision computed on a policy loaded under another version is not kept : the policy changed since, and the
     * decision would be served to every request that follows, until its lifetime ends.
     *
     * @param string $key     The cache key.
     * @param mixed  $value   The decision.
     * @param int    $version The policy version the key carries.
     *
     * @return void
     */
    protected function store( string $key , mixed $value , int $version ) :void
    {
        if ( $version !== $this->loadedVersion )
        {
            return ;
        }

        try
        {
            $this->store->set( $key , [ self::VALUE => $value ] , $this->ttl ) ;
        }
        catch ( Throwable $exception )
        {
            $this->log?->warning( 'MemcachedEnforcer : the cache cannot be written, ' . $exception->getMessage() ) ;
        }
    }

    /**
     * Gives a cached value back the shape Casbin promises : a list of tuples of
     * strings, whatever the cache handed over.
     *
     * @param array<array-key, mixed> $value The cached value.
     *
     * @return array<int, array<int, string>>
     */
    protected static function tuples( array $value ) :array
    {
        $tuples = [] ;

        foreach ( $value as $tuple )
        {
            if ( is_array( $tuple ) )
            {
                $tuples[] = array_values( array_map( static fn( mixed $part ) :string => is_scalar( $part ) ? (string) $part : '' , $tuple ) ) ;
            }
        }

        return $tuples ;
    }

    /**
     * Runs a write on a loaded policy, and raises the version when it succeeded.
     *
     * @param callable():bool $operation The parent's write.
     *
     * @return bool Whether the write changed the policy.
     *
     * @throws CasbinException
     */
    protected function write( callable $operation ) :bool
    {
        $this->load() ;

        $changed = $operation() ;

        if ( $changed )
        {
            $this->version->invalidate() ;
        }

        return $changed ;
    }
}
