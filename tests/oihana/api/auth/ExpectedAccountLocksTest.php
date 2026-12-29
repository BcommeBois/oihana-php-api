<?php

namespace tests\oihana\api\auth ;

use oihana\api\auth\ExpectedAccountLocks ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\api\auth\casbin\mocks\InMemoryMemcached ;

/**
 * The locks the API sets itself : announced, then used once.
 */
#[CoversClass( ExpectedAccountLocks::class )]
final class ExpectedAccountLocksTest extends TestCase
{
    public function testAnAnnouncementExcusesOneLockOfOneAccount() :void
    {
        $locks = new ExpectedAccountLocks( new InMemoryMemcached() ) ;

        $locks->expect( 'account-1' ) ;

        $this->assertFalse( $locks->take( 'account-2' ) ) ;
        $this->assertTrue ( $locks->take( 'account-1' ) ) ;
        $this->assertFalse( $locks->take( 'account-1' ) ) ;
    }

    public function testAnAnnouncementIsForgotten() :void
    {
        $memcached = new InMemoryMemcached() ;

        new ExpectedAccountLocks( $memcached )->expect( 'account-1' ) ;

        $this->assertSame( [ 'account:lock:expected:account-1' => 300 ] , $memcached->expirations ) ;
    }

    public function testNoLockIsExpectedWhenMemcachedDoesNotAnswer() :void
    {
        $memcached = new InMemoryMemcached() ;
        $locks     = new ExpectedAccountLocks( $memcached ) ;

        $memcached->down = true ;

        $locks->expect( 'account-1' ) ;

        $this->assertFalse( $locks->take( 'account-1' ) ) ;
    }
}
