<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;

use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;

/**
 * Tests of {@see MediasController::usages()} — where a media is used — and of the links a purge removes.
 *
 * The type `shops` (collection `places`) has a gallery `photos`, from the posters.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerUsagesTest extends MediasControllerTestCase
{
    /**
     * The capabilities of a manager of the posters.
     */
    private const array MANAGER = [ 'catalogue.posters' , 'manage.posters' ] ;

    private MediaAttacher $attacher ;

    private MediaLinksModel $links ;

    private MediaResource $shops ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->links = new MediaLinksModel() ;
        $this->shops = new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ;

        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $this->shops ] ) , $this->catalogues ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' ] , 'max' => 6 ] ) ;

        $medias = $this->createStub( GetModel::class ) ;

        $medias->method( 'get' )->willReturnCallback
        (
            function( array $init = [] ) :?object
            {
                $key    = $init[ Arango::VALUE ] ?? null ;
                $record = is_string( $key ) ? $this->records->find( $key ) : null ;

                return $record === null ? null : (object) $record ;
            }
        ) ;

        $this->attacher = new MediaAttacher( $this->links , $medias , $properties , 'medias' ) ;
    }

    /**
     * Asks a method of the controller about a media, and returns its response.
     *
     * @param list<string> $granted The capabilities of the caller.
     */
    private function ask( string $method , array $granted , string $key ) :Response
    {
        $controller = $this->controller( $granted ) ;
        $reflection = new ReflectionClass( MediasController::class ) ;

        $reflection->getProperty( 'attacher' )->setValue( $controller , $this->attacher ) ;
        $reflection->getProperty( 'purger'   )->setValue( $controller , new MediaPurger( $this->catalogues , $this->storages , $this->records , attacher : $this->attacher ) ) ;

        $response = $controller->{ $method }( $this->request( 'GET' , '/medias/' . $key ) , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Records an image of the posters, and returns the key of its record.
     */
    private function record( string $color = 'white' ) :string
    {
        $record = $this->recorder()->record( 'posters' , $this->png( $color ) , MediaProvenance::UPLOADED , [ Schema::NAME => 'Facade' ] ) ;
        $key    = is_object( $record ) ? ( $record->{ Schema::_KEY } ?? null ) : null ;

        $this->assertIsString( $key ) ;

        return $key ;
    }

    public function testTellsWhereAMediaIsUsed() :void
    {
        $key = $this->record() ;

        $this->attacher->attach( $this->shops , '14' , 'photos' , $key ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , $key ) ;

        $response = $this->ask( 'usages' , [ 'catalogue.posters' ] , $key ) ;
        $result   = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertSame( [ 'places/12' , 'places/14' ] , array_column( $result , '_from' ) ) ;
        $this->assertSame( 404 , $this->ask( 'usages' , [] , $key )->getStatusCode() , 'a catalogue the caller does not read' ) ;
        $this->assertSame( 404 , $this->ask( 'usages' , [ 'catalogue.posters' ] , '999' )->getStatusCode() ) ;
    }

    public function testTheLinksOfAMediaInTheTrashAreReadByItsManager() :void
    {
        $key = $this->record() ;

        $this->attacher->attach( $this->shops , '12' , 'photos' , $key ) ;
        $this->ask( 'delete' , self::MANAGER , $key ) ;

        $this->assertSame( 403 , $this->ask( 'usages' , [ 'catalogue.posters' ] , $key )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->ask( 'usages' , self::MANAGER , $key )->getStatusCode() ) ;
    }

    public function testAPurgeRemovesTheLinksOfTheMedia() :void
    {
        $key   = $this->record() ;
        $other = $this->record( 'black' ) ;

        $this->attacher->attach( $this->shops , '12' , 'photos' , $key ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , $other ) ;
        $this->ask( 'delete' , self::MANAGER , $key ) ;

        $this->assertSame( 204 , $this->ask( 'purge' , self::MANAGER , $key )->getStatusCode() ) ;
        $this->assertSame( [] , $this->attacher->usages( $key ) ) ;
        $this->assertSame( [ '0:medias/' . $other ] , $this->links->order( 'places/12' , 'photos' ) , 'the others move up' ) ;
    }
}
