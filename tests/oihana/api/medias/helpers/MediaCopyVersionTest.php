<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\MediaSize ;
use oihana\files\enums\ImageFit ;
use oihana\files\enums\ImageFormat ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaCopyVersion ;

/**
 * The version of a copy : it changes with what makes the copy, and only with it.
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaCopyVersion' )]
final class MediaCopyVersionTest extends TestCase
{
    private const string ORIGINAL = 'a3f1c9e0b27d4c5a8e6f1b2d3c4a5e6f7a8b9c0d1e2f3a4b5c6d7e8f9a0b1c2d' ;

    private const string OTHER = 'b4e2d0f1c38e5d6b9f7a2c3e4d5b6f7a8b9c0d1e2f3a4b5c6d7e8f9a0b1c2d3e' ;

    private static function posters( int $quality = 80 , array $formats = [ ImageFormat::WEBP ] ) :Catalogue
    {
        return new Catalogue
        (
            'posters' ,
            'Posters' ,
            [ 'image/*' ] ,
            1024 ,
            maxPixels : 1000 ,
            sizes     : [ new MediaSize( 'thumb' , 160 , 160 , ImageFit::COVER ) ] ,
            formats   : $formats ,
            quality   : $quality
        ) ;
    }

    public function testIsShortHexadecimalAndStable() :void
    {
        $thumb   = new MediaSize( 'thumb' , 160 , 160 , ImageFit::COVER ) ;
        $version = mediaCopyVersion( self::ORIGINAL , self::posters() , $thumb ) ;

        $this->assertMatchesRegularExpression( '/^[0-9a-f]{' . MediaSize::VERSION_LENGTH . '}$/' , $version ) ;
        $this->assertSame( $version , mediaCopyVersion( self::ORIGINAL , self::posters() , $thumb ) ) ;
    }

    public function testChangesWithEverythingThatMakesTheCopy() :void
    {
        $thumb   = new MediaSize( 'thumb' , 160 , 160 , ImageFit::COVER ) ;
        $version = mediaCopyVersion( self::ORIGINAL , self::posters() , $thumb ) ;

        $others =
        [
            'another original' => mediaCopyVersion( self::OTHER    , self::posters()                                        , $thumb ) ,
            'another name'     => mediaCopyVersion( self::ORIGINAL , self::posters()                                        , new MediaSize( 'small' , 160 , 160 , ImageFit::COVER ) ) ,
            'another width'    => mediaCopyVersion( self::ORIGINAL , self::posters()                                        , new MediaSize( 'thumb' , 200 , 160 , ImageFit::COVER ) ) ,
            'another height'   => mediaCopyVersion( self::ORIGINAL , self::posters()                                        , new MediaSize( 'thumb' , 160 , 200 , ImageFit::COVER ) ) ,
            'no height'        => mediaCopyVersion( self::ORIGINAL , self::posters()                                        , new MediaSize( 'thumb' , 160 , null , ImageFit::COVER ) ) ,
            'another fit'      => mediaCopyVersion( self::ORIGINAL , self::posters()                                        , new MediaSize( 'thumb' , 160 , 160 , ImageFit::CONTAIN ) ) ,
            'another quality'  => mediaCopyVersion( self::ORIGINAL , self::posters( 90 )                                    , $thumb ) ,
            'other formats'    => mediaCopyVersion( self::ORIGINAL , self::posters( 80 , [ ImageFormat::WEBP , ImageFormat::JPEG ] ) , $thumb ) ,
        ] ;

        foreach ( $others as $change => $other )
        {
            $this->assertNotSame( $version , $other , $change ) ;
        }
    }

    public function testTheNameAndTheLabelOfTheCatalogueAreNotInIt() :void
    {
        $thumb    = new MediaSize( 'thumb' , 160 , 160 , ImageFit::COVER ) ;
        $renamed  = new Catalogue( 'posters' , 'Affiches' , [ 'image/png' ] , 2048 , maxPixels : 2000 , sizes : [ $thumb ] , formats : [ ImageFormat::WEBP ] , quality : 80 ) ;

        $this->assertSame( mediaCopyVersion( self::ORIGINAL , self::posters() , $thumb ) , mediaCopyVersion( self::ORIGINAL , $renamed , $thumb ) ) ;
    }
}
