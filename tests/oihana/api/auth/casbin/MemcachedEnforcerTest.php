<?php

namespace tests\oihana\api\auth\casbin ;

use Memcached ;
use RuntimeException ;

use Casbin\Model\Model ;
use PHPUnit\Framework\TestCase ;

use oihana\api\auth\casbin\MemcachedEnforcer ;
use oihana\api\auth\casbin\PolicyVersion ;

use tests\oihana\api\auth\casbin\mocks\ArrayAdapter ;
use tests\oihana\api\auth\casbin\mocks\InMemoryMemcached ;

/**
 * The enforcer that loads its policy only when a decision has to be computed,
 * and serves the computed decisions from Memcached under a policy version.
 */
class MemcachedEnforcerTest extends TestCase
{
    private const string DOMAIN = 'my-api' ;

    public function testThePolicyIsNotLoadedBeforeTheFirstDecision() :void
    {
        $adapter = $this->adapter() ;

        $this->enforcer( $adapter , new InMemoryMemcached() ) ;

        $this->assertSame( 0 , $adapter->loads , 'nothing is read from the store at construction' ) ;
    }

    /**
     * 🔑 The second enforcer never asks the store : the decision the first one
     * computed is served from the cache, under the same version.
     */
    public function testADecisionIsComputedOnceAndServedFromTheCacheAfterwards() :void
    {
        $adapter = $this->adapter() ;
        $cache   = new InMemoryMemcached() ;

        $this->assertTrue( $this->enforcer( $adapter , $cache )->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) ) ;
        $this->assertSame( 1 , $adapter->loads ) ;

