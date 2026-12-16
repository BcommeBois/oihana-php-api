<?php

namespace tests\oihana\api\webhooks;

use Memcached;

use oihana\api\webhooks\WebhookIdempotency;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests for {@see WebhookIdempotency}.
 *
 * The contract under test is straightforward: the class is a thin
 * wrapper around {@see Memcached::add()} (which is itself atomic). The
 * tests verify that the wrapper passes the right key, value, and TTL
 * through, and that the boolean from `add()` is forwarded as-is.
 */
#[CoversClass( WebhookIdempotency::class )]
#[AllowMockObjectsWithoutExpectations]
class WebhookIdempotencyTest extends TestCase
{
    private function memcachedMock() :Memcached
    {
        return $this->getMockBuilder( Memcached::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'add' ])
            ->getMock() ;
    }

    public function testReserveReturnsTrueOnFirstCall() :void
    {
        $memcached = $this->memcachedMock() ;
        $memcached->method( 'add' )->willReturn( true ) ;

        $idempotency = new WebhookIdempotency( $memcached ) ;

        $this->assertTrue( $idempotency->reserve( 'evt_abc123' ) ) ;
    }

    public function testReserveReturnsFalseOnDuplicate() :void
    {
        // Memcached::add returns false when the key already exists — that
        // is the duplicate-event signal we rely on.
        $memcached = $this->memcachedMock() ;
        $memcached->method( 'add' )->willReturn( false ) ;

        $idempotency = new WebhookIdempotency( $memcached ) ;

        $this->assertFalse( $idempotency->reserve( 'evt_abc123' ) ) ;
    }

    public function testReservePassesPrefixedKeyAndTtl() :void
    {
        $memcached = $this->memcachedMock() ;
        $memcached
            ->expects( $this->once() )
            ->method( 'add' )
            ->with
            (
                'webhook:zitadel:evt_xyz' ,
                1 ,
                3600
            )
            ->willReturn( true ) ;

        $idempotency = new WebhookIdempotency( $memcached , 3600 , 'webhook:zitadel:' ) ;

        $this->assertTrue( $idempotency->reserve( 'evt_xyz' ) ) ;
    }

    public function testDefaultsArePinnedToConstants() :void
    {
        // Sanity check — protects against an accidental TTL/prefix change
        // that would silently break compatibility with already-stored keys.
        $this->assertSame( 86400 , WebhookIdempotency::TTL_DEFAULT ) ;
        $this->assertSame( 'webhook:idempotency:' , WebhookIdempotency::KEY_PREFIX_DEFAULT ) ;
    }
}
