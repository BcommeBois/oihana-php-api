<?php

namespace tests\oihana\api\medias\helpers ;

use stdClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaSize ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\ImageObject ;
use xyz\oihana\schema\medias\PdfObject ;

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
    private const string PUBLIC_URL = 'https://api.example.org/files' ;

    private static function catalogues() :Catalogues
    {
        return new Catalogues
        ([
            new Catalogue( 'photos'  , 'Photos'  , [ 'image/*' ] , 1024 , maxPixels : 1000 , sizes : [ new MediaSize( 'thumb' , 160 , 160 ) ] ) ,
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ,
            new Catalogue( 'gallery' , 'Gallery' , [ 'image/*' ] , 1024 , public : true , maxPixels : 1000 , sizes : [ new MediaSize( 'thumb' , 160 , 160 ) ] ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ] , 1024 , public : true ) ,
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

    public function testAMediaOfItsClassGetsItsCopiesOrItsPublicAddress() :void
    {
        $image = new ImageObject( (array) self::image() ) ;
        $plain = new ImageObject( (array) self::image( 'posters' ) ) ;
        $sheet = new PdfObject( [ '_key' => '7' , 'catalogue' => 'sheets' , 'nature' => 'hosted' , 'encodingFormat' => 'application/pdf' , 'contentUrl' => 'https://api.example.org/medias/7/content' , 'datePublished' => '2026-01-02T10:00:00+00:00' ] ) ;
        $list  = [ $image , $plain , $sheet ] ;

        mediaThumbnails( self::catalogues() , $list , self::PUBLIC_URL ) ;

        $this->assertSame( [ [ 'name' => 'thumb' , 'width' => 160 , 'height' => 120 , 'contentUrl' => 'https://api.example.org/medias/42/content?size=thumb' ] ] , $image->jsonSerialize()[ 'thumbnail' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'thumbnail' , $plain->jsonSerialize() , 'a catalogue that makes no copy' ) ;
        $this->assertSame( self::PUBLIC_URL . '/7' , $sheet->contentUrl ) ;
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

    public function testAPublishedImageOfAPublicCatalogueGetsPublicCopiesAndKeepsItsOriginal() :void
    {
        $media = self::image( 'gallery' ) ;

        $media->_key          = '42' ;
        $media->datePublished = '2026-01-02T10:00:00+00:00' ;

        mediaThumbnails( self::catalogues() , $media , self::PUBLIC_URL ) ;

        $this->assertSame( 'https://api.example.org/medias/42/content' , $media->contentUrl ) ;
        $this->assertSame( self::PUBLIC_URL . '/42?size=thumb' , $media->thumbnail[ 0 ][ 'contentUrl' ] ?? null ) ;
    }

    public function testAPublishedDocumentOfAPublicCatalogueGetsItsPublicAddress() :void
    {
        $media = [ '_key' => '7' , 'catalogue' => 'sheets' , 'nature' => 'hosted' , 'encodingFormat' => 'application/pdf' , 'contentUrl' => 'https://api.example.org/medias/7/content' , 'datePublished' => '2026-01-02T10:00:00+00:00' ] ;

        mediaThumbnails( self::catalogues() , $media , self::PUBLIC_URL ) ;

        $this->assertSame( self::PUBLIC_URL . '/7' , $media[ 'contentUrl' ] ) ;
        $this->assertArrayNotHasKey( 'thumbnail' , $media ) ;
    }

    public function testAMediaThatIsNotPublicKeepsItsAddressesWithAToken() :void
    {
        $unpublished = self::image( 'gallery' ) ;
        $private     = self::image() ;
        $withoutUrl  = self::image( 'gallery' ) ;

        $unpublished->_key = $private->_key = $withoutUrl->_key = '42' ;

        $private->datePublished = $withoutUrl->datePublished = '2026-01-02T10:00:00+00:00' ;

        mediaThumbnails( self::catalogues() , $unpublished , self::PUBLIC_URL ) ;
        mediaThumbnails( self::catalogues() , $private     , self::PUBLIC_URL ) ;
        mediaThumbnails( self::catalogues() , $withoutUrl ) ;

        foreach ( [ $unpublished , $private , $withoutUrl ] as $media )
        {
            $this->assertSame( 'https://api.example.org/medias/42/content?size=thumb' , $media->thumbnail[ 0 ][ 'contentUrl' ] ?? null ) ;
        }
    }
}
