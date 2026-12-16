<?php

namespace tests\oihana\api\auth\casbin ;

use RuntimeException ;

use PHPUnit\Framework\TestCase ;

use Psr\Log\LogLevel ;

use oihana\api\auth\casbin\PolicyVersion ;

use tests\oihana\api\auth\casbin\mocks\InMemoryMemcached ;
use tests\oihana\api\middlewares\RecordingLogger ;

/**
 * The policy version every cached Casbin decision is keyed on : seeded once,
 * stable until raised, raised by one at each invalidation.
 */
class PolicyVersionTest extends TestCase
{
    public function testTheVersionIsSeededOnceAndStays() :void
    {
        $cache   = new InMemoryMemcached() ;
        $version = new PolicyVersion( $cache ) ;

        $first  = $version->current() ;
        $second = $version->current() ;

        $this->assertGreaterThan( 0 , $first ) ;
        $this->assertSame( $first , $second ) ;
        $this->assertSame( $first , $cache->store[ PolicyVersion::KEY ] ) ;
    }

    public function testAnInvalidationRaisesTheVersionByOne() :void
    {
        $cache   = new InMemoryMemcached() ;
        $version = new PolicyVersion( $cache ) ;

        $before = $version->current() ;
        $version->invalidate() ;

        $this->assertSame( $before + 1 , $version->current() ) ;
    }

    public function testAnInvalidationOnAColdCacheSeedsTheVersion() :void
    {
        $cache   = new InMemoryMemcached() ;
        $version = new PolicyVersion( $cache ) ;

        $version->invalidate() ;

        $this->assertGreaterThan( 0 , $version->current() ) ;
    }

    /**
     * An unreachable cache never stops the write of the policy : the failure is
     * written down, and the decisions cached before will expire on their own.
     */
    public function testAnInvalidationTheCacheRefusesIsLoggedAndSwallowed() :void
    {
        $cache = new class extends InMemoryMemcached
        {
            public function increment( string $key , int $offset = 1 , int $initial_value = 0 , int $expiry = 0 ) :int|false
            {
                throw new RuntimeException( 'no cache' ) ;
            }
        } ;

        $logger = new RecordingLogger() ;

        new PolicyVersion( $cache , $logger )->invalidate() ;

        $this->assertCount( 1 , $logger->lines ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertStringContainsString( 'no cache' , $logger->lines[ 0 ][ 'message' ] ) ;
    }
}
