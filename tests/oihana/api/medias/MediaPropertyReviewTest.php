<?php

namespace tests\oihana\api\medias ;

use Generator ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaProperty ;
use oihana\api\medias\MediaPropertyReview ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\StreamModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaPropertyReview} : what the properties hold, and which of their media they no longer take.
 *
 * The catalogue `posters` takes images, `sheets` PDFs. The shop 12 has three photos, the shop 2 one, and one logo.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaPropertyReview::class )]
final class MediaPropertyReviewTest extends TestCase
{
    private MediaLinksModel $links ;

    protected function setUp() :void
    {
        $this->links = new MediaLinksModel() ;

        $this->links->medias =
        [
            '1' => self::image( 1000 , 1600 , 1200 ) ,
            '2' => self::image( 5000 ,  640 ,  480 ) ,
            '3' => self::image( 1000 , 1600 , 1200 ) ,
            '4' => [ ...self::image( 9000 , 100 , 100 ) , 'trashed' => '2026-12-01T10:00:00.000Z' ] ,
            '5' => [ '_key' => '5' , 'catalogue' => 'sheets' , 'nature' => 'hosted' , 'encodingFormat' => 'application/pdf' , 'contentSize' => 1000 ] ,
        ] ;

        $this->link( 'places/12' , 'photos' , '3' , 2 ) ;
        $this->link( 'places/12' , 'photos' , '1' , 0 ) ;
        $this->link( 'places/12' , 'photos' , '2' , 1 ) ;
        $this->link( 'places/2'  , 'photos' , '1' , 0 ) ;
        $this->link( 'places/2'  , 'logo'   , '1' , 0 ) ;
    }

