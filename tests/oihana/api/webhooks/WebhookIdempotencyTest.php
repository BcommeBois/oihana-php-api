<?php

namespace tests\oihana\api\webhooks;

use Memcached;

use oihana\api\webhooks\WebhookIdempotency;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use tests\oihana\api\auth\casbin\mocks\InMemoryMemcached;

/**
 * An event is handled once — and handled anyway when Memcached does not answer, or when its first handling failed.
 */
#[CoversClass( WebhookIdempotency::class )]
class WebhookIdempotencyTest extends TestCase
{
    public function testAnEventIsClaimedOnce() :void
    {
        $idempotency = new WebhookIdempotency( new InMemoryMemcached() ) ;

        $this->assertTrue ( $idempotency->reserve( 'evt_1' ) ) ;
        $this->assertFalse( $idempotency->reserve( 'evt_1' ) ) ;
        $this->assertTrue ( $idempotency->reserve( 'evt_2' ) ) ;
    }

    public function testAnEventGivenBackIsClaimedAgain() :void
    {
        $idempotency = new WebhookIdempotency( new InMemoryMemcached() ) ;

        $idempotency->reserve( 'evt_1' ) ;
        $idempotency->reserve( 'evt_2' ) ;
        $idempotency->release( 'evt_1' ) ;

        $this->assertTrue ( $idempotency->reserve( 'evt_1' ) ) ;
        $this->assertFalse( $idempotency->reserve( 'evt_2' ) ) ;
    }

    public function testEveryEventIsHandledWhenMemcachedDoesNotAnswer() :void
    {
        $memcached   = new InMemoryMemcached() ;
        $idempotency = new WebhookIdempotency( $memcached ) ;

        $memcached->down = true ;

        $this->assertTrue( $idempotency->reserve( 'evt_1' ) ) ;
        $this->assertTrue( $idempotency->reserve( 'evt_1' ) ) ;
    }

    #[TestWith([ Memcached::RES_NOTSTORED   ])]
    #[TestWith([ Memcached::RES_DATA_EXISTS ])]
    public function testBothProtocolsTellADuplicate( int $code ) :void
    {
        $memcached = static::getStubBuilder( Memcached::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'add' , 'getResultCode' ])
            ->getStub() ;

        $memcached->method( 'add'           )->willReturn( false ) ;
        $memcached->method( 'getResultCode' )->willReturn( $code ) ;

        $this->assertFalse( new WebhookIdempotency( $memcached )->reserve( 'evt_1' ) ) ;
    }

    public function testTheKeyAndItsDurationAreSettings() :void
    {
        $memcached = new InMemoryMemcached() ;

        new WebhookIdempotency( $memcached , 3600 , 'webhook:zitadel:' )->reserve( 'evt_1' ) ;

        $this->assertSame( [ 'webhook:zitadel:evt_1' => 3600 ] , $memcached->expirations ) ;
    }

    public function testDefaultsArePinnedToConstants() :void
    {
        // An accidental change would forget the events already stored.
        $this->assertSame( 86400 , WebhookIdempotency::TTL_DEFAULT ) ;
        $this->assertSame( 'webhook:idempotency:' , WebhookIdempotency::KEY_PREFIX_DEFAULT ) ;
    }
}
