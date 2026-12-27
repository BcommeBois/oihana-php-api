<?php

namespace tests\oihana\api\medias\controllers ;

use Generator ;
use ReflectionClass ;
use ReflectionMethod ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediaPropertiesController ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaPropertyReview ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\arango\enums\Arango ;
use oihana\enums\http\RequestAttribute ;
use oihana\models\interfaces\DocumentsModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\StreamModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;
use tests\oihana\api\medias\controllers\traits\MediaRefusalAssertionTrait ;

/**
 * Tests of {@see MediaPropertiesController} : make a property, change it, remove it ; read it with its `issues`, whether its type shows it, and what
 * it holds.
 *
 * The type of the test is `shops` ; its catalogue `posters` takes every image, 2 MiB at most. The property
 * `shops.photos` is there.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaPropertiesController::class )]
final class MediaPropertiesControllerTest extends TestCase
{
    use MediaAccountsStubTrait ,
        MediaRefusalAssertionTrait ;

    private MediaPropertiesModel $documents ;

    private MediaLinksModel $links ;

    private MediaProperties $properties ;

    protected function setUp() :void
    {
        $this->documents  = new MediaPropertiesModel() ;
        $this->links      = new MediaLinksModel() ;
        $this->properties = new MediaProperties
        (
            $this->documents ,
            new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) ,
            new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 2097152 , maxPixels : 1000000 ) ] )
        ) ;

        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'max' => 12 , 'catalogues' => [ 'posters' ] ] ) ;
    }

    /**
     * Asks a method of the controller, and returns its response.
     *
     * @param array<string, mixed>|null $body The body of the request.
     */
    private function ask( string $method , ?array $body = null , ?string $key = null ) :Response
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/medias/properties' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $args     = $key === null ? [] : [ 'id' => $key ] ;
        $response = $this->controller()->{ $method }( $request , new SlimResponse() , $args ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * The review of the controller ; null when it has none.
     */
    private ?MediaPropertyReview $review = null ;

    private function controller() :MediaPropertiesController
    {
        $reflection = new ReflectionClass( MediaPropertiesController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $model = $this->createStub( DocumentsModel::class ) ;

        $model->method( 'delete' )->willReturnCallback( fn( array $init = [] ) :mixed => $this->documents->delete( $init ) ) ;
        $model->method( 'get'    )->willReturnCallback( fn( array $init = [] ) :mixed => $this->documents->get( $init ) ) ;

        $reflection->getProperty( 'attacher'   )->setValue( $controller , new MediaAttacher( $this->links , $this->createStub( GetModel::class ) , $this->properties , 'medias' ) ) ;
        $reflection->getProperty( 'baseUrl'    )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'model'      )->setValue( $controller , $model ) ;
        $reflection->getProperty( 'properties' )->setValue( $controller , $this->properties ) ;
        $reflection->getProperty( 'review'     )->setValue( $controller , $this->review ) ;

        return $this->withAccounts( $controller ) ;
    }

    public function testMakesAProperty() :void
    {
        $response = $this->ask( 'post' , [ 'resource' => 'shops' , 'name' => 'logo' , 'catalogues' => [ 'posters' ] , 'mimeTypes' => [ 'image/webp' ] ] ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertSame( self::USER , $this->documents->documents[ 'shops.logo' ][ 'author' ] ?? null , 'the user, by its key' ) ;
        $this->assertSame( [ 'image/webp' ] , $this->documents->documents[ 'shops.logo' ][ 'mimeTypes' ] ?? null ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;

        $this->assertSame( [] , $json[ 'result' ][ 'issues' ] ?? null , 'read with its issues : none' ) ;
    }

    public function testATypeNeverHasTwoPropertiesOfOneName() :void
    {
        $this->assertRefused( 409 , 'exists' , $this->ask( 'post' , [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' ] ] ) ) ;
    }

    public function testAPropertyThatCannotBeReadOrAsksTooMuchIsRefused() :void
    {
        $this->assertSame( 422 , $this->ask( 'post' , [] )->getStatusCode() , 'nothing' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , [ 'resource' => 'shops' , 'name' => 'logo' ] )->getStatusCode() , 'no catalogue' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , [ 'resource' => 'customers' , 'name' => 'logo' , 'catalogues' => [ 'posters' ] ] )->getStatusCode() , 'an undeclared type' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , [ 'resource' => 'shops' , 'name' => 'logo' , 'catalogues' => [ 'posters' ] , 'mimeTypes' => [ 'application/pdf' ] ] )->getStatusCode() , 'a type its catalogue does not take' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , [ 'resource' => 'shops' , 'name' => 'logo' , 'catalogues' => [ 'posters' ] , 'author' => 'u7' ] )->getStatusCode() , 'a field it does not take' ) ;
        $this->assertArrayNotHasKey( 'shops.logo' , $this->documents->documents ) ;
    }

    public function testChangesAProperty() :void
    {
        $this->assertSame( 200 , $this->ask( 'patch' , [ 'max' => 20 , 'minWidth' => 800 ] , 'shops.photos' )->getStatusCode() ) ;
        $this->assertSame( 20  , $this->documents->documents[ 'shops.photos' ][ 'max' ] ) ;
        $this->assertSame( 800 , $this->documents->documents[ 'shops.photos' ][ 'minWidth' ] ) ;
    }

    public function testAChangeOfTheNameOrBeyondTheCatalogueIsRefused() :void
    {
        $this->assertSame( 422 , $this->ask( 'patch' , [ 'name' => 'gallery' ] , 'shops.photos' )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , [ 'maxBytes' => 4194304 ] , 'shops.photos' )->getStatusCode() ) ;
        $this->assertSame( 12 , $this->documents->documents[ 'shops.photos' ][ 'max' ] ) ;
    }

    public function testAPropertyThatIsNotThereIsNotFound() :void
    {
        $this->assertSame( 404 , $this->ask( 'patch'  , [ 'max' => 2 ] , 'shops.logo' )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'delete' , null , 'shops.logo' )->getStatusCode() ) ;
    }

    public function testRemovesAProperty() :void
    {
        $this->assertSame( 204 , $this->ask( 'delete' , null , 'shops.photos' )->getStatusCode() ) ;
        $this->assertSame( [] , $this->documents->documents ) ;
    }

    public function testAPropertyThatHoldsMediaIsKept() :void
    {
        $this->links->edges[ '7000' ] = [ '_key' => '7000' , '_from' => 'places/12' , '_to' => 'medias/1' , 'additionalType' => 'shops' , 'property' => 'photos' , 'position' => 0 , 'origin' => 'manual' ] ;

        $this->assertRefused( 409 , 'holdsMedia' , $this->ask( 'delete' , null , 'shops.photos' ) ) ;
        $this->assertArrayHasKey( 'shops.photos' , $this->documents->documents ) ;

        $this->links->edges = [] ;

        $this->assertSame( 204 , $this->ask( 'delete' , null , 'shops.photos' )->getStatusCode() ) ;
    }

    public function testEveryPropertyReadCarriesItsIssues() :void
    {
        $this->properties = new MediaProperties
        (
            $this->documents ,
            new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) ,
            new Catalogues
            ([
                new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 2097152 , maxPixels : 1000000 ) ,
                new Catalogue( 'drafts'  , 'Drafts'  , [ 'image/*' ] , 2097152 , maxPixels : 1000000 , active : false ) ,
            ])
        ) ;

        $result =
        [
            (object) [ '_key' => 'shops.photos' , 'catalogues' => [ 'posters' ] ] ,
            (object) [ '_key' => 'shops.logo'   , 'catalogues' => [ 'drafts' ] ] ,
            [ '_key' => 'shops.sheet' , 'catalogues' => [ 'sheets' ] ] ,
            (object) [ '_key' => 'shops.cover' ] ,
        ] ;
        $init  = [] ;
        $count = 4 ;

        $after = new ReflectionMethod( MediaPropertiesController::class , 'afterModelCall' ) ;

        $after->invokeArgs( $this->controller() , [ null , &$init , &$result ] ) ;
        $after->invokeArgs( $this->controller() , [ null , &$init , &$count ] ) ;

        $this->assertIsObject( $result[ 0 ] ) ;
        $this->assertIsObject( $result[ 1 ] ) ;
        $this->assertIsArray( $result[ 2 ] ) ;
        $this->assertIsObject( $result[ 3 ] ) ;
        $this->assertSame( [] , $result[ 0 ]->issues ) ;
        $this->assertSame( [ 'archivedCatalogues' ] , $result[ 1 ]->issues ) ;
        $this->assertSame( [ 'unknownCatalogue' ] , $result[ 2 ][ 'issues' ] ) ;
        $this->assertObjectNotHasProperty( 'issues' , $result[ 3 ] , 'read without its catalogues : left as it is' ) ;
        $this->assertSame( 4 , $count ) ;
    }

    public function testEveryPropertyReadTellsWhetherItsTypeShowsIt() :void
    {
        $this->properties = new MediaProperties
        (
            $this->documents ,
            new MediaResources
            ([
                new MediaResource( 'shops'  , 'places' , 'models:shops'  , '/shops' , fields : [ 'logo' => false ] ) ,
                new MediaResource( 'visits' , 'events' , 'models:visits' , '/visits' ) ,
            ]) ,
            new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 2097152 , maxPixels : 1000000 ) ] )
        ) ;

        $property = static fn( string $resource , string $name , int $max = 1 ) :object => (object) [ 'resource' => $resource , 'name' => $name , 'max' => $max , 'catalogues' => [ 'posters' ] ] ;

        $init   = [] ;
        $result = [ $property( 'shops' , 'logo' ) , $property( 'shops' , 'photos' , 12 ) , $property( 'visits' , 'photos' ) , $property( 'customers' , 'logo' ) , $property( 'shops' , 'logo' , 3 ) ] ;

        new ReflectionMethod( MediaPropertiesController::class , 'afterModelCall' )->invokeArgs( $this->controller() , [ null , &$init , &$result ] ) ;

        $this->assertSame( [ true , false , null , false , true ] , array_map( static fn( object $read ) :mixed => $read->declared ?? null , $result ) ) ;
        $this->assertSame( [ [] , [] , [] , [ 'unknownResource' ] , [ 'shape' ] ] , array_map( static fn( object $read ) :mixed => $read->issues ?? null , $result ) ) ;
        $this->assertObjectNotHasProperty( 'mediaCount' , $result[ 0 ] , 'no review : no count' ) ;
    }

    public function testEveryPropertyReadTellsWhatItHolds() :void
    {
        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'logo' , 'catalogues' => [ 'posters' ] ] ) ;

        $this->links->medias = [ '1' => [ '_key' => '1' , 'catalogue' => 'posters' , 'nature' => 'hosted' , 'encodingFormat' => 'image/png' , 'contentSize' => 5000 , 'width' => 640 , 'height' => 480 ] ] ;
        $this->links->edges  =
        [
            '7000' => [ '_key' => '7000' , '_from' => 'places/12' , '_to' => 'medias/1' , 'additionalType' => 'shops' , 'property' => 'photos' , 'position' => 0 ] ,
            '7001' => [ '_key' => '7001' , '_from' => 'places/14' , '_to' => 'medias/1' , 'additionalType' => 'shops' , 'property' => 'photos' , 'position' => 0 ] ,
        ] ;

        $this->review = new MediaPropertyReview( $this->links , 'models:medias' ) ;

        $read = static fn( Response $response ) :array => array_intersect_key( json_decode( (string) $response->getBody() , true )[ 'result' ] ?? [] , [ 'mediaCount' => 0 , 'unadmittedCount' => 0 , 'unadmittedReasons' => 0 ] ) ;

        $this->assertEquals( [ 'mediaCount' => 2 , 'unadmittedCount' => 0 , 'unadmittedReasons' => [] ] , $read( $this->ask( 'patch' , [ 'max' => 20 ] , 'shops.photos' ) ) ) ;
        $this->assertEquals( [ 'mediaCount' => 2 , 'unadmittedCount' => 2 , 'unadmittedReasons' => [ 'minWidth' => 2 ] ] , $read( $this->ask( 'patch' , [ 'minWidth' => 800 ] , 'shops.photos' ) ) , 'the rules just written' ) ;

        $init   = [] ;
        $result = [ (object) [ '_key' => 'shops.photos' , 'catalogues' => [ 'posters' ] ] , [ '_key' => 'shops.logo' , 'catalogues' => [ 'posters' ] ] ] ;

        new ReflectionMethod( MediaPropertiesController::class , 'afterModelCall' )->invokeArgs( $this->controller() , [ null , &$init , &$result ] ) ;

        $this->assertIsObject( $result[ 0 ] ) ;
        $this->assertIsArray( $result[ 1 ] ) ;
        $this->assertSame( [ 2 , 2 ] , [ $result[ 0 ]->mediaCount ?? null , $result[ 0 ]->unadmittedCount ?? null ] , 'its rules are read again : the document given does not tell them' ) ;
        $this->assertSame( [ 0 , 0 ] , [ $result[ 1 ][ 'mediaCount' ] ?? null , $result[ 1 ][ 'unadmittedCount' ] ?? null ] ) ;
    }

    /**
     * The model returns a page of the properties : those of the other pages are not measured.
     */
    public function testOnlyThePropertiesOfThePageAreMeasured() :void
    {
        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'logo'  , 'catalogues' => [ 'posters' ] ] ) ;
        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'plan' , 'catalogues' => [ 'posters' ] ] ) ;

        $asked = [] ;
        $links = $this->createStub( StreamModel::class ) ;

        $links->method( 'stream' )->willReturnCallback( function( array $init = [] ) use ( &$asked ) :Generator { $asked[] = $init[ Arango::BINDS ] ?? null ; yield from [] ; } ) ;

        $this->review = new MediaPropertyReview( $links , 'models:medias' ) ;

        $init   = [] ;
        $result = [ (object) [ '_key' => 'shops.logo' , 'catalogues' => [ 'posters' ] ] , (object) [ '_key' => 'shops.photos' , 'catalogues' => [ 'posters' ] ] ] ;

        new ReflectionMethod( MediaPropertiesController::class , 'afterModelCall' )->invokeArgs( $this->controller() , [ null , &$init , &$result ] ) ;

        $this->assertSame( [ [ MediaAttacher::BIND_TYPE => [ 'shops' ] , MediaAttacher::BIND_PROPERTY => [ 'logo' , 'photos' ] ] ] , $asked ) ;
    }

    public function testReadsItsServicesInTheContainer() :void
    {
        $review     = new MediaPropertyReview( $this->links , 'models:medias' ) ;
        $attacher   = new MediaAttacher( $this->links , $this->createStub( GetModel::class ) , $this->properties , 'medias' ) ;
        $controller = new MediaPropertiesController
        (
            ControllerContainer::create( [ 'review' => $review , 'attacher' => $attacher , 'properties' => $this->properties ] ) ,
            [
                Arango::MODEL                         => $this->createStub( DocumentsModel::class ) ,
                MediaPropertiesController::ATTACHER   => 'attacher' ,
                MediaPropertiesController::PROPERTIES => 'properties' ,
                MediaPropertiesController::REVIEW     => 'review' ,
            ]
        ) ;

        $reflection = new ReflectionClass( MediaPropertiesController::class ) ;

        $this->assertSame( $review   , $reflection->getProperty( 'review'   )->getValue( $controller ) ) ;
        $this->assertSame( $attacher , $reflection->getProperty( 'attacher' )->getValue( $controller ) ) ;
    }

    public function testAPropertyTheApplicationNeedsIsNeitherRemovedNorStopped() :void
    {
        $this->documents->documents[ 'shops.photos' ][ 'system' ] = true ;

        $removed = $this->ask( 'delete' , null , 'shops.photos' ) ;
        $stopped = $this->ask( 'patch' , [ 'active' => false ] , 'shops.photos' ) ;

        foreach ( [ $removed , $stopped ] as $response )
        {
            $json = (array) json_decode( (string) $response->getBody() , true ) ;

            $this->assertSame( [ 403 , 'system' ] , [ $response->getStatusCode() , $json[ 'reason' ] ?? null ] ) ;
        }

        $this->assertTrue( $this->documents->documents[ 'shops.photos' ][ 'active' ] ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , [ 'max' => 20 , 'active' => true ] , 'shops.photos' )->getStatusCode() , 'its limits change' ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , [ 'system' => false ] , 'shops.photos' )->getStatusCode() , 'no route changes it' ) ;
        $this->assertTrue( $this->documents->documents[ 'shops.photos' ][ 'system' ] ) ;
    }

    public function testAPropertyIsStoppedAndSaysWhatBecomesOfItsMedia() :void
    {
        $this->assertSame( 200 , $this->ask( 'patch' , [ 'active' => false , 'onRemove' => 'trash' ] , 'shops.photos' )->getStatusCode() ) ;
        $this->assertFalse( $this->documents->documents[ 'shops.photos' ][ 'active' ] ) ;
        $this->assertSame( 'trash' , $this->documents->documents[ 'shops.photos' ][ 'onRemove' ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , [ 'onRemove' => 'erase' ] , 'shops.photos' )->getStatusCode() ) ;
    }
}
