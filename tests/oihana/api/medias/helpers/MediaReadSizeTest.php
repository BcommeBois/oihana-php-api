<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\MediaSize ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaReadSize ;

/**
 * Tests of {@see mediaReadSize()} : the copy of an image whose reading is a reading of the image.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaReadSize' )]
final class MediaReadSizeTest extends TestCase
{
    private static function catalogue( MediaSize ...$sizes ) :Catalogue
    {
        return new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , sizes : array_values( $sizes ) ) ;
    }

    public function testACatalogueOfOneSizeHasNone() :void
    {
        $this->assertNull( mediaReadSize( self::catalogue( new MediaSize( 'thumb' , 160 , 160 ) ) , (object) [ 'width' => 4000 , 'height' => 3000 ] ) ) ;
    }

    public function testACatalogueWithoutSizesHasNone() :void
    {
        $this->assertNull( mediaReadSize( self::catalogue() , (object) [ 'width' => 400 , 'height' => 400 ] ) ) ;
    }

    public function testAsLargeCopiesGiveTheLargestSizeDeclared() :void
    {
        $catalogue = self::catalogue( new MediaSize( 'thumb' , 160 ) , new MediaSize( 'large' , 1600 ) , new MediaSize( 'medium' , 640 ) ) ;

        $this->assertSame( 'large' , mediaReadSize( $catalogue , (object) [ 'width' => 500 , 'height' => 400 ] )?->name , 'medium and large both keep 500 × 400, large declared before' ) ;
        $this->assertSame( 'large' , mediaReadSize( $catalogue , (object) [ 'width' => 120 , 'height' => 90  ] )?->name , 'all three keep 120 × 90' ) ;
    }

    public function testTheLargestCopyIsTheOneRead() :void
    {
        $catalogue = self::catalogue( new MediaSize( 'thumb' , 160 ) , new MediaSize( 'medium' , 640 ) , new MediaSize( 'large' , 1600 ) ) ;

        $this->assertSame( 'large' , mediaReadSize( $catalogue , (object) [ 'width' => 4000 , 'height' => 3000 ] )?->name ) ;
    }

    public function testWithoutDimensionsTheWidthOfTheSizeTells() :void
    {
        $catalogue = self::catalogue( new MediaSize( 'large' , 1600 ) , new MediaSize( 'thumb' , 160 ) ) ;

        $this->assertSame( 'large' , mediaReadSize( $catalogue , (object) [] )?->name ) ;
    }
}
