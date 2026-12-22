<?php

namespace tests\oihana\api\medias\traits ;

use Closure ;

use oihana\api\medias\traits\MediaMomentTrait ;
use oihana\core\date\DateFormat ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use function oihana\core\date\formatDate ;

/**
 * Tests of {@see MediaMomentTrait} : the current date, read on a clock.
 *
 * @package tests\oihana\api\medias\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( MediaMomentTrait::class )]
final class MediaMomentTraitTest extends TestCase
{
    /**
     * Returns an object that tells the current date, on a clock.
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
                return formatDate( $this->moment() , DateFormat::ZULU ) ;
            }
        } ;
    }

    public function testTheCurrentDateIsThatOfTheClock() :void
    {
        $this->assertSame( '2027-01-12T08:00:00Z' , self::dates( static fn() :string => '2027-01-12T08:00:00.123Z' )->current() ) ;
        $this->assertEqualsWithDelta( time() , strtotime( self::dates()->current() ) , 2 , 'the one of the system by default' ) ;
    }
}
