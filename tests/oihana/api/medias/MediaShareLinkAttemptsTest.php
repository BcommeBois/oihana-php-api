<?php

namespace tests\oihana\api\medias ;

use Memcached ;

use oihana\api\medias\MediaShareLinkAttempts ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaShareLinkAttempts} : the wrong passwords a link takes.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareLinkAttempts::class )]
final class MediaShareLinkAttemptsTest extends TestCase
{
    use MediaCountersTrait ;

    public function testALinkTakesSoManyWrongPasswordsAndNoMore() :void
    {
        $attempts = new MediaShareLinkAttempts( $this->memcached() , 3 , 86400 ) ;

        $this->assertSame( [ true , true , true , false , false ] , array_map( static fn() :bool => $attempts->take( '9001' ) , range( 1 , 5 ) ) ) ;
        $this->assertTrue( $attempts->take( '9002' ) , 'another link has its own' ) ;
    }

    public function testTellsHowManyTriesTheLinkTookInTheWindow() :void
    {
        $attempts = new MediaShareLinkAttempts( $this->memcached() , 2 , 86400 ) ;

        $this->assertSame( [ 1 , 2 , 3 , 4 ] , array_map( static fn() :int => $attempts->attempt( '9001' ) , range( 1 , 4 ) ) ) ;
        $this->assertFalse( $attempts->take( '9001' ) , 'the entry closed once the limit was passed' ) ;
        $this->assertSame( 1 , $attempts->attempt( '9002' ) , 'another link has its own' ) ;
    }

    public function testARightPasswordIsNotCounted() :void
    {
        $attempts = new MediaShareLinkAttempts( $this->memcached() , 2 , 86400 ) ;

        for ( $i = 0 ; $i < 10 ; $i++ )
        {
            $this->assertTrue( $attempts->take( '9001' ) ) ;
            $attempts->giveBack( '9001' ) ;
        }
    }

    public function testTellsHowLongToWait() :void
    {
        $wait = new MediaShareLinkAttempts( $this->createStub( Memcached::class ) )->retryAfter() ;

        $this->assertGreaterThanOrEqual( 1 , $wait ) ;
        $this->assertLessThanOrEqual( MediaShareLinkAttempts::WINDOW , $wait ) ;
    }
}
