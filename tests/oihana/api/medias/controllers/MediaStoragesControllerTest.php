<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediaStoragesController ;
use oihana\api\medias\enums\MediaStorageDriver ;
use oihana\api\medias\MediaStorages ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\RequestAttribute ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaStorageRecordsModel ;
use tests\oihana\api\medias\controllers\traits\MediaRefusalAssertionTrait ;

use xyz\oihana\schema\constants\Write ;
use xyz\oihana\schema\medias\MediaStorage ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaStoragesController} : the list and the reading — never the directories —, `writes` and `can`,
 * the change of the labels and of the room.
 *
 * The storage `disk` is active, the catalogue `datasheets` keeps its files in it ; the storage `archive` is archived.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaStoragesController::class )]
final class MediaStoragesControllerTest extends TestCase
{
    use MediaRefusalAssertionTrait ;

    private string $directory ;

    private MediaPropertiesModel $model ;

    private MediaStorageRecordsModel $records ;

    private MediaStorages $storages ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-storages-controller-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/files'  , 0700 , true ) ;
        mkdir( $this->directory . '/copies' , 0700 , true ) ;

        $this->model    = new MediaPropertiesModel( MediaStorage::class ) ;
        $this->records  = new MediaStorageRecordsModel() ;
        $this->storages = new MediaStorages
        (
            $this->model ,
            $this->records ,
            new Catalogues( [ new Catalogue( 'datasheets' , 'Datasheets' , [ 'application/pdf' ] , 1048576 , storage : 'disk' ) ] )
        ) ;

        $this->storages->create( 'disk'    , [ MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => $this->directory . '/files' , MediaStorage::CACHE => $this->directory . '/copies' , MediaStorage::SECRET => 'diskSecret' , MediaStorage::MIN_FREE_BYTES => 1000 ] ) ;
        $this->storages->create( 'archive' , [ MediaStorage::DRIVER => MediaStorageDriver::DISK , MediaStorage::ROOT => $this->directory . '/files' ] ) ;
        $this->storages->archive( 'archive' ) ;

