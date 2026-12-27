<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\embeds\Vimeo ;
use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaSource ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\models\interfaces\GetModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\VideoObject ;

/**
 * Tests of {@see MediaAttacher} : link a media to a property of a resource, move it, remove it, replace it ; the links
 * of a source ; where a media is used.
 *
 * The type `shops` (collection `places`) has a `logo` (one media, from `posters`), a gallery `photos` (3 media at most,
 * from `posters`, 400 pixels wide at least) and a `notice` that no longer takes media. The media : 1, 2, 3, 4 are images
 * of `posters`, 800 pixels wide ; 5 is a small one, 200 pixels wide ; 6 is a PDF of `sheets` ; 7 is an SVG of `posters`,
 * a type it does not take ; 9 is in the trash. `u42` sent 1 and 3 and owns them ; `u7` sent 2, and sent 4 then gave it to
 * `u42`.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaAttacher::class )]
final class MediaAttacherTest extends TestCase
{
    private MediaAttacher $attacher ;

    private Catalogues $catalogues ;

    private GetModel $medias ;

    private MediaLinksModel $links ;

    private MediaProperties $properties ;

    private MediaResource $shops ;

    protected function setUp() :void
    {
        $this->links = new MediaLinksModel() ;
        $this->shops = new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ]         , 2097152 , maxPixels : 4000000 ) ,
            new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ] , 2097152 ) ,
            new Catalogue( 'videos'  , 'Videos'  , [ 'video/*' , 'audio/*' ] , 2097152 , embeds : [ YouTube::NAME ] ) ,
        ]) ;

        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $this->shops ] ) , $this->catalogues ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'logo'   , 'catalogues' => [ 'posters' ] ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' ] , 'max' => 3 , 'minWidth' => 400 ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'notice' , 'catalogues' => [ 'sheets' ] , 'active' => false ] ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'films'  , 'catalogues' => [ 'videos' ] , 'max' => 3 , 'mimeTypes' => [ 'video/*' ] ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'sounds' , 'catalogues' => [ 'videos' ] , 'mimeTypes' => [ 'audio/*' ] ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'any'    , 'catalogues' => [ 'videos' ] ] ) ;

        $embedded = static fn( string $site ) :array =>
        [
            Schema::ADDITIONAL_TYPE => VideoObject::getSchemaType() ,
            MediaProp::CATALOGUE    => 'videos' ,
            MediaProp::NATURE       => MediaNature::EMBEDDED ,
            MediaProp::SOURCE       => [ MediaSource::NAME => $site , MediaSource::IDENTIFIER => '76979871' ] ,
        ] ;

        $records =
        [
            '20' => $embedded( YouTube::NAME ) ,
            '21' => $embedded( Vimeo::NAME ) ,
            '1' => [ 'author' => 'u42' , 'owner' => 'u42' , 'catalogue' => 'posters' , 'encodingFormat' => 'image/webp' , 'width' => 800 , 'height' => 600 , 'contentSize' => 1024 ] ,
            '2' => [ 'author' => 'u7' , 'owner' => 'u7' , 'catalogue' => 'posters' , 'encodingFormat' => 'image/webp' , 'width' => 800 , 'height' => 600 , 'contentSize' => 1024 ] ,
            '3' => [ 'author' => 'u42' , 'owner' => 'u42' , 'catalogue' => 'posters' , 'encodingFormat' => 'image/webp' , 'width' => 800 , 'height' => 600 , 'contentSize' => 1024 ] ,
            '4' => [ 'author' => 'u7' , 'owner' => 'u42' , 'catalogue' => 'posters' , 'encodingFormat' => 'image/webp' , 'width' => 800 , 'height' => 600 , 'contentSize' => 1024 ] ,
            '5' => [ 'catalogue' => 'posters' , 'encodingFormat' => 'image/webp' , 'width' => 200 , 'height' => 150 , 'contentSize' => 512  ] ,
            '6' => [ 'catalogue' => 'sheets'  , 'encodingFormat' => 'application/pdf' , 'contentSize' => 2048 ] ,
            '7' => [ 'catalogue' => 'posters' , 'encodingFormat' => 'image/svg+xml' , 'contentSize' => 512 ] ,
            '8' => [ 'catalogue' => 'posters' , 'encodingFormat' => 'image/webp' , 'width' => 800 , 'height' => 600 , 'closedIn' => '101' ] ,
            '9' => [ 'catalogue' => 'posters' , 'encodingFormat' => 'image/webp' , 'width' => 800 , 'height' => 600 , 'trashed' => '2027-01-02T10:00:00+01:00' ] ,
        ] ;

        $medias = $this->createStub( GetModel::class ) ;

        $medias->method( 'get' )->willReturnCallback
        (
            static function( array $init = [] ) use ( $records ) :?object
            {
                $key = $init[ Arango::VALUE ] ?? null ;

                return is_string( $key ) && isset( $records[ $key ] ) ? (object) [ '_key' => $key , 'trashed' => null , ...$records[ $key ] ] : null ;
            }
        ) ;

        $this->medias     = $medias ;
        $this->properties = $properties ;
        $this->attacher   = new MediaAttacher( $this->links , $medias , $properties , 'medias' ) ;
    }

    /**
     * Returns a field of a link, as a text.
     */
    private static function field( object $link , string $name ) :string
    {
        $value = ( (array) $link )[ $name ] ?? null ;

        return is_string( $value ) ? $value : '' ;
    }

    private function refused( string $reason , callable $call ) :void
    {
        try
        {
            $call() ;
            $this->fail( sprintf( 'The link should be refused : %s.' , $reason ) ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( $reason , $rejection->reason ) ;
        }
    }

    public function testAMediaItsCatalogueNoLongerTakesIsNotLinkedAgainButKeepsItsLinks() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'logo' , '7' ) ;

        $attacher = new MediaAttacher( $this->links , $this->medias , $this->properties , 'medias' , $this->catalogues ) ;

        $this->refused( MediaRejection::NOT_ADMITTED , fn() => $attacher->attach( $this->shops , '13' , 'logo' , '7' ) ) ;
        $this->refused( MediaRejection::NOT_ADMITTED , fn() => $attacher->replace( $this->shops , '14' , 'logo' , '7' ) ) ;

        $this->assertCount( 1 , $attacher->links( $this->shops , '12' , 'logo' ) , 'the link it had stays' ) ;
        $this->assertSame( 'medias/1' , self::field( $attacher->attach( $this->shops , '13' , 'logo' , '1' ) , '_to' ) , 'a media it takes is linked' ) ;
    }

    public function testLinksAMediaAtTheEndOfAProperty() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' , author : 'u42' ) ;
        $link = $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;

        $this->assertSame( [ '0:medias/1' , '1:medias/2' ] , $this->links->order( 'places/12' , 'photos' ) ) ;
        $this->assertSame( 'places/12' , self::field( $link , '_from' ) ) ;
        $this->assertSame( 'shops'     , self::field( $link , 'additionalType' ) ) ;
        $this->assertSame( 'manual'    , self::field( $link , 'origin' ) ) ;
    }

    public function testLinksAMediaAtAPlaceAndMovesTheOthersDown() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '3' , 0 ) ;

        $this->assertSame( [ '0:medias/3' , '1:medias/1' , '2:medias/2' ] , $this->links->order( 'places/12' , 'photos' ) ) ;
    }

    public function testTheBrokenLinksAreThoseWhoseResourceOrMediaIsGone() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;
        $this->attacher->attach( $this->shops , '13' , 'photos' , '3' ) ;
        $this->attacher->attach( $this->shops , '14' , 'logo'   , '4' ) ;

        $this->assertSame( [] , $this->attacher->broken() ) ;

        $this->links->gone = [ 'places/13' , 'medias/1' ] ;

        $broken = array_map( static fn( object $link ) :string => self::field( $link , '_from' ) . ' → ' . self::field( $link , '_to' ) , $this->attacher->broken() ) ;

        $this->assertSame( [ 'places/12 → medias/1' , 'places/13 → medias/3' ] , $broken ) ;
        $this->assertCount( 2 , $this->attacher->broken( 'shops' ) ) ;
        $this->assertSame( [] , $this->attacher->broken( 'posters' ) , 'another type of resource' ) ;
    }

    public function testTheBrokenLinksGoAndTheOthersMoveUp() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '3' ) ;
        $this->attacher->attach( $this->shops , '13' , 'logo'   , '4' ) ;

        $this->links->gone = [ 'medias/1' , 'places/13' ] ;

        $this->assertSame( 0 , $this->attacher->detachBroken( 'posters' ) , 'another type of resource' ) ;
        $this->assertSame( 2 , $this->attacher->detachBroken() ) ;
        $this->assertSame( [ '0:medias/2' , '1:medias/3' ] , $this->links->order( 'places/12' , 'photos' ) ) ;
        $this->assertSame( [] , $this->links->order( 'places/13' , 'logo' ) ) ;
        $this->assertSame( 0 , $this->attacher->detachBroken() ) ;
    }

    public function testALinkIsRefusedWhenThePropertyOrTheMediaCannotBeLinked() :void
    {
        $this->refused( MediaRejection::UNKNOWN_PROPERTY  , fn() => $this->attacher->attach( $this->shops , '12' , 'banner' , '1' ) ) ;
        $this->refused( MediaRejection::INACTIVE_PROPERTY , fn() => $this->attacher->attach( $this->shops , '12' , 'notice' , '6' ) ) ;
        $this->refused( MediaRejection::UNKNOWN_MEDIA     , fn() => $this->attacher->attach( $this->shops , '12' , 'photos' , '404' ) ) ;
        $this->refused( MediaRejection::UNKNOWN_MEDIA     , fn() => $this->attacher->attach( $this->shops , '12' , 'photos' , '9' ) ) ;
        $this->refused( MediaRejection::NOT_ADMITTED      , fn() => $this->attacher->attach( $this->shops , '12' , 'photos' , '6' ) ) ;
        $this->refused( MediaRejection::NOT_ADMITTED      , fn() => $this->attacher->attach( $this->shops , '12' , 'photos' , '5' ) ) ;

        $this->assertSame( [] , $this->links->edges ) ;
    }

    public function testAMediaIsOnceInAPropertyAndAPropertyIsNeverOverfull() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;

        $this->refused( MediaRejection::ALREADY_ATTACHED , fn() => $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ) ;

        $this->attacher->attach( $this->shops , '12' , 'logo' , '1' ) ;
        $this->attacher->attach( $this->shops , '14' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '3' ) ;

        $this->refused( MediaRejection::PROPERTY_FULL , fn() => $this->attacher->attach( $this->shops , '12' , 'photos' , '4' ) ) ;
        $this->refused( MediaRejection::PROPERTY_FULL , fn() => $this->attacher->attach( $this->shops , '12' , 'logo' , '2' ) ) ;
    }

    public function testMovesALink() :void
    {
        $first = $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;

        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '3' ) ;

        $this->assertNotNull( $this->attacher->move( $this->shops , '12' , 'photos' , self::field( $first , '_key' ) , 9 ) ) ;
        $this->assertSame( [ '0:medias/2' , '1:medias/3' , '2:medias/1' ] , $this->links->order( 'places/12' , 'photos' ) ) ;
        $this->assertNull( $this->attacher->move( $this->shops , '12' , 'logo' , self::field( $first , '_key' ) , 0 ) , 'not a link of the logo' ) ;
    }

    public function testRemovesALinkAndMovesTheOthersUp() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;
        $second = $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '3' ) ;

        $this->assertTrue( $this->attacher->detach( $this->shops , '12' , 'photos' , self::field( $second , '_key' ) ) ) ;
        $this->assertSame( [ '0:medias/1' , '1:medias/3' ] , $this->links->order( 'places/12' , 'photos' ) ) ;
        $this->assertFalse( $this->attacher->detach( $this->shops , '14' , 'photos' , self::field( $second , '_key' ) ) ) ;
    }

    public function testALinkOfASourceIsChangedOnlyByItsSource() :void
    {
        $link = $this->attacher->attach( $this->shops , '12' , 'photos' , '1' , origin : 'catalog' ) ;
        $key  = self::field( $link , '_key' ) ;

        $this->refused( MediaRejection::MANAGED_BY_SOURCE , fn() => $this->attacher->detach( $this->shops , '12' , 'photos' , $key ) ) ;
        $this->refused( MediaRejection::MANAGED_BY_SOURCE , fn() => $this->attacher->move( $this->shops , '12' , 'photos' , $key , 1 ) ) ;
        $this->assertTrue( $this->attacher->detach( $this->shops , '12' , 'photos' , $key , 'catalog' ) ) ;
    }

    public function testReplacesTheMediaOfAPropertyOfOneMedia() :void
    {
        $this->attacher->replace( $this->shops , '12' , 'logo' , '1' ) ;
        $this->attacher->replace( $this->shops , '12' , 'logo' , '2' ) ;
        $this->attacher->replace( $this->shops , '12' , 'logo' , '2' ) ;

        $this->assertSame( [ '0:medias/2' ] , $this->links->order( 'places/12' , 'logo' ) ) ;

        $this->refused( MediaRejection::NOT_ADMITTED , fn() => $this->attacher->replace( $this->shops , '12' , 'photos' , '1' ) ) ;

        $this->attacher->replace( $this->shops , '14' , 'logo' , '1' , 'catalog' ) ;

        $this->refused( MediaRejection::MANAGED_BY_SOURCE , fn() => $this->attacher->replace( $this->shops , '14' , 'logo' , '2' ) ) ;
    }

    public function testASourceSetsItsLinksAndLeavesThoseSetByHand() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '4' ) ;

        $run = $this->attacher->sync( $this->shops , '12' , 'catalog' , [ 'photos' => [ '2' , '1' , '5' ] , 'logo' => [ '3' ] ] ) ;

        $this->assertSame( 3 , $run[ 'attached' ] ) ;
        $this->assertSame( 0 , $run[ 'detached' ] ) ;
        $this->assertCount( 1 , $run[ 'failures' ] , 'the small image' ) ;
        $this->assertSame( [ '0:medias/2' , '1:medias/1' , '2:medias/4' ] , $this->links->order( 'places/12' , 'photos' ) ) ;

        $run = $this->attacher->sync( $this->shops , '12' , 'catalog' , [ 'photos' => [ '1' ] ] ) ;

        $this->assertSame( 1 , $run[ 'detached' ] ) ;
        $this->assertSame( [ '0:medias/1' , '1:medias/4' ] , $this->links->order( 'places/12' , 'photos' ) ) ;
        $this->assertSame( [ '0:medias/3' ] , $this->links->order( 'places/12' , 'logo' ) , 'a property not named is left as it is' ) ;
    }

    public function testASourceIsNeverAPerson() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->attacher->sync( $this->shops , '12' , 'manual' , [] ) ;
    }

    public function testTellsWhereAMediaIsUsedAndRemovesItsLinks() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '12' , 'logo'   , '1' ) ;
        $this->attacher->attach( $this->shops , '14' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '14' , 'photos' , '3' ) ;

        $this->assertSame
        (
            [ 'places/12 logo' , 'places/12 photos' , 'places/14 photos' ] ,
            array_map( static fn( object $link ) :string => self::field( $link , '_from' ) . ' ' . self::field( $link , 'property' ) , $this->attacher->usages( '1' ) )
        ) ;

        $this->assertSame( 3 , $this->attacher->detachMedia( '1' ) ) ;
        $this->assertSame( [] , $this->attacher->usages( '1' ) ) ;
        $this->assertSame( [ '0:medias/3' ] , $this->links->order( 'places/14' , 'photos' ) , 'the others move up' ) ;
    }

    public function testCountsTheLinksOfAProperty() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '14' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '14' , 'logo'   , '1' ) ;

        $photos = $this->attacher->links( $this->shops , '14' ) ;

        $this->assertCount( 2 , $photos ) ;
        $this->assertSame( 'logo' , self::field( $photos[ 0 ] , 'property' ) , 'by property, then by position' ) ;
    }

    public function testTheKeyOfAResourceIsOneSegment() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->attacher->links( $this->shops , '12/13' ) ;
    }

    public function testAMediaOfAClosedFolderIsNotLinked() :void
    {
        $this->refused( MediaRejection::CLOSED , fn() => $this->attacher->attach( $this->shops , '1' , 'photos' , '8' ) ) ;
        $this->refused( MediaRejection::CLOSED , fn() => $this->attacher->replace( $this->shops , '1' , 'logo' , '8' ) ) ;
    }

    /**
     * A property that takes the videos takes one of another site ; one that takes the sounds does not.
     */
    public function testAVideoOfAnotherSiteIsLinkedWhereTheVideosAre() :void
    {
        $attacher = new MediaAttacher( $this->links , $this->medias , $this->properties , 'medias' , $this->catalogues ) ;

        foreach ( [ 'films' , 'any' ] as $property )
        {
            $this->assertSame( 'medias/20' , self::field( $attacher->attach( $this->shops , '12' , $property , '20' ) , Schema::_TO ) ) ;
        }

        $this->refused( MediaRejection::NOT_ADMITTED , fn() => $attacher->attach( $this->shops , '12' , 'sounds' , '20' ) ) ;
        $this->refused( MediaRejection::NOT_ADMITTED , fn() => $attacher->attach( $this->shops , '12' , 'films'  , '21' ) ) ;
    }

    /**
     * The reason and the count of the refusal to take media away ; null when they may be.
     *
     * @param list<string> $medias
     *
     * @return array{string, mixed}|null
     */
    private function held( array $medias , bool $confirmed = false ) :?array
    {
        try
        {
            $this->attacher->assertReleasable( $medias , $confirmed ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return [ $rejection->reason , $rejection->details[ 'count' ] ?? null ] ;
        }

        return null ;
    }

    public function testAMediaUsedIsTakenAwayOnceConfirmed() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '14' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;

        $this->assertSame( [ MediaRejection::USED , 2 ] , $this->held( [ '1' ] ) ) ;
        $this->assertSame( [ MediaRejection::USED , 3 ] , $this->held( [ '1' , '2' ] ) , 'several media, in one reading' ) ;
        $this->assertNull( $this->held( [ '1' , '2' ] , confirmed : true ) ) ;
        $this->assertNull( $this->held( [ '3' ] ) , 'used nowhere' ) ;
        $this->assertNull( $this->held( [] ) , 'no media, not all of them' ) ;
        $this->assertSame( 2 , $this->attacher->used( [ '1' , '2' , '3' ] ) , 'the media used, not the uses' ) ;
    }

    public function testAMediaAPropertyNeedsIsNeverTakenAway() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '12' , 'logo'   , '1' ) ;

        $this->properties->change( 'shops.logo' , [ 'required' => true ] ) ;

        $this->assertSame( [ MediaRejection::REQUIRED_PROPERTY , 1 ] , $this->held( [ '1' ] ) , 'the uses of the properties that need it' ) ;
        $this->assertSame( [ MediaRejection::REQUIRED_PROPERTY , 1 ] , $this->held( [ '1' ] , confirmed : true ) ) ;
    }

    public function testALinkWhoseResourceIsGoneIsNoUse() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;

        $this->links->gone = [ 'places/12' ] ;

        $this->assertNull( $this->held( [ '1' ] ) ) ;
        $this->assertSame( 0 , $this->attacher->used( [ '1' ] ) ) ;
        $this->assertCount( 1 , $this->attacher->usages( '1' ) , 'it is still told' ) ;
    }

    /**
     * Returns the media of links, in their order.
     *
     * @param list<object> $links
     *
     * @return list<string>
     */
    private static function ends( array $links ) :array
    {
        return array_map( static fn( object $link ) :string => self::field( $link , '_to' ) , $links ) ;
    }

    public function testALinkTellsWhetherItsFileWasSentForTheResource() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' , own : true ) ;
        $this->attacher->replace( $this->shops , '12' , 'logo' , '3' , own : true ) ;
        $this->attacher->sync( $this->shops , '14' , 'catalog' , [ 'photos' => [ '4' ] ] ) ;

        $this->assertSame( [ false , true , true , false ] , array_column( $this->links->edges , 'own' ) , 'never for a source' ) ;
    }

    public function testOnlyAMediaTheCallerSentAndNothingUsesIsSentForAResource() :void
    {
        $this->attacher->assertOwnable( $this->shops , '12' , 'photos' , '1' , 'u42' ) ;

        $this->refused( MediaRejection::NOT_OWN , fn() => $this->attacher->assertOwnable( $this->shops , '12' , 'photos' , '2'   , 'u42' ) ) ;
        $this->refused( MediaRejection::NOT_OWN , fn() => $this->attacher->assertOwnable( $this->shops , '12' , 'photos' , '4'   , 'u42' ) ) ;
        $this->refused( MediaRejection::NOT_OWN , fn() => $this->attacher->assertOwnable( $this->shops , '12' , 'photos' , '4'   , 'u7'  ) ) ;
        $this->refused( MediaRejection::NOT_OWN , fn() => $this->attacher->assertOwnable( $this->shops , '12' , 'photos' , '404' , 'u42' ) ) ;
        $this->refused( MediaRejection::NOT_OWN , fn() => $this->attacher->assertOwnable( $this->shops , '12' , 'photos' , '5'   , null  ) ) ;

        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;
        $this->attacher->assertOwnable( $this->shops , '12' , 'photos' , '1' , 'u42' ) ;

        $this->refused( MediaRejection::NOT_OWN , fn() => $this->attacher->assertOwnable( $this->shops , '14' , 'photos' , '1' , 'u42' ) ) ;
        $this->refused( MediaRejection::NOT_OWN , fn() => $this->attacher->assertOwnable( $this->shops , '12' , 'logo'   , '1' , 'u42' ) ) ;
    }

    public function testTheLastMediaOfAPropertyThatNeedsItIsReplacedNeverTakenOut() :void
    {
        $this->properties->change( 'shops.photos' , [ 'required' => true ] ) ;
        $this->properties->change( 'shops.logo'   , [ 'required' => true ] ) ;

        $first  = self::field( $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) , '_key' ) ;
        $second = self::field( $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) , '_key' ) ;

        $this->assertTrue( $this->attacher->detach( $this->shops , '12' , 'photos' , $first ) , 'one is left' ) ;
        $this->refused( MediaRejection::REQUIRED_PROPERTY , fn() => $this->attacher->detach( $this->shops , '12' , 'photos' , $second ) ) ;
        $this->assertSame( [ '0:medias/2' ] , $this->links->order( 'places/12' , 'photos' ) ) ;

        $this->attacher->replace( $this->shops , '12' , 'logo' , '1' ) ;
        $this->attacher->replace( $this->shops , '12' , 'logo' , '3' ) ;

        $this->assertSame( [ '0:medias/3' ] , $this->links->order( 'places/12' , 'logo' ) ) ;
    }

    public function testASourceNeverEmptiesAPropertyThatNeedsItsMedia() :void
    {
        $this->properties->change( 'shops.photos' , [ 'required' => true ] ) ;
        $this->attacher->sync( $this->shops , '12' , 'catalog' , [ 'photos' => [ '1' , '2' ] ] ) ;

        foreach ( [ 'no media' => [] , 'a media refused' => [ '5' ] ] as $case => $medias )
        {
            $run = $this->attacher->sync( $this->shops , '12' , 'catalog' , [ 'photos' => $medias ] ) ;

            $this->assertSame( 0 , $run[ 'detached' ] , $case ) ;
            $this->assertCount( 1 , $run[ 'failures' ] , $case ) ;
            $this->assertSame( [ '0:medias/1' , '1:medias/2' ] , $this->links->order( 'places/12' , 'photos' ) , $case ) ;
        }

        $this->assertSame( 2 , $this->attacher->sync( $this->shops , '12' , 'catalog' , [ 'photos' => [ '3' ] ] )[ 'detached' ] , 'another one takes their place' ) ;
        $this->assertSame( [ '0:medias/3' ] , $this->links->order( 'places/12' , 'photos' ) ) ;
    }

    public function testTheLinksRemovedAreGivenBack() :void
    {
        $removed = [] ;
        $first   = self::field( $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) , '_key' ) ;

        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;
        $this->attacher->detach( $this->shops , '12' , 'photos' , $first , removed : $removed ) ;
        $this->assertSame( [ 'medias/1' ] , self::ends( $removed ) ) ;

        $this->attacher->detach( $this->shops , '12' , 'photos' , $first , removed : $removed ) ;
        $this->assertSame( [] , $removed , 'no such link any more' ) ;

        $this->attacher->replace( $this->shops , '12' , 'logo' , '3' , removed : $removed ) ;
        $this->assertSame( [] , $removed ) ;

        $this->attacher->replace( $this->shops , '12' , 'logo' , '4' , removed : $removed ) ;
        $this->assertSame( [ 'medias/3' ] , self::ends( $removed ) ) ;

        $this->attacher->replace( $this->shops , '12' , 'logo' , '4' , removed : $removed ) ;
        $this->assertSame( [] , $removed , 'the same media stays' ) ;

        $this->attacher->attach( $this->shops , '14' , 'photos' , '1' ) ;

        $this->links->gone = [ 'places/14' ] ;

        $this->attacher->detachBroken( null , $removed ) ;
        $this->assertSame( [ 'medias/1' ] , self::ends( $removed ) ) ;
    }

    public function testAResourceThatIsGoneLeavesNoLinkEvenOfAPropertyThatNeedsItsMedia() :void
    {
        $this->properties->change( 'shops.logo' , [ 'required' => true ] ) ;

        $this->attacher->attach( $this->shops , '12' , 'logo'   , '1' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' , origin : 'catalog' ) ;
        $this->attacher->attach( $this->shops , '14' , 'photos' , '3' ) ;

        $this->assertSame( [ 'medias/1' , 'medias/2' ] , self::ends( $this->attacher->detachResource( $this->shops , '12' ) ) ) ;
        $this->assertSame( [ 'places/14' ] , array_column( $this->links->edges , '_from' ) ) ;
        $this->assertSame( [] , $this->attacher->detachResource( $this->shops , '12' ) ) ;
    }

    /**
     * Whether a replacement is refused : the reason, or null.
     */
    private function refusal( ?string $id , string $property , ?string $media ) :?string
    {
        $before = $this->links->edges ;

        try
        {
            $this->attacher->assertReplaceable( $this->shops , $id , $property , $media ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            return $rejection->reason ;
        }
        finally
        {
            $this->assertSame( $before , $this->links->edges , 'nothing is written' ) ;
        }

        return null ;
    }

    public function testAReplacementIsCheckedWithoutWritingAnything() :void
    {
        $this->attacher->replace( $this->shops , '12' , 'logo' , '1' ) ;
        $this->attacher->replace( $this->shops , '14' , 'logo' , '1' , 'catalog' ) ;

        $this->assertNull( $this->refusal( '12' , 'logo' , '2' ) ) ;
        $this->assertNull( $this->refusal( '12' , 'logo' , null ) ) ;
        $this->assertSame( MediaRejection::UNKNOWN_PROPERTY  , $this->refusal( '12' , 'banner' , '2'   ) ) ;
        $this->assertSame( MediaRejection::INACTIVE_PROPERTY , $this->refusal( '12' , 'notice' , '6'   ) ) ;
        $this->assertSame( MediaRejection::UNKNOWN_MEDIA     , $this->refusal( '12' , 'logo'   , '404' ) ) ;
        $this->assertSame( MediaRejection::UNKNOWN_MEDIA     , $this->refusal( '12' , 'logo'   , ''    ) ) ;
        $this->assertSame( MediaRejection::UNKNOWN_MEDIA     , $this->refusal( '12' , 'logo'   , '9'   ) ) ;
        $this->assertSame( MediaRejection::CLOSED            , $this->refusal( '12' , 'logo'   , '8'   ) ) ;
        $this->assertSame( MediaRejection::NOT_ADMITTED      , $this->refusal( '12' , 'logo'   , '6'   ) ) ;
        $this->assertSame( MediaRejection::NOT_ADMITTED      , $this->refusal( '12' , 'photos' , '2'   ) , 'a list' ) ;
        $this->assertSame( MediaRejection::MANAGED_BY_SOURCE , $this->refusal( '14' , 'logo'   , '2'   ) ) ;
        $this->assertSame( MediaRejection::MANAGED_BY_SOURCE , $this->refusal( '14' , 'logo'   , null  ) ) ;
    }

    public function testAMediaTheCallerDoesNotReadIsUnknown() :void
    {
        $check = function( array $catalogues ) :void
        {
            $this->attacher->assertReplaceable( $this->shops , '12' , 'logo' , '1' , catalogues : $catalogues ) ;
        } ;

        $this->refused( MediaRejection::UNKNOWN_MEDIA , static fn() => $check( [] ) ) ;
        $this->refused( MediaRejection::UNKNOWN_MEDIA , static fn() => $check( [ 'elsewhere' ] ) ) ;

        $this->attacher->replace( $this->shops , '12' , 'logo' , '1' ) ;

        $check( [] ) ;

        $this->assertSame( [ '0:medias/1' ] , $this->links->order( 'places/12' , 'logo' ) , 'the one it holds is never refused' ) ;
    }

    public function testAResourceAboutToBeCreatedHoldsNoMediaYet() :void
    {
        $this->properties->change( 'shops.logo' , [ 'required' => true ] ) ;

        $this->assertNull( $this->refusal( null , 'logo' , '1' ) ) ;
        $this->assertNull( $this->refusal( null , 'logo' , null ) , 'nothing to take out' ) ;
        $this->assertSame( MediaRejection::NOT_ADMITTED , $this->refusal( null , 'logo' , '6' ) ) ;
    }

    /**
     * The rules of a property became stricter after a media was put in it : the media given again stays, another one is refused.
     */
    public function testTheSameMediaIsNeverRefusedWhateverTheRulesBecame() :void
    {
        $link = self::field( $this->attacher->replace( $this->shops , '12' , 'logo' , '1' ) , '_key' ) ;

        foreach ( [ 'lighter' => [ 'maxBytes' => 100 ] , 'inactive' => [ 'active' => false ] ] as $case => $rules )
        {
            $removed = [] ;

            $this->properties->change( 'shops.logo' , $rules ) ;

            $this->assertNull( $this->refusal( '12' , 'logo' , '1' ) , $case ) ;
            $this->assertSame( $link , self::field( $this->attacher->replace( $this->shops , '12' , 'logo' , '1' , removed : $removed ) , '_key' ) , $case ) ;
            $this->assertSame( [] , $removed , $case ) ;
            $this->assertNotNull( $this->refusal( '12' , 'logo' , '2' ) , $case ) ;
            $this->assertNotNull( $this->refusal( '14' , 'logo' , '1' ) , $case . ' : new for another resource' ) ;
        }
    }

    /**
     * Puts two media in a property of one media, as two replacements that cross do.
     */
    private function crossed( string $first , string $second , string $origin = 'manual' ) :void
    {
        $this->attacher->replace( $this->shops , '12' , 'logo' , $first ) ;

        $this->links->insert( [ Arango::DOC =>
        [
            '_from'          => 'places/12' ,
            '_to'            => 'medias/' . $second ,
            'additionalType' => 'shops' ,
            'property'       => 'logo' ,
            'position'       => 1 ,
            'origin'         => $origin ,
        ] ]) ;
    }

    public function testTheMediaAskedIsTheOneShownAfterTwoReplacementsThatCrossed() :void
    {
        $removed = [] ;

        $this->crossed( '1' , '2' ) ;

        $link = $this->attacher->replace( $this->shops , '12' , 'logo' , '2' , removed : $removed ) ;

        $this->assertSame( [ 'medias/1' ] , self::ends( $removed ) ) ;
        $this->assertSame( [ '0:medias/2' ] , $this->links->order( 'places/12' , 'logo' ) ) ;
        $this->assertSame( 0 , ( (array) $link )[ 'position' ] ?? null ) ;
    }

    public function testNothingIsRemovedWhenOneOfTheLinksIsHeldByASource() :void
    {
        $this->crossed( '1' , '2' , 'catalog' ) ;

        $this->refused( MediaRejection::MANAGED_BY_SOURCE , fn() => $this->attacher->replace( $this->shops , '12' , 'logo' , '3' ) ) ;
        $this->refused( MediaRejection::MANAGED_BY_SOURCE , fn() => $this->attacher->clear( $this->shops , '12' , 'logo' ) ) ;

        $this->assertSame( [ '0:medias/1' , '1:medias/2' ] , $this->links->order( 'places/12' , 'logo' ) ) ;
    }

    public function testEmptiesAProperty() :void
    {
        $this->attacher->replace( $this->shops , '12' , 'logo' , '1' ) ;
        $this->attacher->replace( $this->shops , '14' , 'logo' , '1' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '3' ) ;

        $this->assertSame( [ 'medias/1' ] , self::ends( $this->attacher->clear( $this->shops , '12' , 'logo' ) ) ) ;
        $this->assertSame( [] , $this->links->order( 'places/12' , 'logo' ) ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->links->order( 'places/14' , 'logo' ) , 'another resource' ) ;
        $this->assertSame( [ '0:medias/2' , '1:medias/3' ] , $this->links->order( 'places/12' , 'photos' ) , 'another property' ) ;

        $this->assertSame( [ 'medias/2' , 'medias/3' ] , self::ends( $this->attacher->clear( $this->shops , '12' , 'photos' ) ) ) ;
    }

    public function testAPropertyThatNeedsItsMediaIsNotEmptied() :void
    {
        $this->properties->change( 'shops.logo' , [ 'required' => true ] ) ;

        $this->assertSame( [] , $this->attacher->clear( $this->shops , '12' , 'logo' ) , 'empty already' ) ;

        $this->attacher->replace( $this->shops , '12' , 'logo' , '1' ) ;

        $this->assertSame( MediaRejection::REQUIRED_PROPERTY , $this->refusal( '12' , 'logo' , null ) ) ;
        $this->refused( MediaRejection::REQUIRED_PROPERTY , fn() => $this->attacher->clear( $this->shops , '12' , 'logo' ) ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->links->order( 'places/12' , 'logo' ) ) ;
    }

    public function testAPropertyThatIsNotThereIsEmptyAlready() :void
    {
        $this->assertNull( $this->refusal( '12' , 'banner' , null ) ) ;
        $this->assertSame( [] , $this->attacher->clear( $this->shops , '12' , 'banner' ) ) ;
    }

    public function testCountsTheLinksOfEachPropertyEvenOneThatIsGone() :void
    {
        $this->assertSame( [] , $this->attacher->counts() ) ;

        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '13' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '12' , 'logo'   , '1' ) ;

        $this->links->insert( [ Arango::DOC => [ '_from' => 'places/12' , '_to' => 'medias/1' , 'additionalType' => 'shops' , 'property' => 'plan' , 'position' => 0 ] ] ) ;

        $this->assertSame( [ 'shops.logo' => 1 , 'shops.photos' => 2 , 'shops.plan' => 1 ] , $this->attacher->counts() ) ;
    }

    public function testReadsEveryLinkOfAPropertyByResourceThenByPosition() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '2'  , 'photos' , '3' ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , '2' , 0 ) ;
        $this->attacher->attach( $this->shops , '12' , 'logo'   , '1' ) ;

        $this->links->insert( [ Arango::DOC => [ '_from' => 'events/7' , '_to' => 'medias/1' , 'additionalType' => 'visits' , 'property' => 'photos' , 'position' => 0 ] ] ) ;

        $held = $this->attacher->held( 'shops' , 'photos' ) ;

        $this->assertSame
        (
            [ [ 'places/2' , 'medias/3' ] , [ 'places/12' , 'medias/2' ] , [ 'places/12' , 'medias/1' ] ] ,
            array_map( static fn( object $link ) :array => [ self::field( $link , '_from' ) , self::field( $link , '_to' ) ] , $held )
        ) ;

        $this->attacher->discard( $held ) ;

        $this->assertSame( [] , $this->attacher->held( 'shops' , 'photos' ) ) ;
        $this->assertSame( [ 'shops.logo' => 1 , 'visits.photos' => 1 ] , $this->attacher->counts() ) ;
    }

    /**
     * What is written in a file is what the base holds : the key of the user, not a person.
     */
    public function testTheAuthorOfALinkHeldIsAKey() :void
    {
        $this->assertSame( array_keys( MediaAttacher::FIELDS ) , array_keys( MediaAttacher::HELD_FIELDS ) ) ;
        $this->assertSame( Filter::JOIN    , MediaAttacher::FIELDS[ Schema::AUTHOR ] ) ;
        $this->assertSame( Filter::DEFAULT , MediaAttacher::HELD_FIELDS[ Schema::AUTHOR ] ) ;
    }

    public function testAPropertyIsAskedOfARecordThatIsNotThereYet() :void
    {
        $image = [ 'catalogue' => 'posters' , 'encodingFormat' => 'image/png' , 'contentSize' => 2048 , 'width' => 800 , 'height' => 600 ] ;

        $this->assertSame( 3 , $this->attacher->propertyFor( $this->shops , 'photos' , (object) $image )->max ) ;

        $refused =
        [
            MediaRejection::NOT_ADMITTED      => [ 'photos' , [ 'width' => 100 ] ] ,
            MediaRejection::CLOSED            => [ 'photos' , [ 'closedIn' => '7' ] ] ,
            MediaRejection::INACTIVE_PROPERTY => [ 'notice' , [ 'catalogue' => 'sheets' ] ] ,
            MediaRejection::UNKNOWN_PROPERTY  => [ 'gone' , [] ] ,
        ] ;

        foreach ( $refused as $reason => [ $property , $fields ] )
        {
            try
            {
                $this->attacher->propertyFor( $this->shops , $property , (object) [ ...$image , ...$fields ] ) ;
                $this->fail( $reason ) ;
            }
            catch ( MediaRejectedException $rejection )
            {
                $this->assertSame( $reason , $rejection->reason ) ;
            }
        }
    }

    /**
     * The media of a property, for several resources at once.
     */
    public function testTheMediaOfAPropertyAreReadForSeveralResources() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'logo'   , '1' ) ;
        $this->attacher->attach( $this->shops , '13' , 'photos' , '1' ) ;
        $this->attacher->attach( $this->shops , '14' , 'logo'   , '2' ) ;
        $this->attacher->attach( $this->shops , '15' , 'logo'   , '2' ) ;

        $medias = $this->attacher->medias( $this->shops , [ '12' , '13' , '14' ] , 'logo' ) ;

        ksort( $medias ) ;

        $this->assertSame( [ 12 => '1' , 14 => '2' ] , $medias , 'neither another property, nor a resource not asked' ) ;
        $this->assertSame( [] , $this->attacher->medias( $this->shops , [] , 'logo' ) ) ;
    }
}
