<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\MediaCapture ;
use oihana\api\medias\enums\MediaCaptureType ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\constants\Oihana ;

/**
 * What a catalogue offers to make on the spot : read from its rules, checked, and its duration always told.
 */
#[CoversClass( MediaCapture::class )]
final class MediaCaptureTest extends TestCase
{
    public function testACaptureIsRead() :void
    {
        $voice = MediaCapture::fromArray( [ Schema::ADDITIONAL_TYPE => 'voice' , Oihana::MAX_DURATION => 120 ] , 'sites' ) ;

        $this->assertEquals( new MediaCapture( MediaCaptureType::VOICE , 120 ) , $voice ) ;
        $this->assertSame( [ 'additionalType' => 'voice' , 'maxDuration' => 120 ] , $voice->toArray() ) ;
    }

    public function testADurationNotGivenIsTold() :void
    {
        $this->assertSame( [ 'additionalType' => 'voice' , 'maxDuration' => 300 ] , new MediaCapture( MediaCaptureType::VOICE )->toArray() ) ;
        $this->assertSame( [ 'additionalType' => 'video' , 'maxDuration' => 60  ] , new MediaCapture( MediaCaptureType::VIDEO )->toArray() ) ;
        $this->assertSame( [ 'additionalType' => 'photo' ] , new MediaCapture( MediaCaptureType::PHOTO )->toArray() , 'a photo has none' ) ;
    }

    /**
     * @return array<string, array{0: array<mixed>}>
     */
    public static function unreadableCaptures() :array
    {
        return
        [
            'no type'                => [ [ Oihana::MAX_DURATION => 60 ] ] ,
            'a type not a string'    => [ [ Schema::ADDITIONAL_TYPE => 1 ] ] ,
            'an unknown type'        => [ [ Schema::ADDITIONAL_TYPE => 'screen' ] ] ,
            'an uppercase type'      => [ [ Schema::ADDITIONAL_TYPE => 'Voice' ] ] ,
            'a duration as text'     => [ [ Schema::ADDITIONAL_TYPE => 'voice' , Oihana::MAX_DURATION => '60' ] ] ,
            'a duration of zero'     => [ [ Schema::ADDITIONAL_TYPE => 'voice' , Oihana::MAX_DURATION => 0 ] ] ,
            'a negative duration'    => [ [ Schema::ADDITIONAL_TYPE => 'video' , Oihana::MAX_DURATION => -1 ] ] ,
            'a photo that lasts'     => [ [ Schema::ADDITIONAL_TYPE => 'photo' , Oihana::MAX_DURATION => 10 ] ] ,
            'a key it does not know' => [ [ Schema::ADDITIONAL_TYPE => 'voice' , 'maxBytes' => 1024 ] ] ,
        ] ;
    }

    /**
     * @param array<mixed> $definition
     */
    #[DataProvider( 'unreadableCaptures' )]
    public function testAnUnreadableCaptureIsRefused( array $definition ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        MediaCapture::fromArray( $definition , 'sites' ) ;
    }
}
