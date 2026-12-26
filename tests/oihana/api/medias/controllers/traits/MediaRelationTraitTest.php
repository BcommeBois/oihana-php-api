<?php

namespace tests\oihana\api\medias\controllers\traits ;

use InvalidArgumentException ;
use ReflectionClass ;
use ReflectionMethod ;
use ReflectionProperty ;
use stdClass ;

use DI\Container ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\controllers\traits\MediaRelationTrait ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\enums\Arango ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\RequestAttribute ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Log\LoggerInterface ;
use Psr\Log\NullLogger ;

use Slim\Psr7\Factory\ServerRequestFactory ;

/**
 * The media a resource shows in its records : the catalogues the caller reads — on the object of the media library,
 * not on the object of the resource —, bound before the query ; the copies of the media given after it.
 *
 * @package tests\oihana\api\medias\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( MediaRelationTrait::class )]
final class MediaRelationTraitTest extends TestCase
{
    private Container $container ;

    protected function setUp() :void
    {
        $this->container = new Container() ;
        $this->container->set( LoggerInterface::class , new NullLogger() ) ;
        $this->container->set( Catalogues::class , new Catalogues
        ([
            new Catalogue( 'photos'  , 'Photos'  , [ 'image/*' ] , 1024 , maxPixels : 1000 , sizes : [ new MediaSize( 'thumb' , 160 , 160 ) ] ) ,
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ,
            new Catalogue( 'secrets' , 'Secrets' , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ,
        ])) ;
    }

    public function testTheCataloguesAreReadOnTheObjectOfTheMediaLibrary() :void
    {
        $controller = $this->controller( [ 'catalogue.photos' , 'catalogue.posters' ] ) ;

        $this->assertSame( [ 'photos' , 'posters' ] , $controller->mediaRelationCatalogues( $this->request() ) ) ;
    }

    public function testACatalogueGivenOnTheObjectOfTheResourceIsNotRead() :void
    {
        $controller = $this->controller( [ 'catalogue.photos' ] , object : '/shops' ) ;

        $this->assertSame( [] , $controller->mediaRelationCatalogues( $this->request() ) ) ;
    }

    public function testNobodyReadsNoCatalogue() :void
    {
        $controller = $this->controller( [ 'catalogue.photos' ] ) ;

        $this->assertSame( [] , $controller->mediaRelationCatalogues( null ) ) ;
        $this->assertSame( [] , $controller->mediaRelationCatalogues( $this->request( null ) ) ) ;
    }

    public function testTheCataloguesAreBoundBeforeTheQuery() :void
    {
        $init = [ Arango::BINDS => [ 'other' => 1 ] ] ;

        $this->before( $this->controller( [ 'catalogue.posters' ] ) , $init ) ;

        $this->assertSame( [ 'other' => 1 , MediaRelation::BIND => [ 'posters' ] ] , $init[ Arango::BINDS ] ) ;
    }

    public function testABindAlreadyThereIsKept() :void
    {
        $init = [ Arango::BINDS => [ MediaRelation::BIND => [ 'secrets' ] ] ] ;

        $this->before( $this->controller( [ 'catalogue.posters' ] ) , $init ) ;

        $this->assertSame( [ MediaRelation::BIND => [ 'secrets' ] ] , $init[ Arango::BINDS ] ) ;
    }

    /**
     * A visitor reads no catalogue : only those the controller opens.
     */
    public function testAnOpenCatalogueIsReadByEverybody() :void
    {
        $visitor = [] ;
        $account = [] ;

        $this->before( $this->controller( [ 'catalogue.photos' , 'catalogue.posters' ] , open : [ 'posters' ] ) , $visitor , null ) ;
        $this->before( $this->controller( [ 'catalogue.photos' , 'catalogue.posters' ] , open : [ 'posters' ] ) , $account ) ;

        $this->assertSame( [ 'posters' ]            , $visitor[ Arango::BINDS ][ MediaRelation::BIND ] ) ;
        $this->assertSame( [ 'photos' , 'posters' ] , $account[ Arango::BINDS ][ MediaRelation::BIND ] , 'each once' ) ;
    }

    /**
     * The records are open, not the media library : the media are chosen among the catalogues the caller reads.
     */
    public function testAnOpenCatalogueGivesNoRightOnTheMediaLibrary() :void
    {
        $controller = $this->controller( [ 'catalogue.photos' ] , open : [ 'posters' ] ) ;

        $this->assertSame( [ 'photos' ] , $controller->mediaRelationCatalogues( $this->request() ) ) ;
        $this->assertSame( []           , $controller->mediaRelationCatalogues( $this->request( null ) ) ) ;
    }

    /**
     * What is not public in an open catalogue is told to nobody, not even by its name ; the other catalogues are as before.
     */
    public function testOnlyThePublicMediaOfAnOpenCatalogueAreShown() :void
    {
        $this->container->set( Catalogues::class , new Catalogues
        ([
            new Catalogue( 'photos'  , 'Photos'  , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ,
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1024 , public : true , maxPixels : 1000 ) ,
            new Catalogue( 'secrets' , 'Secrets' , [ 'image/*' ] , 1024 , maxPixels : 1000 ) ,
        ])) ;

        $media = static fn( string $key , string $catalogue , ?string $published , ?string $expires = null ) :stdClass =>
            (object) [ ...(array) self::image( $catalogue ) , '_key' => $key , 'datePublished' => $published , 'expires' => $expires ] ;

        $day  = '2026-01-02T10:00:00Z' ;
        $shop = (object)
        [
            '_key'   => '12' ,
            'cover'  => $media( '1' , 'posters' , null ) ,
            'logo'   => $media( '2' , 'posters' , $day ) ,
            'plan'   => (array) $media( '3' , 'secrets' , $day ) ,
            'badge'  => (array) $media( '4' , 'posters' , $day , '2026-02-01T00:00:00Z' ) ,
            'photos' => [ $media( '5' , 'posters' , null ) , $media( '6' , 'photos' , null ) , (array) $media( '7' , 'posters' , $day ) ] ,
            'empty'  => null ,
        ] ;

        $this->after
        (
            $this->controller
            (
                fields    : [ 'cover' , 'logo' , 'plan' , 'photos' , 'empty' ] ,
                publicUrl : 'https://api.example.org/files' ,
                short     : [ 'badge' ] ,
                open      : [ 'posters' , 'secrets' , 'gone' ]
            ) ,
            [ $shop ]
        ) ;

        $this->assertNull( $shop->cover , 'it is not published' ) ;
        $this->assertNull( $shop->plan  , 'its catalogue is not public' ) ;
        $this->assertNull( $shop->badge , 'its rights have ended' ) ;
        $this->assertNull( $shop->empty ) ;
        $this->assertSame( 'https://api.example.org/files/2' , $shop->logo->contentUrl ) ;
        $this->assertSame( [ 0 , 1 ]     , array_keys( $shop->photos ) , 'a list stays a list' ) ;
        $this->assertSame( [ '6' , '7' ] , array_map( static fn( array|object $photo ) :mixed => ( (array) $photo )[ '_key' ] , $shop->photos ) ) ;
    }

    public function testWithoutAnOpenCatalogueAMediaThatIsNotPublicIsShown() :void
    {
        $shop = (object) [ '_key' => '12' , 'cover' => self::image( 'posters' ) ] ;

        $this->after( $this->controller() , [ $shop ] ) ;

        $this->assertIsObject( $shop->cover ) ;
    }

    #[DataProvider( 'provideWrongOpen' )]
    public function testTheOpenCataloguesAreAListOfKeys( mixed $open ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->controller( open : $open ) ;
    }

    /**
     * @return array<string,array{0:mixed}>
     */
    public static function provideWrongOpen() :array
    {
        return
        [
            'a text'       => [ 'posters' ] ,
            'a number'     => [ [ 'posters' , 12 ] ] ,
            'an empty key' => [ [ '' ] ] ,
        ] ;
    }

    public function testTheMediaOfTheRecordsGetTheirCopies() :void
    {
        $shop = (object) [ '_key' => '12' , 'cover' => self::image() , 'photos' => [ self::image() , self::image( 'posters' ) ] , 'logo' => self::image() ] ;
        $list = [ $shop , (object) [ '_key' => '13' , 'cover' => null , 'photos' => [] ] ] ;
        $init = [] ;

        $after = new ReflectionMethod( ShopsMediaController::class , 'afterModelCall' ) ;
        $after->invokeArgs( $this->controller() , [ $this->request() , &$init , &$list ] ) ;

        $this->assertCount( 1 , (array) ( $shop->cover->thumbnail ?? [] ) ) ;
        $this->assertCount( 1 , (array) ( $shop->photos[ 0 ]->thumbnail ?? [] ) ) ;
        $this->assertObjectNotHasProperty( 'thumbnail' , $shop->photos[ 1 ] ) ;
        $this->assertObjectNotHasProperty( 'thumbnail' , $shop->logo ) ;
    }

    public function testTheMediaGivenAsArraysGetTheirCopies() :void
    {
        $shop = (object) [ '_key' => '12' , 'cover' => (array) self::image() , 'photos' => [ (array) self::image() , (array) self::image( 'posters' ) ] ] ;
        $init = [] ;

        $after = new ReflectionMethod( ShopsMediaController::class , 'afterModelCall' ) ;
        $after->invokeArgs( $this->controller() , [ $this->request() , &$init , &$shop ] ) ;

        $this->assertCount( 1 , $shop->cover[ 'thumbnail' ] ?? [] ) ;
        $this->assertCount( 1 , $shop->photos[ 0 ][ 'thumbnail' ] ?? [] ) ;
        $this->assertArrayNotHasKey( 'thumbnail' , $shop->photos[ 1 ] ) ;
    }

    public function testTheMediaOfAResourceOfItsClassGetTheirCopies() :void
    {
        $shop = new Shop( [ '_key' => '12' , 'cover' => (array) self::image() , 'photos' => [ (array) self::image() , (array) self::image( 'posters' ) ] ] ) ;
        $bare = new Shop( [ '_key' => '13' , 'cover' => null ] ) ;
        $list = [ $shop , $bare ] ;
        $init = [] ;

        $after = new ReflectionMethod( ShopsMediaController::class , 'afterModelCall' ) ;
        $after->invokeArgs( $this->controller() , [ $this->request() , &$init , &$list ] ) ;

        $this->assertCount( 1 , $shop->cover[ 'thumbnail' ] ?? [] ) ;
        $this->assertCount( 1 , $shop->photos[ 0 ][ 'thumbnail' ] ?? [] ) ;
        $this->assertArrayNotHasKey( 'thumbnail' , $shop->photos[ 1 ] ?? [] ) ;
        $this->assertSame( [ '_key' => '13' , 'cover' => null ] , array_intersect_key( get_object_vars( $bare ) , [ '_key' => 0 , 'cover' => 0 , 'photos' => 0 ] ) , 'a field that is not read stays out' ) ;
    }

    public function testTheEndOfTheRightsDecidesAndIsNotShown() :void
    {
        $this->container->set( Catalogues::class , new Catalogues
        ([
            new Catalogue( 'photos' , 'Photos' , [ 'image/*' ] , 1024 , public : true , maxPixels : 1000 , sizes : [ new MediaSize( 'thumb' , 160 , 160 ) ] ) ,
        ])) ;

        $image = static fn( string $expires ) :stdClass => (object) [ ...(array) self::image() , '_key' => '42' , 'datePublished' => '2026-01-02T10:00:00Z' , 'expires' => $expires ] ;
        $shop  = (object) [ '_key' => '12' , 'cover' => $image( '2099-01-01T00:00:00Z' ) , 'photos' => [ $image( '2020-01-01T00:00:00Z' ) , (array) $image( '2099-01-01T00:00:00Z' ) ] ] ;
        $alone = (object) [ '_key' => '13' , 'cover' => (array) $image( '2020-01-01T00:00:00Z' ) ] ;
        $list  = [ $shop , $alone ] ;
        $init  = [] ;

        $after = new ReflectionMethod( ShopsMediaController::class , 'afterModelCall' ) ;
        $after->invokeArgs( $this->controller( publicUrl : 'https://api.example.org/files' ) , [ $this->request() , &$init , &$list ] ) ;

        $address = static fn( array|object $media ) :string => (string) json_encode( ( (array) $media )[ 'thumbnail' ] ?? null , JSON_UNESCAPED_SLASHES ) ;

        $this->assertStringContainsString( '/files/42?size=thumb'          , $address( $shop->cover       ) ) ;
        $this->assertStringContainsString( '/medias/42/content?size=thumb' , $address( $shop->photos[ 0 ] ) , 'its rights have ended' ) ;
        $this->assertStringContainsString( '/files/42?size=thumb'          , $address( $shop->photos[ 1 ] ) ) ;
        $this->assertStringContainsString( '/medias/42/content?size=thumb' , $address( $alone->cover      ) , 'its rights have ended' ) ;

        foreach ( [ $shop->cover , ...$shop->photos , $alone->cover ] as $media )
        {
            $this->assertArrayNotHasKey( 'expires' , (array) $media ) ;
        }
    }

    public function testARecordWithoutTheFieldIsLeftAsItIs() :void
    {
        $shop = (object) [ '_key' => '12' ] ;
        $init = [] ;

        $after = new ReflectionMethod( ShopsMediaController::class , 'afterModelCall' ) ;
        $after->invokeArgs( $this->controller() , [ $this->request() , &$init , &$shop ] ) ;

        $this->assertEquals( (object) [ '_key' => '12' ] , $shop ) ;
    }

    public function testTheMediaOfARecordHeldByAnotherGetTheirCopies() :void
    {
        $image = static fn() :stdClass => (object) [ ...(array) self::image() , 'companions' => [ [ 'name' => 'a' ] ] , 'expires' => '2099-01-01T00:00:00Z' ] ;

        $object = (object) [ '_key' => '1' , 'category' => (object) [ 'name' => 'Tea' , 'icon' => $image() ] ] ;
        $array  = (object) [ '_key' => '2' , 'category' => [ 'name' => 'Tea' , 'icon' => (array) $image() ] ] ;
        $list   = (object) [ '_key' => '3' , 'category' => [ (object) [ 'icon' => $image() ] , [ 'icon' => (array) $image() ] , [ 'icon' => null ] , [ 'name' => 'bare' ] ] ] ;
        $deep   = (object) [ '_key' => '4' , 'report' => [ 'moods' => [ [ 'icon' => [ (array) $image() , (array) $image() ] ] ] ] ] ;

        $this->after( $this->controller( fields : [ 'category.icon' , 'report.moods.icon' ] ) , [ $object , $array , $list , $deep ] ) ;

        $medias =
        [
            $object->category->icon ,
            $array->category[ 'icon' ] ,
            $list->category[ 0 ]->icon ,
            $list->category[ 1 ][ 'icon' ] ,
            ...$deep->report[ 'moods' ][ 0 ][ 'icon' ] ,
        ] ;

        $this->assertCount( 6 , $medias ) ;

        foreach ( $medias as $index => $media )
        {
            $media = (array) $media ;

            $this->assertCount( 1 , (array) ( $media[ 'thumbnail' ] ?? [] ) , "media $index" ) ;
            $this->assertSame( 640 , $media[ 'width' ] ?? null , "media $index is whole" ) ;
            $this->assertArrayNotHasKey( 'companions' , $media ) ;
            $this->assertArrayNotHasKey( 'expires'    , $media ) ;
        }

        $this->assertSame( 'Tea' , $object->category->name ) ;
        $this->assertSame( [ 'icon' => null   ] , $list->category[ 2 ] ) ;
        $this->assertSame( [ 'name' => 'bare' ] , $list->category[ 3 ] ) ;
    }

    public function testThePathOfAFieldThatHoldsNoRecordIsLeftAsItIs() :void
    {
        $record = static fn() :stdClass => (object) [ '_key' => '1' , 'category' => 'tea' , 'report' => null , 'tags' => [] ] ;
        $given  = $record() ;

        $this->after( $this->controller( fields : [ 'category.icon' , 'report.mood.icon' , 'tags.icon' , 'other.icon' ] ) , [ $given ] ) ;

        $this->assertEquals( $record() , $given ) ;
    }

    public function testAFieldMayShowItsMediaInTheirShortForm() :void
    {
        $shop = (object)
        [
            '_key'     => '12' ,
            'cover'    => self::image() ,
            'category' => [ [ 'name' => 'Tea' , 'icon' => [ ...(array) self::image() , '_key' => '42' ] ] ] ,
        ] ;

        $this->after( $this->controller( fields : [ 'cover' ] , short : [ 'category.icon' ] ) , [ $shop ] ) ;

        $icon = $shop->category[ 0 ][ 'icon' ] ;

        $this->assertEqualsCanonicalizing( [ '_key' , 'contentUrl' , 'encodingFormat' , 'thumbnail' ] , array_keys( $icon ) ) ;
        $this->assertCount( 1 , $icon[ 'thumbnail' ] ) ;
        $this->assertSame( 'Tea' , $shop->category[ 0 ][ 'name' ] ) ;
        $this->assertSame( 640 , $shop->cover->width , 'the other field stays whole' ) ;
    }

    /**
     * Read twice, a media would have lost the end of its rights the second time, and would look public.
     *
     * @param list<string> $fields
     * @param list<string> $short
     */
    #[DataProvider( 'provideTwice' )]
    public function testAFieldNamedTwiceIsPresentedOnce( array $fields , array $short , bool $whole ) :void
    {
        $this->container->set( Catalogues::class , new Catalogues
        ([
            new Catalogue( 'photos' , 'Photos' , [ 'image/*' ] , 1024 , public : true , maxPixels : 1000 , sizes : [ new MediaSize( 'thumb' , 160 , 160 ) ] ) ,
        ])) ;

        $shop = (object) [ '_key' => '12' , 'cover' => (object) [ ...(array) self::image() , '_key' => '42' , 'datePublished' => '2020-01-01T00:00:00Z' , 'expires' => '2020-06-01T00:00:00Z' ] ] ;

        $this->after( $this->controller( fields : $fields , short : $short , publicUrl : 'https://api.example.org/files' ) , [ $shop ] ) ;

        $this->assertStringContainsString( '/medias/42/content?size=thumb' , (string) json_encode( $shop->cover->thumbnail , JSON_UNESCAPED_SLASHES ) , 'its rights have ended' ) ;
        $this->assertSame( $whole , isset( $shop->cover->width ) ) ;
    }

    /**
     * @return array<string,array{0:list<string>,1:list<string>,2:bool}>
     */
    public static function provideTwice() :array
    {
        return
        [
            'whole' => [ [ 'cover' , 'cover' ] , []                    , true  ] ,
            'short' => [ []                    , [ 'cover' , 'cover' ] , false ] ,
            'both'  => [ [ 'cover' ]           , [ 'cover' ]           , false ] ,
        ] ;
    }

    public function testTheRegisterOfTheCataloguesIsRequired() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->controller( catalogues : null ) ;
    }

    public function testTheObjectOfTheMediaLibraryIsRequired() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->controller( mediaObject : '' ) ;
    }

    public function testTheFieldsAreAListOfNames() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->controller( fields : [ 'cover' , 12 ] ) ;
    }

    public function testTheFieldsAreAList() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->controller( fields : 'cover' ) ;
    }

    #[DataProvider( 'provideWrongPaths' )]
    public function testAPathWithAMissingNameIsRefused( mixed $path ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->controller( fields : [ $path ] ) ;
    }

    #[DataProvider( 'provideWrongPaths' )]
    public function testAPathOfTheShortFormWithAMissingNameIsRefused( mixed $path ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->controller( short : [ $path ] ) ;
    }

    /**
     * @return array<string,array{0:mixed}>
     */
    public static function provideWrongPaths() :array
    {
        return
        [
            'empty'          => [ ''               ] ,
            'no first name'  => [ '.icon'          ] ,
            'no last name'   => [ 'category.'      ] ,
            'no middle name' => [ 'category..icon' ] ,
            'not a text'     => [ 12               ] ,
        ] ;
    }

    // ---- helpers -----------------------------------------------------------

    /**
     * Calls `afterModelCall()` of a controller.
     *
     * @param list<object> $result
     */
    private function after( ShopsMediaController $controller , array $result ) :void
    {
        $init = [] ;

        new ReflectionMethod( ShopsMediaController::class , 'afterModelCall' )->invokeArgs( $controller , [ $this->request() , &$init , &$result ] ) ;
    }

    /**
     * Calls `beforeModelCall()` of a controller.
     *
     * @param array<string,mixed> $init
     */
    private function before( ShopsMediaController $controller , array &$init , ?string $userId = 'u42' ) :void
    {
        new ReflectionMethod( ShopsMediaController::class , 'beforeModelCall' )->invokeArgs( $controller , [ $this->request( $userId ) , &$init ] ) ;
    }

    /**
     * The controller of the shops — built without the application, as the other tests of controllers —, granting the
     * given catalogues to `u42` on an object.
     *
     * @param list<string> $granted
     * @param mixed        $fields
     * @param array<mixed> $short
     */
    private function controller
    (
        array   $granted     = [] ,
        string  $object      = '/medias' ,
        ?string $catalogues  = Catalogues::class ,
        string  $mediaObject = '/medias' ,
        mixed   $fields      = [ 'cover' , 'photos' ] ,
        ?string $publicUrl   = null ,
        array   $short       = [] ,
        mixed   $open        = []
    )
    :ShopsMediaController
    {
        $controller = new ReflectionClass( ShopsMediaController::class )->newInstanceWithoutConstructor() ;

        new ReflectionMethod( ShopsMediaController::class , 'initializeMediaRelations' )->invoke( $controller , $this->container ,
        [
            MediaRelation::CATALOGUES => $catalogues  ,
            MediaRelation::FIELDS     => $fields      ,
            MediaRelation::OBJECT     => $mediaObject ,
            MediaRelation::OPEN       => $open        ,
            MediaRelation::PUBLIC_URL => $publicUrl   ,
            MediaRelation::SHORT      => $short       ,
        ]) ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;
        $enforcer->method( 'has' )->willReturnCallback
        (
            fn( string $userId , string $on , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $on === $object && $prefix === CapabilityAction::PARAM && in_array( $capability , $granted , true )
        ) ;

        new ReflectionProperty( ShopsMediaController::class , 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;

        return $controller ;
    }

    private static function image( string $catalogue = 'photos' ) :stdClass
    {
        return (object)
        [
            'contentUrl'     => 'https://api.example.org/medias/42/content' ,
            'catalogue'      => $catalogue ,
            'nature'         => 'hosted' ,
            'encodingFormat' => 'image/jpeg' ,
            'width'          => 640 ,
            'height'         => 480 ,
        ] ;
    }

    private function request( ?string $userId = 'u42' ) :Request
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/shops' ) ;

        return $userId === null ? $request : $request->withAttribute( RequestAttribute::USER_ID , $userId ) ;
    }
}
