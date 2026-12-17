<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\enums\MediaCopies ;
use oihana\files\enums\ImageFit ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaCopyVersion ;
use function oihana\api\medias\helpers\mediaThumbnail ;

/**
 * The copies of an image, as its `thumbnail` field : computed from the original, without the disk.
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaThumbnail' )]
final class MediaThumbnailTest extends TestCase
{
    private static function products( string $copies = MediaCopies::DEMAND ) :Catalogue
    {
        return new Catalogue
        (
            'products' ,
            'Products' ,
            [ 'image/*' ] ,
            1024 ,
            maxPixels : 1000 ,
            sizes     : [ new MediaSize( 'thumb' , 160 , 160 , ImageFit::COVER ) , new MediaSize( 'medium' , 640 ) , new MediaSize( 'large' , 1280 ) ] ,
            copies    : $copies
        ) ;
    }

    public function testEverySizeOfTheCatalogueAPortraitLimitedByItsWidth() :void
    {
        $this->assertSame
        (
            [
                [ 'name' => 'thumb'  , 'width' => 160 , 'height' => 160 , 'contentUrl' => 'https://api.example.org/medias/42/content?size=thumb'  ] ,
                [ 'name' => 'medium' , 'width' => 640  , 'height' => 853  , 'contentUrl' => 'https://api.example.org/medias/42/content?size=medium' ] ,
                [ 'name' => 'large'  , 'width' => 1280 , 'height' => 1707 , 'contentUrl' => 'https://api.example.org/medias/42/content?size=large'  ] ,
            ] ,
            mediaThumbnail( self::products() , 'https://api.example.org/medias/42/content' , 3024 , 4032 )
        ) ;
    }

    public function testACopyIsNeverLargerThanItsOriginal() :void
    {
        $thumbnail = mediaThumbnail( self::products() , 'https://api.example.org/medias/42/content' , 120 , 90 ) ;

        $this->assertSame( [ [ 90 , 90 ] , [ 120 , 90 ] , [ 120 , 90 ] ] , array_map( static fn( array $copy ) :array => [ $copy[ 'width' ] , $copy[ 'height' ] ] , $thumbnail ) ) ;
    }

    public function testTheHashOfTheOriginalAddsTheVersionOfEachCopy() :void
    {
        $sha256    = str_repeat( 'b2' , 32 ) ;
        $products  = self::products() ;
        $thumbnail = mediaThumbnail( $products , 'https://api.example.org/medias/42/content' , 4032 , 3024 , $sha256 ) ;

        foreach ( $thumbnail as $index => $copy )
        {
            $size = $products->sizes[ $index ] ;

            $this->assertSame( 'https://api.example.org/medias/42/content?size=' . $size->name . '&v=' . mediaCopyVersion( $sha256 , $products , $size ) , $copy[ 'contentUrl' ] ) ;
        }

        $this->assertCount( 3 , $thumbnail ) ;
    }

    public function testAnEmptyHashAddsNoVersion() :void
    {
        $this->assertSame
        (
            mediaThumbnail( self::products() , 'https://api.example.org/medias/42/content' , 4032 , 3024 ) ,
            mediaThumbnail( self::products() , 'https://api.example.org/medias/42/content' , 4032 , 3024 , '' )
        ) ;
    }

    public function testACatalogueWithoutCopiesListsNone() :void
    {
        $this->assertSame( [] , mediaThumbnail( self::products( MediaCopies::NONE ) , 'https://api.example.org/medias/42/content' , 3024 , 4032 ) ) ;
        $this->assertSame( [] , mediaThumbnail( new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , maxPixels : 1000 ) , 'https://api.example.org/medias/42/content' , 3024 , 4032 ) ) ;
    }
}
