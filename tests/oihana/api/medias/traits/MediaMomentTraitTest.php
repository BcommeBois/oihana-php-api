<?php

namespace tests\oihana\api\medias\traits ;

use Closure ;

use oihana\api\medias\traits\MediaMomentTrait ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaMomentTrait} : the current date, those read, those written.
 *
 * @package tests\oihana\api\medias\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( MediaMomentTrait::class )]
final class MediaMomentTraitTest extends TestCase
{
    /**
     * Returns an object that reads and writes dates, on a clock.
     */
    private static function dates( ?Closure $clock = null ) :object
    {
        return new class( $clock )
        {
            use MediaMomentTrait ;

            public function __construct( private readonly ?Closure $clock )
            {
            }

            public function current() :string
            {
                return self::zulu( $this->moment() ) ;
            }

            public function read( ?string $date ) :?string
            {
                $moment = self::momentOf( $date ) ;

                return $moment === null ? null : self::zulu( $moment ) ;
            }
        } ;
    }

    public function testTheCurrentDateIsThatOfTheClock() :void
    {
        $this->assertSame( '2027-01-12T08:00:00Z' , self::dates( static fn() :string => '2027-01-12T08:00:00.123Z' )->current() ) ;
        $this->assertEqualsWithDelta( time() , strtotime( self::dates()->current() ) , 2 , 'the one of the system by default' ) ;
    }

    public function testADateIsReadAndWrittenInUTC() :void
    {
        $dates = self::dates() ;

        $this->assertSame( '2027-01-12T08:00:00Z' , $dates->read( '2027-01-12T09:00:00+01:00' ) ) ;
        $this->assertSame( '2027-01-12T00:00:00Z' , $dates->read( '2027-01-12' ) ) ;
        $this->assertNull( $dates->read( null ) ) ;
        $this->assertNull( $dates->read( ' ' ) ) ;
        $this->assertNull( $dates->read( 'one day' ) ) ;
    }
}
