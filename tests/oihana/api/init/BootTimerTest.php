<?php

namespace tests\oihana\api\init ;

use PHPUnit\Framework\TestCase ;

use oihana\api\init\BootTimer ;

/**
 * The milestones of the boot turn into durations : each step minus the
 * previous one, the first one minus the origin, in the order they were laid.
 */
class BootTimerTest extends TestCase
{
    protected function setUp() :void
    {
        BootTimer::reset() ;
    }

    protected function tearDown() :void
    {
        BootTimer::reset() ;
    }

    public function testTheDurationsAreTheGapsBetweenConsecutiveMilestones() :void
    {
        $origin = microtime( true ) ;

        usleep( 20_000 ) ;
        BootTimer::lap( 'autoload' ) ;
        usleep( 10_000 ) ;
        BootTimer::lap( 'definitions' ) ;
        BootTimer::lap( 'container' ) ;

        $durations = BootTimer::durations( $origin ) ;

        $this->assertSame( [ 'autoload' , 'definitions' , 'container' ] , array_keys( $durations ) , 'the order is the order they were laid' ) ;
        $this->assertGreaterThanOrEqual( 20.0 , $durations[ 'autoload'    ] ) ;
        $this->assertGreaterThanOrEqual( 10.0 , $durations[ 'definitions' ] ) ;
        $this->assertLessThan( 5.0 , $durations[ 'container' ] , 'two milestones laid in a row cost nothing' ) ;

        $laps = BootTimer::laps() ;
        $this->assertEqualsWithDelta( ( $laps[ 'container' ] - $origin ) * 1000.0 , array_sum( $durations ) , 0.01 , 'the durations add up to the whole boot' ) ;
    }

    public function testNoMilestoneNoDuration() :void
    {
        $this->assertSame( [] , BootTimer::durations( microtime( true ) ) ) ;
    }

    public function testAMilestoneLaidBeforeTheOriginIsClampedToZero() :void
    {
        BootTimer::lap( 'autoload' ) ;

        $this->assertSame( [ 'autoload' => 0.0 ] , BootTimer::durations( microtime( true ) + 1.0 ) ) ;
    }
}
