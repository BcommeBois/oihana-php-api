<?php

namespace tests\oihana\api\medias\helpers ;

use stdClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaSize ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaCopyVersion ;
use function oihana\api\medias\helpers\mediaThumbnails ;

/**
 * The copies of the media records : a hosted image of a catalogue that makes copies gets them, anything else is left
 * as it is.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaThumbnails' )]
final class MediaThumbnailsTest extends TestCase
{
    private static function catalogues() :Catalogues
    {
        return new Catalogues
        ([
            new Catalogue( 'photos'  , 'Photos'  , [ 'image/*' ] , 1024 , maxPixels : 1000 , sizes : [ new MediaSize( 'thumb' , 160 , 160 ) ] ) ,
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ,
        ]) ;
    }

    private static function image( string $catalogue = 'photos' , string $nature = 'hosted' , string $mimeType = 'image/jpeg' ) :stdClass
    {
        return (object)
        [
            'contentUrl'     => 'https://api.example.org/medias/42/content' ,
            'catalogue'      => $catalogue ,
            'nature'         => $nature ,
            'encodingFormat' => $mimeType ,
            'width'          => 640 ,
            'height'         => 480 ,
        ] ;
    }

    public function testOneRecordGetsItsCopies() :void
    {
        $media = self::image() ;

        mediaThumbnails( self::catalogues() , $media ) ;

        $this->assertSame( [ [ 'name' => 'thumb' , 'width' => 160 , 'height' => 120 , 'contentUrl' => 'https://api.example.org/medias/42/content?size=thumb' ] ] , $media->thumbnail ?? null ) ;
    }

    public function testTheHashOfTheOriginalGivesEachCopyItsVersion() :void
    {
        $sha256 = str_repeat( 'a1' , 32 ) ;
        $media  = self::image() ;

        $media->sha256 = $sha256 ;

        mediaThumbnails( self::catalogues() , $media ) ;

        $version = mediaCopyVersion( $sha256 , self::catalogues()->get( 'photos' ) , new MediaSize( 'thumb' , 160 , 160 ) ) ;

        $this->assertSame( 'https://api.example.org/medias/42/content?size=thumb&v=' . $version , $media->thumbnail[ 0 ][ 'contentUrl' ] ?? null ) ;
    }

    public function testEveryRecordOfAListGetsItsCopies() :void
    {
        $list = [ self::image() , self::image() ] ;

        mediaThumbnails( self::catalogues() , $list ) ;

        $this->assertCount( 1 , (array) ( $list[ 0 ]->thumbnail ?? [] ) ) ;
        $this->assertCount( 1 , (array) ( $list[ 1 ]->thumbnail ?? [] ) ) ;
    }

    public function testAnythingElseIsLeftAsItIs() :void
    {
        $list = [ self::image( 'posters' ) , self::image( nature : 'remote' ) , self::image( mimeType : 'image/svg+xml' ) , self::image( 'unknown' ) ] ;

        $nothing = null ;
        $word    = 'photos' ;

        mediaThumbnails( self::catalogues() , $list ) ;
        mediaThumbnails( self::catalogues() , $nothing ) ;
        mediaThumbnails( self::catalogues() , $word ) ;

        foreach ( $list as $media )
        {
            $this->assertObjectNotHasProperty( 'thumbnail' , $media ) ;
        }

        $this->assertNull( $nothing ) ;
        $this->assertSame( 'photos' , $word ) ;
    }

    public function testARecordGivenAsAnArrayGetsItsCopies() :void
    {
        $media = (array) self::image() ;

        mediaThumbnails( self::catalogues() , $media ) ;

        $this->assertSame( [ [ 'name' => 'thumb' , 'width' => 160 , 'height' => 120 , 'contentUrl' => 'https://api.example.org/medias/42/content?size=thumb' ] ] , $media[ 'thumbnail' ] ?? null ) ;
    }

    public function testEveryArrayOfAListGetsItsCopies() :void
    {
        $list = [ (array) self::image() , (array) self::image( 'posters' ) , (array) self::image() ] ;

        mediaThumbnails( self::catalogues() , $list ) ;

        $this->assertCount( 1 , $list[ 0 ][ 'thumbnail' ] ?? [] ) ;
        $this->assertArrayNotHasKey( 'thumbnail' , $list[ 1 ] ) ;
        $this->assertCount( 1 , $list[ 2 ][ 'thumbnail' ] ?? [] ) ;
    }

    public function testAListMayMixObjectsAndArrays() :void
    {
        $list = [ self::image() , (array) self::image() ] ;

        mediaThumbnails( self::catalogues() , $list ) ;

        $this->assertCount( 1 , (array) ( $list[ 0 ]->thumbnail ?? [] ) ) ;
        $this->assertCount( 1 , $list[ 1 ][ 'thumbnail' ] ?? [] ) ;
    }

    public function testAnEmptyListIsLeftEmpty() :void
    {
        $list = [] ;

        mediaThumbnails( self::catalogues() , $list ) ;

        $this->assertSame( [] , $list ) ;
    }
}
