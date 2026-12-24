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

    // ---- helpers -----------------------------------------------------------

    /**
     * Calls `beforeModelCall()` of a controller.
     *
     * @param array<string,mixed> $init
     */
    private function before( ShopsMediaController $controller , array &$init ) :void
    {
        new ReflectionMethod( ShopsMediaController::class , 'beforeModelCall' )->invokeArgs( $controller , [ $this->request() , &$init ] ) ;
    }

    /**
     * The controller of the shops — built without the application, as the other tests of controllers —, granting the
     * given catalogues to `u42` on an object.
     *
     * @param list<string> $granted
     * @param array<mixed> $fields
     */
    private function controller
    (
        array   $granted     = [] ,
        string  $object      = '/medias' ,
        ?string $catalogues  = Catalogues::class ,
        string  $mediaObject = '/medias' ,
        array   $fields      = [ 'cover' , 'photos' ] ,
        ?string $publicUrl   = null
    )
    :ShopsMediaController
    {
        $controller = new ReflectionClass( ShopsMediaController::class )->newInstanceWithoutConstructor() ;

        new ReflectionMethod( ShopsMediaController::class , 'initializeMediaRelations' )->invoke( $controller , $this->container ,
        [
            MediaRelation::CATALOGUES => $catalogues  ,
            MediaRelation::FIELDS     => $fields      ,
            MediaRelation::OBJECT     => $mediaObject ,
            MediaRelation::PUBLIC_URL => $publicUrl   ,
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
