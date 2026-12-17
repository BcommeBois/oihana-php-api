<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\MediaSize ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\files\enums\ImageFit ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * A named size of a catalogue : read from the configuration, checked, and the dimensions of its copies.
 */
#[CoversClass( MediaSize::class )]
final class MediaSizeTest extends TestCase
{
    public function testASizeIsReadFromTheConfiguration() :void
    {
        $thumb  = MediaSize::fromArray( [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 160 , MediaConfig::HEIGHT => 160 , MediaConfig::FIT => ImageFit::COVER ] , 'products' ) ;
        $medium = MediaSize::fromArray( [ MediaConfig::NAME => 'medium' , MediaConfig::WIDTH => 640 ] , 'products' ) ;

        $this->assertEquals( new MediaSize( 'thumb' , 160 , 160 , ImageFit::COVER ) , $thumb ) ;
        $this->assertEquals( new MediaSize( 'medium' , 640 , null , ImageFit::CONTAIN ) , $medium ) ;
    }

    public function testTheDimensionsOfACopy() :void
    {
        $this->assertSame( [ 160 , 160 ] , new MediaSize( 'thumb'  , 160 , 160 , ImageFit::COVER )->dimensions( 4032 , 3024 ) ) ;
        $this->assertSame( [ 640 , 480 ] , new MediaSize( 'medium' , 640 )->dimensions( 4032 , 3024 ) ) ;
        $this->assertSame( [ 360 , 480 ] , new MediaSize( 'medium' , 640 , 480 )->dimensions( 3024 , 4032 ) ) ;
        $this->assertSame( [ 120 , 90  ] , new MediaSize( 'medium' , 640 )->dimensions( 120 , 90 ) , 'never larger' ) ;
    }

    /**
     * @return array<string, array{0: array<mixed>}>
     */
    public static function unreadableSizes() :array
    {
        return
        [
            'no name'            => [ [ MediaConfig::WIDTH => 160 ] ] ,
            'a dashed name'      => [ [ MediaConfig::NAME => 'extra-large' , MediaConfig::WIDTH => 160 ] ] ,
            'no width'           => [ [ MediaConfig::NAME => 'thumb' ] ] ,
            'a width as text'    => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => '160' ] ] ,
            'a width of zero'    => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 0 ] ] ,
            'a negative height'  => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 160 , MediaConfig::HEIGHT => -1 ] ] ,
            'an unknown fit'     => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 160 , MediaConfig::FIT => 'stretch' ] ] ,
            'a fit not a string' => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 160 , MediaConfig::FIT => 1 ] ] ,
            'an unknown key'     => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 160 , 'quality' => 80 ] ] ,
        ] ;
    }

    /**
     * @param array<mixed> $definition
     */
    #[DataProvider( 'unreadableSizes' )]
    public function testAnUnreadableSizeIsRefused( array $definition ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        MediaSize::fromArray( $definition , 'products' ) ;
    }
}
