<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\ImageObject ;

use function oihana\api\medias\helpers\mediaInCatalogue ;

/**
 * The catalogue of a media, named beside its key.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaInCatalogue' )]
final class MediaInCatalogueTest extends TestCase
{
    private const array POSTERS = [ '_key' => 'posters' , 'name' => 'Posters' , 'alternateName' => [ 'en' => 'Posters' , 'fr' => 'Affiches' ] , 'color' => '#AA3300' ] ;

    private static function catalogues() :Catalogues
    {
        return new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , maxPixels : 1000 , alternateName : [ 'en' => 'Posters' , 'fr' => 'Affiches' ] , color : '#AA3300' ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ] , 1024 ) ,
        ]) ;
    }

    public function testACatalogueTheRegisterDoesNotHoldGivesItsKeyOnly() :void
    {
        $media = (object) [ 'catalogue' => 'gone' ] ;

        mediaInCatalogue( self::catalogues() , $media ) ;

        $this->assertSame( [ '_key' => 'gone' ] , $media->inCatalogue ?? null ) ;
    }

    public function testARecordIsNamedAndKeepsItsKey() :void
    {
        $media = (object) [ 'catalogue' => 'posters' ] ;

        mediaInCatalogue( self::catalogues() , $media ) ;

        $this->assertSame( 'posters'     , $media->catalogue ) ;
        $this->assertSame( self::POSTERS , $media->inCatalogue ?? null ) ;
    }

    public function testAMediaOfItsClassIsNamedToo() :void
    {
        $media = new ImageObject( [ 'catalogue' => 'posters' ] ) ;

        mediaInCatalogue( self::catalogues() , $media ) ;

        $this->assertSame( self::POSTERS , $media->jsonSerialize()[ 'inCatalogue' ] ?? null ) ;
    }

    public function testEachRecordOfAListIsNamed() :void
    {
        $medias = [ (object) [ 'catalogue' => 'posters' ] , (object) [ 'catalogue' => 'sheets' ] ] ;

        mediaInCatalogue( self::catalogues() , $medias ) ;

        $this->assertSame( self::POSTERS , $medias[ 0 ]->inCatalogue ?? null ) ;
        $this->assertSame( [ '_key' => 'sheets' , 'name' => 'Sheets' , 'alternateName' => null , 'color' => null ] , $medias[ 1 ]->inCatalogue ?? null ) ;
    }

    public function testNothingIsAddedToARecordReadWithoutItsCatalogueNorToAnythingElse() :void
    {
        $media = (object) [ 'name' => 'Launch poster' ] ;

        mediaInCatalogue( self::catalogues() , $media ) ;
        mediaInCatalogue( self::catalogues() , null   ) ;
        mediaInCatalogue( self::catalogues() , 12     ) ;

        $this->assertEquals( (object) [ 'name' => 'Launch poster' ] , $media ) ;
    }
}
