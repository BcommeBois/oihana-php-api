<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;

use DI\Container ;

use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;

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
     * @param bool         $force   Whether he confirms it, with `?force=true`.
     */
    private function ask( string $method , array $granted , string $key , bool $force = false ) :Response
    {
        $controller = $this->controller( $granted ) ;
        $reflection = new ReflectionClass( MediasController::class ) ;

        $reflection->getProperty( 'attacher' )->setValue( $controller , $this->attacher ) ;
        $reflection->getProperty( 'purger'   )->setValue( $controller , new MediaPurger( $this->catalogues , $this->storages , $this->records , attacher : $this->attacher ) ) ;

        $response = $controller->{ $method }( $this->request( 'GET' , '/medias/' . $key )->withQueryParams( $force ? [ 'force' => 'true' ] : [] ) , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * The routes whose right was asked.
     *
     * @var list<string>
     */
    private array $checked = [] ;

    /**
     * Asks where the first media is used, as a reader of the posters who may read the shops or not, with the type of
     * the shops known to the controller or not, read without an account or not ; the shops name a resource with `title`.
     */
    private function usages( GetModel $shops , bool $readsShops , bool $knowsShops = true , bool $open = false ) :Response
    {
        $controller = $this->controller( [ 'catalogue.posters' ] ) ;
        $reflection = new ReflectionClass( MediasController::class ) ;
        $enforcer   = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback( fn( string $userId , string $object , string $capability ) :bool => $capability === 'catalogue.posters' ) ;
        $enforcer->method( 'enforceObjectAction' )->willReturnCallback
        (
            function ( string $userId , string $object , string $action ) use ( $readsShops ) :bool
            {
                $this->checked[] = $object ;

                return $readsShops && $userId === 'u42' && $object === '/shops/:id' && $action === 'GET' ;
            }
        ) ;

        $named = new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' , 'title' , [ 'en' => 'Shops' ] , [ 'photos' => true ] , open : $open ) ;

        $reflection->getProperty( 'attacher'           )->setValue( $controller , $this->attacher ) ;
        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'container'          )->setValue( $controller , new Container( [ 'models:shops' => $shops ] ) ) ;
        $reflection->getProperty( 'resources'          )->setValue( $controller , $knowsShops ? new MediaResources( [ $named ] ) : new MediaResources() ) ;

        $response = $controller->usages( $this->request( 'GET' , '/medias/1/usages' ) , $this->response() , [ 'id' => '1' ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 200 , $response->getStatusCode() ) ;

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

    public function testEachLinkNamesItsResourceAndItsNameToWhoMayReadIt() :void
    {
        $key = $this->record() ;

        $this->attacher->attach( $this->shops , '12' , 'photos' , $key ) ;
        $this->attacher->attach( $this->shops , '13' , 'photos' , $key ) ;

        $shops = $this->createStub( GetModel::class ) ;

        $shops->method( 'get' )->willReturnCallback
        (
            fn( array $init = [] ) :?object => ( $init[ Arango::VALUE ] ?? null ) === '12'
                && ( $init[ Arango::QUERY_FIELDS ] ?? null ) === [ 'title' => Filter::DEFAULT , 'name' => Filter::DEFAULT ]
                ? (object) [ 'title' => 'Harbour shop' ]
                : null
        ) ;

        $resource = static fn( array $result ) :array => array_column( $result , 'resource' ) ;
        $type     = static fn( array $result ) :array => array_map( static fn( mixed $link ) :mixed => is_array( $link ) ? ( $link[ 'resourceType' ] ?? null ) : null , $result ) ;
        $types    = $type( self::json( $this->usages( $shops , false ) )[ 'result' ] ?? [] ) ;

        $this->assertCount( 2 , $types ) ;
        $this->assertSame( [ 'shops' , [ 'en' => 'Shops' ] , '/shops' , [ 'photos' => true ] ] , [ $types[ 0 ][ '_key' ] ?? null , $types[ 0 ][ 'alternateName' ] ?? null , $types[ 0 ][ 'path' ] ?? null , $types[ 0 ][ 'fields' ] ?? null ] , 'the type is told to everyone who reads the media' ) ;
        $this->assertSame( [ null , null ] , $type( self::json( $this->usages( $shops , true , false ) )[ 'result' ] ?? [] ) , 'a type the controller does not know' ) ;

        $this->checked = [] ;

        $named = $resource( self::json( $this->usages( $shops , true ) )[ 'result' ] ?? [] ) ;

        $this->assertSame
        (
            [
                [ 'additionalType' => 'shops' , 'id' => '12' , 'name' => 'Harbour shop' ] ,
                [ 'additionalType' => 'shops' , 'id' => '13' , 'name' => null ] ,
            ] ,
            $named ,
            'a resource gone has no name'
        ) ;

        $this->assertSame
        (
            [ null , null ] ,
            array_column( $resource( self::json( $this->usages( $shops , false ) )[ 'result' ] ?? [] ) , 'name' ) ,
            'who may not read the shops does not get their names'
        ) ;

        $this->assertSame
        (
            [ null , null ] ,
            array_column( $resource( self::json( $this->usages( $shops , true , false ) )[ 'result' ] ?? [] ) , 'name' ) ,
            'a type the controller does not know has no name'
        ) ;

        $this->assertSame( [ '/shops/:id' ] , array_unique( $this->checked ) , 'the right asked is the reading of a resource' ) ;
    }

    /**
     * A type read without an account has no right to ask for : nobody holds one, and its name was told to nobody.
     */
    public function testTheNameOfAResourceReadWithoutAnAccountIsToldToEverybody() :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , $this->record() ) ;

        $shops = $this->createStub( GetModel::class ) ;

        $shops->method( 'get' )->willReturn( (object) [ 'title' => 'Harbour shop' ] ) ;

        $result = self::json( $this->usages( $shops , false , open : true ) )[ 'result' ] ?? null ;

        $this->assertIsArray( $result ) ;
        $this->assertSame( [ [ 'additionalType' => 'shops' , 'id' => '12' , 'name' => 'Harbour shop' ] ] , array_column( $result , 'resource' ) ) ;
        $this->assertSame( [] , $this->checked , 'no right is asked' ) ;
    }

    /**
     * What a shop holds, and the name told.
     *
     * @return array<string, array{array<string, mixed>, mixed}>
     */
    public static function labels() :array
    {
        return
        [
            'a label'                => [ [ 'title' => 'Harbour shop' , 'name' => 'harbour' ] , 'Harbour shop' ] ,
            'a translated label'     => [ [ 'title' => (object) [ 'en' => 'Harbour shop' , 'fr' => null ] , 'name' => 'harbour' ] , [ 'en' => 'Harbour shop' , 'fr' => null ] ] ,
            'no label'               => [ [ 'name' => 'harbour' ] , 'harbour' ] ,
            'a label taken out'      => [ [ 'title' => null , 'name' => 'harbour' ] , 'harbour' ] ,
            'a blank label'          => [ [ 'title' => ' ' , 'name' => 'harbour' ] , 'harbour' ] ,
            'an empty label'         => [ [ 'title' => [] , 'name' => 'harbour' ] , 'harbour' ] ,
            'a label without a text' => [ [ 'title' => [ 'en' => null , 'fr' => '' ] , 'name' => 'harbour' ] , 'harbour' ] ,
            'neither'                => [ [ 'title' => null , 'name' => null ] , null ] ,
        ] ;
    }

    /**
     * The label of a resource may be left out. Its name was then null, which says that the caller may not read it.
     *
     * @param array<string, mixed> $shop
     */
    #[DataProvider( 'labels' )]
    public function testAResourceWithoutALabelIsToldByItsName( array $shop , mixed $expected ) :void
    {
        $this->attacher->attach( $this->shops , '12' , 'photos' , $this->record() ) ;

        $shops = $this->createStub( GetModel::class ) ;

        $shops->method( 'get' )->willReturn( (object) $shop ) ;

        $name = static fn( mixed $result ) :mixed => is_array( $result ) && is_array( $result[ 0 ] ?? null ) ? ( $result[ 0 ][ 'resource' ][ 'name' ] ?? null ) : $result ;

        $this->assertSame( $expected , $name( self::json( $this->usages( $shops , true ) )[ 'result' ] ?? 'no answer' ) ) ;
        $this->assertNull( $name( self::json( $this->usages( $shops , false ) )[ 'result' ] ?? 'no answer' ) , 'the name is told only to who may read the resource' ) ;
    }

    public function testTheLinksOfAMediaInTheTrashAreReadByItsManager() :void
    {
        $key = $this->record() ;

        $this->attacher->attach( $this->shops , '12' , 'photos' , $key ) ;
        $this->ask( 'delete' , self::MANAGER , $key , force : true ) ;

        $this->assertSame( 403 , $this->ask( 'usages' , [ 'catalogue.posters' ] , $key )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->ask( 'usages' , self::MANAGER , $key )->getStatusCode() ) ;
    }

    public function testAPurgeRemovesTheLinksOfTheMedia() :void
    {
        $key   = $this->record() ;
        $other = $this->record( 'black' ) ;

        $this->attacher->attach( $this->shops , '12' , 'photos' , $key ) ;
        $this->attacher->attach( $this->shops , '12' , 'photos' , $other ) ;
        $this->ask( 'delete' , self::MANAGER , $key , force : true ) ;

        $this->assertSame( 204 , $this->ask( 'purge' , self::MANAGER , $key )->getStatusCode() ) ;
        $this->assertSame( [] , $this->attacher->usages( $key ) ) ;
        $this->assertSame( [ '0:medias/' . $other ] , $this->links->order( 'places/12' , 'photos' ) , 'the others move up' ) ;
    }
}
