<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\ImageObject ;

use function oihana\api\medias\helpers\mediaShortForm ;

/**
 * The short form of a media : what is needed to draw it, and nothing else.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaShortForm' )]
final class MediaShortFormTest extends TestCase
{
    private const array MEDIA =
    [
        '_key'           => '42' ,
        'name'           => 'Leaf' ,
        'catalogue'      => 'icons' ,
        'nature'         => 'hosted' ,
        'encodingFormat' => 'image/png' ,
        'sha256'         => 'abc' ,
        'width'          => 64 ,
        'contentUrl'     => 'https://api.example.org/medias/42/content' ,
        'thumbnail'      => [ [ 'name' => 'small' ] ] ,
        'position'       => 0 ,
    ] ;

    private const array SHORT =
    [
        '_key'           => '42' ,
        'encodingFormat' => 'image/png' ,
        'contentUrl'     => 'https://api.example.org/medias/42/content' ,
        'thumbnail'      => [ [ 'name' => 'small' ] ] ,
    ] ;

    public function testAnArrayKeepsWhatDrawsIt() :void
    {
        $media = self::MEDIA ;

        mediaShortForm( $media ) ;

        $this->assertSame( self::SHORT , $media ) ;
    }

    public function testAnObjectKeepsWhatDrawsIt() :void
    {
        $media = (object) self::MEDIA ;

        mediaShortForm( $media ) ;

        $this->assertEquals( (object) self::SHORT , $media ) ;
    }

    public function testAnImageStillTellsItsType() :void
    {
        $media = new ImageObject( self::MEDIA ) ;

        mediaShortForm( $media ) ;

        $served = $media->jsonSerialize() ;

        $this->assertSame( 'ImageObject' , $served[ '@type' ] ?? null ) ;
        $this->assertEqualsCanonicalizing( [ '@type' , '@context' , ...array_keys( self::SHORT ) ] , array_keys( $served ) ) ;
    }

    public function testEachMediaOfAListIsShortened() :void
    {
        $medias = [ self::MEDIA , (object) self::MEDIA , null ] ;

        mediaShortForm( $medias ) ;

        $this->assertEquals( [ self::SHORT , (object) self::SHORT , null ] , $medias ) ;
    }

    public function testAMissingFieldIsNotAdded() :void
    {
        $media = [ '_key' => '42' , 'name' => 'Leaf' ] ;

        mediaShortForm( $media ) ;

        $this->assertSame( [ '_key' => '42' ] , $media ) ;
    }

    #[DataProvider( 'provideOthers' )]
    public function testAnythingElseIsLeftAsItIs( mixed $value ) :void
    {
        $given = $value ;

        mediaShortForm( $given ) ;

        $this->assertSame( $value , $given ) ;
    }

    /**
     * @return array<string,array{0:mixed}>
     */
    public static function provideOthers() :array
    {
        return
        [
            'nothing'       => [ null ] ,
            'a text'        => [ 'x'  ] ,
            'an empty list' => [ []   ] ,
        ] ;
    }
}
