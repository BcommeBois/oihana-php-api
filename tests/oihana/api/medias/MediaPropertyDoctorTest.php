<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use DI\Container ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaPropertyDoctor ;
use oihana\api\medias\MediaPropertyReview ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\arango\enums\Arango ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use stdClass ;

/**
 * Tests of {@see MediaPropertyDoctor} : the properties missing, those that no longer hold, the links to one that is gone, the
 * resources without the media they need, and what each holds.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaPropertyDoctor::class )]
final class MediaPropertyDoctorTest extends TestCase
{
    private MediaLinksModel $links ;

    private MediaPropertiesModel $model ;

    private MediaCountedModel $shops ;

    protected function setUp() :void
    {
        $this->links = new MediaLinksModel() ;
        $this->model = new MediaPropertiesModel() ;
        $this->shops = new MediaCountedModel( [ 'places/12' , 'places/13' , 'places/14' ] ) ;

        $this->model->documents =
        [
            'shops.logo'   => [ '_key' => 'shops.logo'   , 'resource' => 'shops' , 'name' => 'logo'   , 'max' => 1  , 'catalogues' => [ 'posters' ] ] ,
            'shops.photos' => [ '_key' => 'shops.photos' , 'resource' => 'shops' , 'name' => 'photos' , 'max' => 12 , 'catalogues' => [ 'posters' ] , 'minWidth' => 800 ] ,
        ] ;
    }

    /**
     * The container that holds the model of the shops.
     */
    private function container() :Container
    {
        return new Container( [ 'models:shops' => $this->shops ] ) ;
    }

    /**
     * The record of a media the logo takes.
     *
     * @return array<string, mixed>
     */
    private static function media( string $key ) :array
    {
        return [ '_key' => $key , 'catalogue' => 'posters' , 'nature' => 'hosted' , 'encodingFormat' => 'image/png' , 'contentSize' => 1000 , 'width' => 1200 , 'height' => 900 ] ;
    }

    /**
     * @param list<array<string, mixed>> $expected
     */
    private function doctor( array $expected = [] , bool $review = true , ?Container $container = null ) :MediaPropertyDoctor
    {
        $catalogues = new Catalogues
        ([
            new Catalogue( 'drafts'  , 'Drafts'  , [ 'image/png' ] , 2097152 , maxPixels : 10000000 , active : false ) ,
            new Catalogue( 'posters' , 'Posters' , [ 'image/png' ] , 2097152 , maxPixels : 10000000 ) ,
        ]) ;

        $resources  = new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' , fields : [ 'logo' => false , 'photos' => true ] ) ] ) ;
        $properties = new MediaProperties( $this->model , $resources , $catalogues ) ;

        return new MediaPropertyDoctor
        (
            $properties ,
            $resources ,
            new MediaAttacher( $this->links , new MediaRecordsModel() , $properties , 'medias' ) ,
            $review ? new MediaPropertyReview( $this->links , 'models:medias' , $catalogues ) : null ,
            $expected ,
            $container
        ) ;
    }

    private function link( string $type , string $property , string $media = '1' , string $from = 'places/12' ) :void
    {
        $this->links->insert( [ Arango::DOC => [ '_from' => $from , '_to' => 'medias/' . $media , 'additionalType' => $type , 'property' => $property , 'position' => 0 ] ] ) ;
    }

    public function testSoundPropertiesTellNothing() :void
    {
        $this->link( 'shops' , 'logo' ) ;

        $this->assertSame( [] , $this->doctor( [ [ 'resource' => 'shops' , 'name' => 'logo' , 'catalogues' => [ 'posters' ] ] ] )->alerts() ) ;
    }

    /**
     * `init` makes only those of the instance : one the code shows, but nobody declares, is made by hand.
     */
    public function testAMissingPropertyIsToldWithWhatMakesIt() :void
    {
        $this->model->documents = [] ;

        $this->assertSame
        (
            [
                'The property of media "agents.photo" is missing : run init of the properties.' ,
                'The property of media "shops.logo" is missing : run init of the properties.' ,
                'The property of media "shops.photos" is missing : its type of resource shows it, make it.' ,
            ] ,
            $this->doctor
            ([
                [ 'resource' => 'agents' , 'name' => 'photo' , 'catalogues' => [ 'posters' ] ] ,
                [ 'resource' => 'shops'  , 'name' => 'logo'  , 'catalogues' => [ 'posters' ] ] ,
            ])->alerts()
        ) ;
    }

    public function testAPropertyThatNoLongerHoldsIsTold() :void
    {
        $this->model->documents[ 'shops.logo'   ][ 'max' ]        = 4 ;
        $this->model->documents[ 'shops.photos' ][ 'catalogues' ] = [ 'drafts' ] ;
        $this->model->documents[ 'tools.manual' ]                 = [ '_key' => 'tools.manual' , 'resource' => 'tools' , 'name' => 'manual' , 'catalogues' => [ 'posters' ] ] ;

        $this->assertSame
        (
            [
                'The property of media "shops.logo" : shape.' ,
                'The property of media "shops.photos" : archivedCatalogues.' ,
                'The property of media "tools.manual" : unknownResource.' ,
            ] ,
            $this->doctor()->alerts()
        ) ;
    }

    public function testAPropertyThatCannotBeReadIsToldAndCountsNothing() :void
    {
        $this->model->schema = null ;

        $this->model->documents[ 'shops.logo' ][ 'max' ] = 'many' ;

        $this->assertSame( [ 'The property of media "shops.logo" cannot be read : The "max" of the property "shops.logo" must be a number.' ] , $this->doctor()->alerts() ) ;
        $this->assertSame( [ 'shops.photos' ] , array_keys( $this->doctor()->measures() ?? [] ) ) ;
    }

    public function testTheLinksToAPropertyThatIsGoneAreTold() :void
    {
        $this->link( 'shops' , 'photos' ) ;
        $this->link( 'shops' , 'plan' , '1' ) ;
        $this->link( 'shops' , 'plan' , '2' ) ;

        $this->assertSame( [ '2 link(s) to the property of media "shops.plan", which is no longer there : destroy removes them.' ] , $this->doctor()->alerts() ) ;
    }

    /**
     * A rule made stricter refuses media on purpose : it is counted, and is no alert.
     */
    public function testAMediaAPropertyNoLongerTakesIsCountedAndIsNoAlert() :void
    {
        $this->links->medias = [ '1' => [ '_key' => '1' , 'catalogue' => 'posters' , 'nature' => 'hosted' , 'encodingFormat' => 'image/png' , 'contentSize' => 1000 , 'width' => 640 , 'height' => 480 ] ] ;

        $this->link( 'shops' , 'photos' ) ;

        $doctor = $this->doctor() ;

        $this->assertSame( [] , $doctor->alerts() ) ;
        $this->assertSame
        (
            [
                'shops.logo'   => [ 'mediaCount' => 0 , 'trashCount' => 0 , 'unadmittedCount' => 0 , 'unadmittedReasons' => [] ] ,
                'shops.photos' => [ 'mediaCount' => 1 , 'trashCount' => 0 , 'unadmittedCount' => 1 , 'unadmittedReasons' => [ 'minWidth' => 1 ] ] ,
            ] ,
            $doctor->measures()
        ) ;
    }

    /**
     * Three shops need a logo : one has it, one has it in the trash, one has none.
     */
    public function testTheResourcesWithoutTheMediaTheyNeedAreTold() :void
    {
        $this->model->documents[ 'shops.logo' ][ 'required' ] = true ;

        $this->links->medias = [ '1' => self::media( '1' ) , '2' => [ ...self::media( '2' ) , 'trashed' => '2026-01-02T10:00:00Z' ] ] ;

        $this->link( 'shops' , 'logo' ) ;
        $this->link( 'shops' , 'logo' , '2' , 'places/13' ) ;

        $doctor = $this->doctor( container : $this->container() ) ;

        $this->assertSame( [ 'The property of media "shops.logo" needs its media : 2 resource(s) without one, choose it.' ] , $doctor->alerts() ) ;
        $this->assertSame( 1 , $this->shops->counts , 'the photos need nothing : their resources are not counted' ) ;
    }

    /**
     * A media of a closed folder is shown by no resource.
     */
    public function testAMediaNoResourceShowsLeavesTheResourceWithoutOne() :void
    {
        $this->shops->ids = [ 'places/12' ] ;

        $this->model->documents[ 'shops.logo' ][ 'required' ] = true ;

        $this->links->medias = [ '1' => [ ...self::media( '1' ) , 'closedIn' => '77' ] ] ;

        $this->link( 'shops' , 'logo' ) ;

        $this->assertCount( 1 , $this->doctor( container : $this->container() )->alerts() ) ;
    }

    public function testResourcesThatAllHoldTheirMediaTellNothing() :void
    {
        $this->shops->ids = [ 'places/12' , 'places/13' ] ;

        $this->model->documents[ 'shops.photos' ][ 'required' ] = true ;

        $this->links->medias = [ '1' => self::media( '1' ) , '2' => self::media( '2' ) ] ;

        $this->link( 'shops' , 'photos' ) ;
        $this->link( 'shops' , 'photos' , '2' ) ;
        $this->link( 'shops' , 'photos' , '1' , 'places/13' ) ;

        $this->assertSame( [] , $this->doctor( container : $this->container() )->alerts() ) ;
    }

    /**
     * A property turned off takes no media : nobody could answer the alert.
     */
    public function testAPropertyTurnedOffIsNotAsked() :void
    {
        $this->model->documents[ 'shops.logo' ][ 'required' ] = true  ;
        $this->model->documents[ 'shops.logo' ][ 'active'   ] = false ;

        $this->assertSame( [] , $this->doctor( container : $this->container() )->alerts() ) ;
        $this->assertSame( 0 , $this->shops->counts ) ;
    }

    /**
     * @param array<string, mixed>|null $services The container ; null for none.
     */
    #[DataProvider( 'provideNothingTells' )]
    public function testWhatCannotCountTellsNothing( bool $review , ?array $services ) :void
    {
        $this->model->documents[ 'shops.logo' ][ 'required' ] = true ;

        $this->assertSame( [] , $this->doctor( review : $review , container : $services === null ? null : new Container( $services ) )->alerts() ) ;
    }

    /**
     * @return array<string, array{bool, array<string, mixed>|null}>
     */
    public static function provideNothingTells() :array
    {
        return
        [
            'no review'                => [ false , [ 'models:shops' => new MediaCountedModel( [ 'places/12' ] ) ] ] ,
            'no container'             => [ true  , null ] ,
            'no model'                 => [ true  , [] ] ,
            'a model that counts none' => [ true  , [ 'models:shops' => new stdClass() ] ] ,
        ] ;
    }

    /**
     * The type of a property is gone : that is what is told.
     */
    public function testAPropertyWhoseTypeIsGoneIsNotAsked() :void
    {
        $this->model->documents[ 'tools.manual' ] = [ '_key' => 'tools.manual' , 'resource' => 'tools' , 'name' => 'manual' , 'catalogues' => [ 'posters' ] , 'required' => true ] ;

        $this->assertSame( [ 'The property of media "tools.manual" : unknownResource.' ] , $this->doctor( container : $this->container() )->alerts() ) ;
    }

    public function testWithoutTheReviewNothingIsCounted() :void
    {
        $this->assertNull( $this->doctor( review : false )->measures() ) ;
    }

    public function testAPropertyOfTheInstanceThatCannotBeReadIsAMistakeOfItsDeclaration() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->doctor( [ [ 'name' => 'logo' ] ] )->alerts() ;
    }
}