        $this->records->counts     = [ 'disk' => 3 ] ;
        $this->records->trash      = [ 'disk' => 2 ] ;
        $this->records->bytes      = [ 'disk' => 3000 ] ;
        $this->records->trashBytes = [ 'disk' => 1200 ] ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Asks a method of the controller, and returns the JSON of its response.
     *
     * @param list<string>              $granted The routes (`PATCH`) and the capabilities (`FIELDS:rules.update`) the caller holds.
     * @param array<string, mixed>|null $body    The body of the request.
     * @param array<string, string>     $query   The query of the request.
     *
     * @return array{0: int, 1: mixed}
     */
    private function ask( string $method , array $granted = [] , ?string $key = null , ?array $body = null , array $query = [] ) :array
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/storages' )
                                             ->withAttribute( RequestAttribute::USER_ID , 'u42' )
                                             ->withQueryParams( $query ) ;

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $response = $this->controller( $granted )->{ $method }( $request , new SlimResponse() , $key === null ? [] : [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;

        return [ $response->getStatusCode() , is_array( $json ) && array_key_exists( 'result' , $json ) ? $json[ 'result' ] : $json ] ;
    }

    /**
     * @param list<string> $granted
     */
    private function controller( array $granted ) :MediaStoragesController
    {
        $reflection = new ReflectionClass( MediaStoragesController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $object === '/medias/storages' && in_array( $prefix . ':' . $capability , $granted , true )
        ) ;

        $enforcer->method( 'enforceObjectAction' )->willReturnCallback
        (
            fn( string $userId , string $object , string $action ) :bool =>
                $userId === 'u42' && $object === '/medias/storages/:id' && in_array( $action , $granted , true )
        ) ;

        $reflection->getProperty( 'baseUrl'            )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias/storages' ) ;
        $reflection->getProperty( 'defaultLang'        )->setValue( $controller , 'fr' ) ;
        $reflection->getProperty( 'storages'           )->setValue( $controller , $this->storages ) ;

        return $controller ;
    }

    public function testListsTheActiveStoragesWithoutTheirDirectories() :void
    {
        [ $status , $storages ] = $this->ask( 'list' ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertIsArray( $storages ) ;
        $this->assertSame( [ 'disk' ] , array_column( $storages , '_key' ) ) ;

        $disk = $storages[ 0 ] ;

        $this->assertArrayNotHasKey( MediaStorage::ROOT   , $disk ) ;
        $this->assertArrayNotHasKey( MediaStorage::CACHE  , $disk ) ;
        $this->assertArrayNotHasKey( MediaStorage::SECRET , $disk ) ;
        $this->assertSame( 3    , $disk[ MediaStorage::MEDIA_COUNT ] ) ;
        $this->assertSame( 2    , $disk[ MediaStorage::TRASH_COUNT ] ) ;
        $this->assertSame( 3000 , $disk[ MediaStorage::USED_BYTES ] ) ;
        $this->assertSame( 1200 , $disk[ MediaStorage::TRASH_BYTES ] ) ;
        $this->assertSame( 1000 , $disk[ MediaStorage::MIN_FREE_BYTES ] ) ;
        $this->assertIsInt( $disk[ MediaStorage::FREE_BYTES ] ) ;
        $this->assertIsInt( $disk[ MediaStorage::TOTAL_BYTES ] ) ;
        $this->assertSame( [ 'datasheets' ] , $disk[ MediaStorage::CATALOGUES ] ) ;
        $this->assertSame( [ 'fr' => 'disk' ] , $disk[ Schema::ALTERNATE_NAME ] , 'no other name : its name, in the language of the API' ) ;
        $this->assertStringNotContainsString( $this->directory , (string) json_encode( $storages ) ) ;
    }

    public function testListsTheArchivedStoragesWhenAsked() :void
    {
        [ $status , $storages ] = $this->ask( 'list' , query : [ 'active' => 'false' ] ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertIsArray( $storages ) ;
        $this->assertSame( [ 'archive' ] , array_column( $storages , '_key' ) ) ;
        $this->assertSame( 0 , $storages[ 0 ][ MediaStorage::MEDIA_COUNT ] ) ;
        $this->assertSame( 0 , $storages[ 0 ][ MediaStorage::TRASH_COUNT ] ) ;
    }

    public function testReadsAStorage() :void
    {
        [ $status , $storage ] = $this->ask( 'get' , key : 'disk' ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertIsArray( $storage ) ;
        $this->assertSame( 'disk' , $storage[ '_key' ] ) ;
        $this->assertArrayNotHasKey( MediaStorage::ROOT , $storage ) ;

        $this->assertSame( 404 , $this->ask( 'get' , key : 'cloud' )[ 0 ] ) ;
    }

    public function testWritesSaysWhatAPatchTakes() :void
    {
        $patch = $this->ask( 'get' , key : 'disk' )[ 1 ][ MediaStorage::WRITES ][ 'patch' ] ;

        $this->assertSame( [ Write::TYPE => 'string' ] , $patch[ Schema::NAME ] ) ;
        $this->assertSame( [ Write::TYPE => 'i18n' , Write::ERASABLE => true ] , $patch[ Schema::ALTERNATE_NAME ] ) ;
        $this->assertSame( [ Write::TYPE => 'int'  , Write::ERASABLE => true ] , $patch[ MediaStorage::MIN_FREE_BYTES ] ) ;
        $this->assertArrayNotHasKey( MediaStorage::ROOT , $patch ) ;

        $this->storages->protect( 'disk' , true ) ;

        $patch = $this->ask( 'get' , key : 'disk' )[ 1 ][ MediaStorage::WRITES ][ 'patch' ] ;

        $this->assertArrayNotHasKey( MediaStorage::MIN_FREE_BYTES   , $patch , 'a protected storage keeps its room' ) ;
        $this->assertArrayNotHasKey( MediaStorage::ALERT_FREE_BYTES , $patch ) ;
        $this->assertArrayHasKey( Schema::NAME , $patch ) ;
        $this->assertSame( [ Write::TYPE => 'string' , Write::ERASABLE => true ] , $patch[ MediaStorage::COLOR ] , 'and its color' ) ;
    }

    public function testCanSaysWhatTheCallerMayDo() :void
    {
        $this->assertSame( [ 'update' => false , 'rules' => false ] , $this->ask( 'get' , key : 'disk' )[ 1 ][ MediaStorage::CAN ] ) ;
        $this->assertSame( [ 'update' => true  , 'rules' => false ] , $this->ask( 'get' , [ HttpMethod::PATCH ] , 'disk' )[ 1 ][ MediaStorage::CAN ] ) ;
        $this->assertSame( [ 'update' => true  , 'rules' => true  ] , $this->ask( 'get' , [ HttpMethod::PATCH , 'FIELDS:rules.update' ] , 'disk' )[ 1 ][ MediaStorage::CAN ] ) ;

        $this->storages->protect( 'disk' , true ) ;

        $this->assertSame( [ 'update' => true , 'rules' => false ] , $this->ask( 'get' , [ HttpMethod::PATCH , 'FIELDS:rules.update' ] , 'disk' )[ 1 ][ MediaStorage::CAN ] ) ;
    }

    public function testChangesTheLabels() :void
    {
        [ $status , $storage ] = $this->ask( 'patch' , [ HttpMethod::PATCH ] , 'disk' , [ Schema::NAME => 'Main disk' , Schema::DESCRIPTION => [ 'en' => 'The disk of the server' ] ] ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( 'Main disk' , $storage[ Schema::NAME ] ) ;
        $this->assertSame( 'Main disk' , $this->model->documents[ 'disk' ][ Schema::NAME ] ) ;
    }

    public function testTheRoomChangesWithTheCapabilityOnly() :void
    {
        $this->assertRefused( 403 , 'rules' , $this->ask( 'patch' , [ HttpMethod::PATCH ] , 'disk' , [ MediaStorage::MIN_FREE_BYTES => 5 ] ) ) ;
        $this->assertSame( 1000 , $this->model->documents[ 'disk' ][ MediaStorage::MIN_FREE_BYTES ] ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , [ HttpMethod::PATCH , 'FIELDS:rules.update' ] , 'disk' , [ MediaStorage::MIN_FREE_BYTES => 5 ] )[ 0 ] ) ;
        $this->assertSame( 5 , $this->model->documents[ 'disk' ][ MediaStorage::MIN_FREE_BYTES ] ) ;

        $this->storages->protect( 'disk' , true ) ;

        $this->assertRefused( 403 , 'protected' , $this->ask( 'patch' , [ HttpMethod::PATCH , 'FIELDS:rules.update' ] , 'disk' , [ MediaStorage::MIN_FREE_BYTES => 50 ] ) ) ;
        $this->assertSame( 5 , $this->model->documents[ 'disk' ][ MediaStorage::MIN_FREE_BYTES ] ) ;
    }

    public function testADirectoryOrAFlagNeverChangesThroughTheRoute() :void
    {
        $this->assertSame( 422 , $this->ask( 'patch' , [ HttpMethod::PATCH ] , 'disk' , [ MediaStorage::ROOT => '/tmp' ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , [ HttpMethod::PATCH ] , 'disk' , [ MediaStorage::PROTECTED => true ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , [ HttpMethod::PATCH ] , 'disk' , [ Schema::ALTERNATE_NAME => [ 'french' => 'Disque' ] ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , [ HttpMethod::PATCH ] , 'disk' , [] )[ 0 ] , 'a body that changes nothing' ) ;
        $this->assertSame( $this->directory . '/files' , $this->model->documents[ 'disk' ][ MediaStorage::ROOT ] ) ;
    }

    public function testAStorageThatIsNotThereIsNotFound() :void
    {
        $this->assertSame( 404 , $this->ask( 'patch' , [ HttpMethod::PATCH ] , 'cloud' , [ Schema::NAME => 'Cloud' ] )[ 0 ] ) ;
    }
}
