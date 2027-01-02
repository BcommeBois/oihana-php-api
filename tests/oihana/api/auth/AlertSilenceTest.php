<?php

namespace tests\oihana\api\auth ;

use oihana\api\auth\AlertSilence ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\api\auth\casbin\mocks\InMemoryMemcached ;

/**
 * One email for the first gesture of someone on a record, none for the next ones, and never a silence after an email that stayed.
 *
 * @package tests\oihana\api\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( AlertSilence::class )]
final class AlertSilenceTest extends TestCase
{
    /**
     * What remembers the emails sent.
     */
    private InMemoryMemcached $memcached ;

    /**
     * The number of emails sent.
     */
    private int $sent = 0 ;

    protected function setUp() :void
    {
        $this->memcached = new InMemoryMemcached() ;
        $this->sent      = 0 ;
    }

    public function testOnlyTheFirstGestureOfSomeoneOnARecordSendsItsEmail() :void
    {
        $silence = new AlertSilence( $this->memcached ) ;

        $this->assertTrue ( $silence->unlessSilent( 'account-1' , 'service:41' , $this->send( ... ) ) ) ;
        $this->assertFalse( $silence->unlessSilent( 'account-1' , 'service:41' , $this->send( ... ) ) ) ;
        $this->assertSame ( 1 , $this->sent ) ;
    }

    public function testSomeoneElseOrAnotherRecordSendsItsOwn() :void
    {
        $silence = new AlertSilence( $this->memcached ) ;

        $silence->unlessSilent( 'account-1' , 'service:41' , $this->send( ... ) ) ;
        $silence->unlessSilent( 'account-2' , 'service:41' , $this->send( ... ) ) ;
        $silence->unlessSilent( 'account-1' , 'service:42' , $this->send( ... ) ) ;

        $this->assertSame( 3 , $this->sent ) ;
    }

    public function testTheSilenceLastsAsLongAsAskedFromTheFirstEmail() :void
    {
        new AlertSilence( $this->memcached       )->unlessSilent( 'account-1' , 'service:41' , $this->send( ... ) ) ;
        new AlertSilence( $this->memcached , 60  )->unlessSilent( 'account-1' , 'service:42' , $this->send( ... ) ) ;
        new AlertSilence( $this->memcached , 600 )->unlessSilent( 'account-1' , 'service:42' , $this->send( ... ) ) ;

        $this->assertSame( [ AlertSilence::SECONDS , 60 ] , array_values( $this->memcached->expirations ) ) ;
    }

    public function testTheKeyCarriesNoIdentifier() :void
    {
        new AlertSilence( $this->memcached )->unlessSilent( 'account-1' , 'service:41' , $this->send( ... ) ) ;

        $key = (string) array_key_first( $this->memcached->store ) ;

        $this->assertStringStartsWith( AlertSilence::KEY_PREFIX , $key ) ;
        $this->assertStringNotContainsString( 'account-1' , $key ) ;
    }

    /**
     * 🚨 An email that could not leave must not silence the next one.
     */
    public function testAnEmailThatCouldNotLeaveSilencesNothing() :void
    {
        $silence = new AlertSilence( $this->memcached ) ;

        $this->assertFalse( $silence->unlessSilent( 'account-1' , 'service:41' , static fn() :bool => false ) ) ;
        $this->assertTrue ( $silence->unlessSilent( 'account-1' , 'service:41' , $this->send( ... ) ) ) ;
    }

    /**
     * 🚨 A Memcached that does not answer must not silence the alerts.
     */
    public function testAMemcachedThatDoesNotAnswerSilencesNothing() :void
    {
        $this->memcached->down = true ;

        $silence = new AlertSilence( $this->memcached ) ;

        $this->assertTrue( $silence->unlessSilent( 'account-1' , 'service:41' , $this->send( ... ) ) ) ;
        $this->assertTrue( $silence->unlessSilent( 'account-1' , 'service:41' , $this->send( ... ) ) ) ;
    }

    public function testWithoutSecondsEachGestureSendsItsEmail() :void
    {
        foreach( [ 0 , -1 ] as $seconds )
        {
            $silence = new AlertSilence( $this->memcached , $seconds ) ;

            $silence->unlessSilent( 'account-1' , 'service:41' , $this->send( ... ) ) ;
            $silence->unlessSilent( 'account-1' , 'service:41' , $this->send( ... ) ) ;
        }

        $this->assertSame( 4  , $this->sent ) ;
        $this->assertSame( [] , $this->memcached->store ) ;
    }

    public function testTheLengthIsToldInMinutesRoundedUp() :void
    {
        $this->assertSame( 15 , new AlertSilence( $this->memcached       )->minutes() ) ;
        $this->assertSame( 2  , new AlertSilence( $this->memcached , 61  )->minutes() ) ;
        $this->assertSame( 0  , new AlertSilence( $this->memcached , 0   )->minutes() ) ;
        $this->assertSame( 0  , new AlertSilence( $this->memcached , -90 )->minutes() ) ;
    }

    /**
     * Sends an email.
     *
     * @return bool It always leaves.
     */
    private function send() :bool
    {
        $this->sent++ ;

        return true ;
    }
}