        $this->assertTrue( $this->enforcer( $adapter , $cache )->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) ) ;
        $this->assertSame( 1 , $adapter->loads , 'the second enforcer served the cached decision without loading' ) ;
    }

    /**
     * 🚨 A refusal is a decision too, and a cached `false` must not read as a miss.
     */
    public function testARefusalIsCachedToo() :void
    {
        $adapter = $this->adapter() ;
        $cache   = new InMemoryMemcached() ;

        $this->assertFalse( $this->enforcer( $adapter , $cache )->enforce( 'user:1' , self::DOMAIN , '/users' , 'DELETE' ) ) ;
        $this->assertFalse( $this->enforcer( $adapter , $cache )->enforce( 'user:1' , self::DOMAIN , '/users' , 'DELETE' ) ) ;
        $this->assertSame( 1 , $adapter->loads ) ;
    }

    public function testTheImplicitPermissionsAreCached() :void
    {
        $adapter = $this->adapter() ;
        $cache   = new InMemoryMemcached() ;

        $first  = $this->enforcer( $adapter , $cache )->getImplicitPermissionsForUser( 'user:1' , self::DOMAIN ) ;
        $second = $this->enforcer( $adapter , $cache )->getImplicitPermissionsForUser( 'user:1' , self::DOMAIN ) ;

        $this->assertSame( [ [ 'admin' , self::DOMAIN , '/me' , 'GET' , 'allow' ] ] , $first ) ;
        $this->assertSame( $first , $second ) ;
        $this->assertSame( 1 , $adapter->loads ) ;
    }

    /**
     * 🔑 A write loads the policy first — Casbin updates a complete model —
     * writes the store, then raises the version : the decisions cached before
     * are orphaned, and the next enforcer computes afresh.
     */
    public function testAWriteLoadsThePolicyRaisesTheVersionAndOrphansTheCachedDecisions() :void
    {
        $adapter = $this->adapter() ;
        $cache   = new InMemoryMemcached() ;
        $version = new PolicyVersion( $cache ) ;

        $this->assertFalse( $this->enforcer( $adapter , $cache , $version )->enforce( 'user:1' , self::DOMAIN , '/users' , 'DELETE' ) ) ;
        $before = $version->current() ;

        $writer = $this->enforcer( $adapter , $cache , $version ) ;
        $this->assertTrue( $writer->addPolicy( 'admin' , self::DOMAIN , '/users' , 'DELETE' , 'allow' ) ) ;

        $this->assertSame( 2 , $adapter->loads , 'the writer loaded the policy before writing' ) ;
        $this->assertSame( [ 'add p, admin, ' . self::DOMAIN . ', /users, DELETE, allow' ] , $adapter->written ) ;
        $this->assertSame( $before + 1 , $version->current() , 'the version is raised after the write' ) ;

        $this->assertTrue( $writer->enforce( 'user:1' , self::DOMAIN , '/users' , 'DELETE' ) , 'the writer reads right at once' ) ;
        $this->assertTrue( $this->enforcer( $adapter , $cache , $version )->enforce( 'user:1' , self::DOMAIN , '/users' , 'DELETE' ) , 'a fresh enforcer no longer sees the refusal' ) ;
    }

    /**
     * 🚨 The policy is read once per request. A right taken back in the middle of a request raises the version : the next
     * decision of that request is computed on the former policy, and must not be kept under the new version.
     */
    public function testARightTakenBackDuringARequestIsRefusedToTheNextOne() :void
    {
        $adapter = $this->adapter() ;
        $cache   = new InMemoryMemcached() ;
        $running = $this->enforcer( $adapter , $cache ) ;

        $this->assertFalse( $running->enforce( 'user:1' , self::DOMAIN , '/users' , 'DELETE' ) , 'the request reads the policy' ) ;
        $this->assertTrue( $this->enforcer( $adapter , $cache )->removePolicy( 'admin' , self::DOMAIN , '/me' , 'GET' , 'allow' ) ) ;

        $this->assertTrue( $running->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) , 'a request ends with the policy it read' ) ;
        $this->assertCount( 1 , $running->getImplicitPermissionsForUser( 'user:1' , self::DOMAIN ) ) ;

        $next = $this->enforcer( $adapter , $cache ) ;

        $this->assertFalse( $next->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) ) ;
        $this->assertSame( [] , $next->getImplicitPermissionsForUser( 'user:1' , self::DOMAIN ) ) ;
    }

    /**
     * The other way round : a right just given is not refused for five minutes.
     */
    public function testARightGivenDuringARequestIsAllowedToTheNextOne() :void
    {
        $adapter = $this->adapter() ;
        $cache   = new InMemoryMemcached() ;
        $running = $this->enforcer( $adapter , $cache ) ;

        $this->assertTrue( $running->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) ) ;
        $this->assertTrue( $this->enforcer( $adapter , $cache )->addPolicy( 'admin' , self::DOMAIN , '/users' , 'DELETE' , 'allow' ) ) ;

        $this->assertFalse( $running->enforce( 'user:1' , self::DOMAIN , '/users' , 'DELETE' ) ) ;
        $this->assertTrue( $this->enforcer( $adapter , $cache )->enforce( 'user:1' , self::DOMAIN , '/users' , 'DELETE' ) ) ;
    }

    /**
     * A right taken back while the policy is being read : what is read may be the former policy, so nothing is kept
     * under the new version.
     */
    public function testARightTakenBackWhileThePolicyIsReadIsRefusedToTheNextRequest() :void
    {
        $cache   = new InMemoryMemcached() ;
        $version = new PolicyVersion( $cache ) ;
        $adapter = new class( $this->adapter()->lines , $version ) extends ArrayAdapter
        {
            public function __construct( array $lines , private readonly PolicyVersion $version ) { parent::__construct( $lines ) ; }

            public function loadPolicy( Model $model ) :void
            {
                parent::loadPolicy( $model ) ;

                if ( $this->loads === 1 )
                {
                    $this->lines = [] ;
                    $this->version->invalidate() ;
                }
            }
        } ;

        $running = $this->enforcer( $adapter , $cache , $version ) ;

        $this->assertFalse( $running->enforce( 'user:1' , self::DOMAIN , '/users' , 'DELETE' ) ) ;
        $this->assertTrue( $running->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) ) ;
        $this->assertFalse( $this->enforcer( $adapter , $cache , $version )->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) ) ;
    }

    /**
     * The second decision of a request is kept as the first one, when the rights did not change.
     */
    public function testEveryDecisionOfARequestIsKeptWhileThePolicyDoesNotChange() :void
    {
        $adapter = $this->adapter() ;
        $cache   = new InMemoryMemcached() ;
        $running = $this->enforcer( $adapter , $cache ) ;

        $running->enforce( 'user:1' , self::DOMAIN , '/me'    , 'GET'    ) ;
        $running->enforce( 'user:1' , self::DOMAIN , '/users' , 'DELETE' ) ;

        $next = $this->enforcer( $adapter , $cache ) ;

        $this->assertTrue ( $next->enforce( 'user:1' , self::DOMAIN , '/me'    , 'GET'    ) ) ;
        $this->assertFalse( $next->enforce( 'user:1' , self::DOMAIN , '/users' , 'DELETE' ) ) ;
        $this->assertSame( 1 , $adapter->loads ) ;
    }

    public function testAWriteThatChangesNothingKeepsTheVersion() :void
    {
        $adapter = $this->adapter() ;
        $cache   = new InMemoryMemcached() ;
        $version = new PolicyVersion( $cache ) ;

        $before = $version->current() ;

        $this->assertFalse( $this->enforcer( $adapter , $cache , $version )->addPolicy( 'admin' , self::DOMAIN , '/me' , 'GET' , 'allow' ) , 'already there' ) ;
        $this->assertSame( $before , $version->current() ) ;
    }

    /**
     * Fail-open on the cache, never on the decision.
     */
    public function testAnUnreachableCacheComputesEveryDecision() :void
    {
        $adapter = $this->adapter() ;
        $cache   = new class extends InMemoryMemcached
        {
            public function get( string $key , ?callable $cache_cb = null , int $get_flags = 0 ) :mixed { throw new RuntimeException( 'no cache' ) ; }
            public function set( string $key , mixed $value , int $expiration = 0 ) :bool { throw new RuntimeException( 'no cache' ) ; }
        } ;

        $this->assertTrue( $this->enforcer( $adapter , $cache )->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) ) ;
        $this->assertTrue( $this->enforcer( $adapter , $cache )->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) ) ;
        $this->assertSame( 2 , $adapter->loads , 'each enforcer loaded and computed' ) ;
    }

    public function testTheCacheKeysCarryThePrefixAndTheVersion() :void
    {
        $cache   = new InMemoryMemcached() ;
        $version = new PolicyVersion( $cache ) ;

        $this->enforcer( $this->adapter() , $cache , $version )->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) ;

        $keys = array_filter( array_keys( $cache->store ) , fn( string $key ) :bool => $key !== PolicyVersion::KEY ) ;

        $this->assertCount( 1 , $keys ) ;
        $this->assertStringStartsWith( MemcachedEnforcer::PREFIX . $version->current() . ':' , (string) reset( $keys ) ) ;
    }

    /**
     * Every write of the policy goes through the same path : the policy is loaded,
     * the store is written, the version is raised when the policy changed.
     */
    public function testEveryWriteRaisesTheVersionWhenThePolicyChanges() :void
    {
        $adapter = $this->adapter() ;
        $cache   = new InMemoryMemcached() ;
        $version = new PolicyVersion( $cache ) ;
        $writer  = $this->enforcer( $adapter , $cache , $version ) ;
        $start   = $version->current() ;

        $this->assertTrue( $writer->addGroupingPolicy( 'user:2' , 'admin' , self::DOMAIN ) ) ;
        $this->assertTrue( $writer->enforce( 'user:2' , self::DOMAIN , '/me' , 'GET' ) ) ;

        $this->assertTrue( $writer->removeGroupingPolicy( 'user:2' , 'admin' , self::DOMAIN ) ) ;
        $this->assertFalse( $writer->enforce( 'user:2' , self::DOMAIN , '/me' , 'GET' ) ) ;

        $this->assertTrue( $writer->removePolicy( 'admin' , self::DOMAIN , '/me' , 'GET' , 'allow' ) ) ;
        $this->assertFalse( $writer->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) ) ;

        $this->assertSame( $start + 3 , $version->current() ) ;
        $this->assertSame
        (
            [
                'add g, user:2, admin, ' . self::DOMAIN ,
                'remove g, user:2, admin, ' . self::DOMAIN ,
                'remove p, admin, ' . self::DOMAIN . ', /me, GET, allow' ,
            ] ,
            $adapter->written ,
        ) ;
    }

    public function testDeletingAUserRaisesTheVersion() :void
    {
        $cache   = new InMemoryMemcached() ;
        $version = new PolicyVersion( $cache ) ;
        $writer  = $this->enforcer( $this->adapter() , $cache , $version ) ;
        $start   = $version->current() ;

        $this->assertTrue( $writer->deleteUser( 'user:1' ) ) ;
        $this->assertFalse( $writer->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) ) ;
        $this->assertSame( $start + 1 , $version->current() ) ;
    }

    public function testDeletingARoleRaisesTheVersion() :void
    {
        $cache   = new InMemoryMemcached() ;
        $version = new PolicyVersion( $cache ) ;
        $writer  = $this->enforcer( $this->adapter() , $cache , $version ) ;
        $start   = $version->current() ;

        $this->assertTrue( $writer->deleteRole( 'admin' ) ) ;
        $this->assertFalse( $writer->enforce( 'user:1' , self::DOMAIN , '/me' , 'GET' ) ) ;
        $this->assertSame( $start + 1 , $version->current() ) ;
    }

    // ----------------------------------------------------------------- helpers

    private function adapter() :ArrayAdapter
    {
        return new ArrayAdapter
        ([
            'p, admin, ' . self::DOMAIN . ', /me, GET, allow' ,
            'g, user:1, admin, ' . self::DOMAIN ,
        ]) ;
    }

    private function enforcer( ArrayAdapter $adapter , Memcached $cache , ?PolicyVersion $version = null ) :MemcachedEnforcer
    {
        return new MemcachedEnforcer
        (
            model   : Model::newModelFromFile( dirname( __DIR__ , 5 ) . '/configs/rbac.conf' ) ,
            adapter : $adapter ,
            store   : $cache ,
            version : $version ?? new PolicyVersion( $cache ) ,
        ) ;
    }
}
