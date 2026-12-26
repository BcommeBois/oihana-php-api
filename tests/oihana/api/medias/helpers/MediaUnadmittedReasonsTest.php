<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaProperty ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\VideoObject ;

use function oihana\api\medias\helpers\mediaUnadmittedReasons ;

/**
 * Tests of {@see mediaUnadmittedReasons()} : why a property does not take a media.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaUnadmittedReasons' )]
final class MediaUnadmittedReasonsTest extends TestCase
{
    /**
     * @param array<string, mixed> $fields
     */
    private static function media( array $fields = [] ) :object
    {
        return (object) [ 'catalogue' => 'posters' , 'nature' => 'hosted' , 'encodingFormat' => 'image/png' , 'contentSize' => 1000.0 , 'width' => 1600.0 , 'height' => 1200.0 , ...$fields ] ;
    }

    /**
     * @param array<string, mixed> $rules
     */
    private static function property( array $rules = [] ) :MediaProperty
    {
        return MediaProperty::fromArray( [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' ] , ...$rules ] ) ;
    }

    public function testAMediaTheRulesTakeHasNone() :void
    {
        $catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/png' ] , 2097152 , maxPixels : 10000000 ) ] ) ;

        $this->assertSame( [] , mediaUnadmittedReasons( self::property( [ 'maxBytes' => 1000 , 'minWidth' => 1600 , 'minHeight' => 1200 ] ) , self::media() , $catalogues ) ) ;
    }

    public function testReturnsEveryReasonInTheOrderOfTheAlphabet() :void
    {
        $property = self::property( [ 'catalogues' => [ 'sheets' ] , 'mimeTypes' => [ 'image/webp' ] , 'maxBytes' => 999 , 'minWidth' => 1601 , 'minHeight' => 1201 ] ) ;

        $this->assertSame( [ 'catalogue' , 'maxBytes' , 'mimeType' , 'minHeight' , 'minWidth' ] , mediaUnadmittedReasons( $property , self::media() ) ) ;
    }

    public function testTheCatalogueThatNoLongerTakesTheTypeIsToldOnce() :void
    {
        $catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/webp' ] , 2097152 , maxPixels : 10000000 ) ] ) ;

        $this->assertSame( [] , mediaUnadmittedReasons( self::property() , self::media() ) , 'without the catalogues, the property alone' ) ;
        $this->assertSame( [ 'mimeType' ] , mediaUnadmittedReasons( self::property() , self::media() , $catalogues ) ) ;
        $this->assertSame( [ 'mimeType' ] , mediaUnadmittedReasons( self::property( [ 'mimeTypes' => [ 'image/webp' ] ] ) , self::media() , $catalogues ) , 'both refuse it' ) ;
    }

    public function testAMediaOfAnotherSiteIsAskedByItsKindAndItsSite() :void
    {
        $video      = self::media( [ 'nature' => 'embedded' , 'encodingFormat' => null , 'additionalType' => VideoObject::getSchemaType() , 'source' => [ 'name' => 'youtube' ] , 'contentSize' => null ] ) ;
        $catalogues = static fn( array $embeds ) :Catalogues => new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'video/mp4' ] , 2097152 , embeds : $embeds ) ] ) ;

        $this->assertSame( [] , mediaUnadmittedReasons( self::property( [ 'mimeTypes' => [ 'video/*' ] ] ) , $video , $catalogues( [ 'youtube' ] ) ) ) ;
        $this->assertSame( [ 'mimeType' ] , mediaUnadmittedReasons( self::property( [ 'mimeTypes' => [ 'video/*' ] ] ) , $video , $catalogues( [ 'vimeo' ] ) ) ) ;
        $this->assertSame( [ 'mimeType' ] , mediaUnadmittedReasons( self::property( [ 'mimeTypes' => [ 'image/*' ] ] ) , $video , $catalogues( [ 'youtube' ] ) ) ) ;
    }

    public function testAMediaWithoutItsCatalogueIsRefused() :void
    {
        $this->assertSame( [ 'catalogue' ] , mediaUnadmittedReasons( self::property() , self::media( [ 'catalogue' => null ] ) ) ) ;
    }
}