    private static function catalogues() :Catalogues
    {
        return new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/png' ]       , 2097152 , maxPixels : 10000000 ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ] , 2097152 ) ,
        ]) ;
    }

    /**
     * @return array<string, mixed>
     */
    private static function image( int $bytes , int $width , int $height ) :array
    {
        return [ '_key' => '1' , 'catalogue' => 'posters' , 'nature' => 'hosted' , 'encodingFormat' => 'image/png' , 'contentSize' => $bytes , 'width' => $width , 'height' => $height ] ;
    }

    private function link( string $from , string $property , string $media , int $position , string $type = 'shops' ) :void
    {
        $this->links->insert( [ Arango::DOC => [ '_from' => $from , '_to' => 'medias/' . $media , 'additionalType' => $type , 'property' => $property , 'position' => $position ] ] ) ;
    }

    /**
     * @param array<string, mixed> $rules
     */
    private static function property( string $name = 'photos' , array $rules = [] ) :MediaProperty
    {
        return MediaProperty::fromArray( [ 'resource' => 'shops' , 'name' => $name , 'max' => 12 , 'catalogues' => [ 'posters' ] , ...$rules ] ) ;
    }

    private function review( ?Catalogues $catalogues = null ) :MediaPropertyReview
    {
        return new MediaPropertyReview( $this->links , 'models:medias' , $catalogues ?? self::catalogues() ) ;
    }

    /**
     * @param list<object> $links
     *
     * @return list<array{mixed, mixed, mixed}>
     */
    private static function told( array $links ) :array
    {
        return array_map( static fn( object $link ) :array => [ $link->_from ?? null , $link->_to ?? null , $link->reasons ?? null ] , $links ) ;
    }

    public function testCountsWhatEachPropertyHolds() :void
    {
        $this->assertSame
        (
            [
                'shops.logo'   => [ 'mediaCount' => 1 , 'trashCount' => 0 , 'unadmittedCount' => 0 , 'unadmittedReasons' => [] ] ,
                'shops.photos' => [ 'mediaCount' => 4 , 'trashCount' => 0 , 'unadmittedCount' => 0 , 'unadmittedReasons' => [] ] ,
                'shops.plan'   => [ 'mediaCount' => 0 , 'trashCount' => 0 , 'unadmittedCount' => 0 , 'unadmittedReasons' => [] ] ,
            ] ,
            $this->review()->measure( [ self::property( 'logo' , [ 'max' => 1 ] ) , self::property() , self::property( 'plan' ) ] )
        ) ;
    }

    public function testTheResourcesThatShowAMediaAreEachToldOnce() :void
    {
        $this->link( 'places/7' , 'photos' , '4' , 0 ) ;

        $this->assertSame( [ 'places/12' , 'places/2' ] , $this->review()->holders( self::property() ) , 'the one of places/7 is in the trash' ) ;
        $this->assertSame( [ 'places/2' ] , $this->review()->holders( self::property( 'logo' ) ) ) ;
        $this->assertSame( [] , $this->review()->holders( self::property( 'plan' ) ) ) ;
    }

    public function testNoPropertyAsksNothing() :void
    {
        $links = $this->createMock( StreamModel::class ) ;

        $links->expects( $this->never() )->method( 'stream' ) ;

        $this->assertSame( [] , new MediaPropertyReview( $links , 'models:medias' )->measure( [] ) ) ;
    }

    /**
     * The base reads the links of the properties asked, not every link of the media library.
     */
    public function testReadsOnlyTheLinksOfThePropertiesAsked() :void
    {
        $asked = [] ;
        $links = $this->createStub( StreamModel::class ) ;

        $links->method( 'stream' )->willReturnCallback( function( array $init = [] ) use ( &$asked ) :Generator { $asked[] = $init ; yield from [] ; } ) ;

        new MediaPropertyReview( $links , 'models:medias' )->measure( [ self::property() , self::property( 'logo' ) ] ) ;

        $this->assertCount( 1 , $asked , 'one reading' ) ;
        $this->assertSame( [ MediaAttacher::BIND_TYPE => [ 'shops' ] , MediaAttacher::BIND_PROPERTY => [ 'photos' , 'logo' ] ] , $asked[ 0 ][ Arango::BINDS ] ?? null ) ;
        $this->assertStringContainsString( 'doc.additionalType IN @' . MediaAttacher::BIND_TYPE     , implode( ' ' , $asked[ 0 ][ Arango::CONDITIONS ] ?? [] ) ) ;
        $this->assertStringContainsString( 'doc.property IN @'       . MediaAttacher::BIND_PROPERTY , implode( ' ' , $asked[ 0 ][ Arango::CONDITIONS ] ?? [] ) ) ;
    }

    /**
     * The media of a shop and those of a visit may have a property of the same name, read in the same request.
     */
    public function testEachLinkCountsForTheTypeAndTheNameOfItsProperty() :void
    {
        $this->link( 'events/7' , 'photos' , '1' , 0 , 'visits' ) ;
        $this->link( 'events/7' , 'logo'   , '1' , 0 , 'visits' ) ;

        $visits   = MediaProperty::fromArray( [ 'resource' => 'visits' , 'name' => 'logo' , 'catalogues' => [ 'posters' ] ] ) ;
        $measures = $this->review()->measure( [ self::property() , $visits ] ) ;

        $this->assertSame( [ 'shops.photos' => 4 , 'visits.logo' => 1 ] , array_map( static fn( array $measure ) :int => $measure[ 'mediaCount' ] , $measures ) ) ;
    }

    public function testAMediaRefusedForTwoReasonsCountsInBothAndOnce() :void
    {
        $property = self::property( rules : [ 'maxBytes' => 2000 , 'minWidth' => 800 , 'minHeight' => 400 ] ) ;

        $this->assertSame
        (
            [ 'mediaCount' => 4 , 'trashCount' => 0 , 'unadmittedCount' => 1 , 'unadmittedReasons' => [ 'maxBytes' => 1 , 'minWidth' => 1 ] ] ,
            $this->review()->measure( [ $property ] )[ 'shops.photos' ]
        ) ;

        $this->assertSame( [ [ 'places/12' , 'medias/2' , [ 'maxBytes' , 'minWidth' ] ] ] , self::told( $this->review()->unadmitted( $property ) ) ) ;
    }

    public function testACatalogueTakenOutOfThePropertyOrThatNoLongerTakesTheType() :void
    {
        $this->link( 'places/3' , 'photos' , '5' , 0 ) ;

        $this->assertSame( [ [ 'places/3' , 'medias/5' , [ 'catalogue' ] ] ] , self::told( $this->review()->unadmitted( self::property() ) ) ) ;

        $narrowed = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/webp' ] , 2097152 , maxPixels : 10000000 ) ] ) ;

        $this->assertSame( [ 'catalogue' => 1 , 'mimeType' => 4 ] , $this->review( $narrowed )->measure( [ self::property() ] )[ 'shops.photos' ][ 'unadmittedReasons' ] ) ;
    }

    /**
     * The order is that of the positions, whatever the order of the links in the base, and each resource has its own.
     */
    public function testTheLastOnesAreBeyondTheMostItHolds() :void
    {
        $property = self::property( rules : [ 'max' => 2 , 'maxBytes' => 2000 ] ) ;

        $this->assertSame
        (
            [
                [ 'places/12' , 'medias/2' , [ 'maxBytes' ] ] ,
                [ 'places/12' , 'medias/3' , [ 'max' ] ] ,
            ] ,
            self::told( $this->review()->unadmitted( $property ) )
        ) ;

        $measure = $this->review()->measure( [ $property ] )[ 'shops.photos' ] ;

        $this->assertSame( [ 'max' => 1 , 'maxBytes' => 1 ] , $measure[ 'unadmittedReasons' ] ) ;
        $this->assertSame( 2 , $measure[ 'unadmittedCount' ] , 'two media, not one for both reasons' ) ;
        $this->assertSame( [ [ 'places/12' , 'medias/2' , [ 'max' , 'maxBytes' ] ] , [ 'places/12' , 'medias/3' , [ 'max' ] ] ] , self::told( $this->review()->unadmitted( self::property( rules : [ 'max' => 1 , 'maxBytes' => 2000 ] ) ) ) , 'both reasons, and one media of each shop is kept' ) ;
    }

    /**
     * No resource shows a media of the trash : it takes no place, and is never refused.
     */
    public function testAMediaOfTheTrashIsCountedApart() :void
    {
        $this->link( 'places/12' , 'photos' , '4' , -1 ) ;

        $property = self::property( rules : [ 'max' => 3 , 'maxBytes' => 6000 ] ) ;

        $this->assertSame
        (
            [ 'mediaCount' => 4 , 'trashCount' => 1 , 'unadmittedCount' => 0 , 'unadmittedReasons' => [] ] ,
            $this->review()->measure( [ $property ] )[ 'shops.photos' ]
        ) ;

        $this->assertSame( [] , $this->review()->unadmitted( $property ) ) ;
    }

    public function testALinkWhoseResourceOrMediaIsGoneCountsForNothing() :void
    {
        $this->link( 'places/99' , 'photos' , '1'  , 0 ) ;
        $this->link( 'places/12' , 'photos' , '77' , 3 ) ;

        $this->links->gone = [ 'places/99' ] ;

        $this->assertSame( 4 , $this->review()->measure( [ self::property() ] )[ 'shops.photos' ][ 'mediaCount' ] ) ;
        $this->assertSame( [] , $this->review()->unadmitted( self::property( rules : [ 'max' => 3 ] ) ) ) ;
    }

    public function testTheUnadmittedAreInTheOrderOfTheirResources() :void
    {
        $this->assertSame
        (
            [ 'places/2' , 'places/12' , 'places/12' , 'places/12' ] ,
            array_column( self::told( $this->review()->unadmitted( self::property( rules : [ 'mimeTypes' => [ 'image/webp' ] ] ) ) ) , 0 )
        ) ;
    }

    /**
     * 🔑 One rule : what the review refuses, a new link refuses, and the other way round.
     */
    public function testTheReviewRefusesWhatANewLinkRefuses() :void
    {
        $resource   = new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ;
        $catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/png' , 'image/svg+xml' ] , 2097152 , maxPixels : 10000000 ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ]             , 2097152 ) ,
        ]) ;

        $this->links->medias =
        [
            '1' => self::image( 1000 , 1600 , 1200 ) ,
            '2' => self::image( 5000 , 1600 , 1200 ) ,
            '3' => self::image( 1000 ,  640 , 1200 ) ,
            '4' => self::image( 1000 , 1600 ,  480 ) ,
            '5' => [ ...self::image( 1000 , 1600 , 1200 ) , 'encodingFormat' => 'image/webp' ] ,
            '6' => [ ...self::image( 1000 , 24 , 24 ) , 'encodingFormat' => 'image/svg+xml' ] ,
            '7' => [ ...self::image( 1000 , 1600 , 1200 ) , 'catalogue' => 'sheets' ] ,
        ] ;

        $medias = $this->createStub( GetModel::class ) ;

        $medias->method( 'get' )->willReturnCallback( fn( array $init = [] ) :?object => is_string( $init[ Arango::VALUE ] ?? null ) ? (object) $this->links->medias[ $init[ Arango::VALUE ] ] : null ) ;

        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $resource ] ) , $catalogues ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'max' => 12 , 'catalogues' => [ 'posters' ] , 'maxBytes' => 2000 , 'minWidth' => 800 , 'minHeight' => 600 ] ) ;

        $attacher = new MediaAttacher( new MediaLinksModel() , $medias , $properties , 'medias' , $catalogues ) ;
        $refused  = [] ;

        $this->links->edges = [] ;

        foreach ( array_keys( $this->links->medias ) as $position => $media )
        {
            $this->link( 'places/12' , 'photos' , (string) $media , $position ) ;

            try
            {
                $attacher->attach( $resource , '12' , 'photos' , (string) $media ) ;
            }
            catch ( MediaRejectedException )
            {
                $refused[] = 'medias/' . $media ;
            }
        }

        $property = $properties->get( 'shops' , 'photos' ) ;

        $this->assertNotNull( $property ) ;
        $this->assertSame( [ 'medias/2' , 'medias/3' , 'medias/4' , 'medias/5' , 'medias/7' ] , $refused ) ;
        $this->assertSame( $refused , array_column( self::told( $this->review( $catalogues )->unadmitted( $property ) ) , 1 ) ) ;
    }

    /**
     * The fields the rules ask win over those of the caller : a rule would be asked on another value.
     */
    public function testReadsMoreFieldsOfTheMediaWhenAsked() :void
    {
        $asked = [] ;
        $links = $this->createStub( StreamModel::class ) ;

        $links->method( 'stream' )->willReturnCallback( function( array $init = [] ) use ( &$asked ) :Generator { $asked[] = $init[ Arango::JOINS ][ 'media' ][ AQL::FIELDS ] ?? null ; yield from [] ; } ) ;

        $review = new MediaPropertyReview( $links , 'models:medias' ) ;

        $review->unadmitted( self::property() ) ;
        $review->unadmitted( self::property() , [ 'name' => 'default' , 'width' => 'mine' ] ) ;

        $this->assertEquals( [ MediaAttacher::MEDIA_FIELDS , [ 'name' => 'default' , ...MediaAttacher::MEDIA_FIELDS ] ] , $asked ) ;
    }

}
