<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\MediaDepositLimits ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaDepositLimits} : the most a share link takes.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaDepositLimits::class )]
final class MediaDepositLimitsTest extends TestCase
{
    /**
     * @return array<string, array{int, int, int}>
     */
    public static function unreadable() :array
    {
        return
        [
            'a file of no byte'               => [ 0    , 200 , 2000 ] ,
            'no file'                         => [ 1000 , 0   , 2000 ] ,
            'no room for the largest file'    => [ 1000 , 200 , 999  ] ,
        ] ;
    }

    public function testTheDefaultsOfTheLibrary() :void
    {
        $limits = new MediaDepositLimits() ;

        $this->assertSame( [ 20971520 , 200 , 2147483648 ] , [ $limits->maxBytes , $limits->maxFiles , $limits->maxTotalBytes ] ) ;
    }

    public function testALinkHasRoomForItsLargestFile() :void
    {
        $this->assertSame( 1000 , new MediaDepositLimits( 1000 , 1 , 1000 )->maxTotalBytes ) ;
    }

    #[DataProvider( 'unreadable' )]
    public function testWhatTakesNothingIsRefused( int $maxBytes , int $maxFiles , int $maxTotalBytes ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaDepositLimits( $maxBytes , $maxFiles , $maxTotalBytes ) ;
    }
}
