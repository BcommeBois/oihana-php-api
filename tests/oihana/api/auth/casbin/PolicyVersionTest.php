<?php

namespace tests\oihana\api\auth\casbin ;

use PHPUnit\Framework\TestCase ;

use oihana\api\auth\casbin\PolicyVersion ;

use tests\oihana\api\auth\casbin\mocks\InMemoryMemcached ;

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
}
