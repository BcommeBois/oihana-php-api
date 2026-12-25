<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;
use ReflectionMethod ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediaPropertiesController ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\enums\http\RequestAttribute ;
use oihana\models\interfaces\DocumentsModel ;
use oihana\models\interfaces\GetModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;

/**
 * Tests of {@see MediaPropertiesController} : make a property, change it, remove it ; read it with its `issues`.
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
    use MediaAccountsStubTrait ;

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
        $this->assertSame( 409 , $this->ask( 'post' , [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' ] ] )->getStatusCode() ) ;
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

        $this->assertSame( 409 , $this->ask( 'delete' , null , 'shops.photos' )->getStatusCode() ) ;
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
