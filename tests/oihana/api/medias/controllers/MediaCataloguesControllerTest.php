<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;

use oihana\api\medias\controllers\MediaCataloguesController ;
use oihana\api\medias\MediaCatalogues ;
use oihana\api\medias\Storages ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\RequestAttribute ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\medias\MediaCatalogueRecordsModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;

use xyz\oihana\schema\constants\Write ;
use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaCataloguesController} : the list and the reading under the capabilities of the catalogues,
 * `writes` and `can`, the change of the display, of the rules and of the storage.
 *
 * The catalogues `posters` (images, public, order 2) and `notes` (texts, order 1) are active, `drafts` is archived ; all
 * keep their files in the storage `disk`.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaCataloguesController::class )]
final class MediaCataloguesControllerTest extends TestCase
{
    /**
     * Every capability that reads a catalogue of the test.
     */
    private const array READ_ALL = [ 'PARAM:catalogue.posters' , 'PARAM:catalogue.notes' , 'PARAM:catalogue.drafts' ] ;

    private MediaCatalogues $catalogues ;

    private string $directory ;

    private MediaPropertiesModel $model ;

    private MediaCatalogueRecordsModel $records ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-catalogues-controller-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory , 0700 , true ) ;

        $this->model      = new MediaPropertiesModel() ;
        $this->records    = new MediaCatalogueRecordsModel() ;
        $this->catalogues = new MediaCatalogues( $this->model , $this->records , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) ) ;

        $this->catalogues->create( 'posters' , [ MediaCatalogue::MIME_TYPES => [ 'image/*' ] , MediaCatalogue::MAX_BYTES => 1024 , MediaCatalogue::MAX_PIXELS => 1000000 , MediaCatalogue::PUBLIC => true , MediaCatalogue::ORDER => 2 , Schema::ALTERNATE_NAME => [ 'fr' => 'Affiches' , 'en' => 'Posters' ] ] ) ;
        $this->catalogues->create( 'notes'   , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 , MediaCatalogue::ORDER => 1 ] ) ;
        $this->catalogues->create( 'drafts'  , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;
        $this->catalogues->archive( 'drafts' ) ;

        $this->records->counts = [ 'posters' => 3 ] ;
        $this->records->bytes  = [ 'posters' => 3000 ] ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Asks a method of the controller, and returns the status and the JSON of its response.
     *
     * @param list<string>              $granted The route (`PATCH`) and the capabilities (`PARAM:…` on `/medias`,
     *                                           `FIELDS:…` on `/medias/catalogues`) the caller holds.
     * @param array<string, mixed>|null $body    The body of the request.
     * @param array<string, string>     $query   The query of the request.
     *
     * @return array{0: int, 1: mixed}
     */
    private function ask( string $method , array $granted = self::READ_ALL , ?string $key = null , ?array $body = null , array $query = [] ) :array
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/catalogues' )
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
    private function controller( array $granted ) :MediaCataloguesController
    {
        $reflection = new ReflectionClass( MediaCataloguesController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42'
                && ( ( $object === '/medias' && $prefix === CapabilityAction::PARAM ) || ( $object === '/medias/catalogues' && $prefix === CapabilityAction::FIELDS ) )
                && in_array( $prefix . ':' . $capability , $granted , true )
        ) ;

        $enforcer->method( 'enforceObjectAction' )->willReturnCallback
        (
            fn( string $userId , string $object , string $action ) :bool =>
                $userId === 'u42' && $object === '/medias/catalogues/:id' && in_array( $action , $granted , true )
        ) ;

        $reflection->getProperty( 'baseUrl'            )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias/catalogues' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , $this->catalogues ) ;
        $reflection->getProperty( 'defaultLang'        )->setValue( $controller , 'fr' ) ;
        $reflection->getProperty( 'medias'             )->setValue( $controller , '/medias' ) ;

        return $controller ;
    }

    public function testListsTheActiveCataloguesTheCallerReadsInTheirOrder() :void
    {
        [ $status , $catalogues ] = $this->ask( 'list' ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertIsArray( $catalogues ) ;
        $this->assertSame( [ 'notes' , 'posters' ] , array_column( $catalogues , '_key' ) ) ;

        $posters = $catalogues[ 1 ] ;

        $this->assertSame( 'posters' , $posters[ Schema::NAME ] ) ;
        $this->assertSame( [ 'fr' => 'Affiches' , 'en' => 'Posters' ] , $posters[ Schema::ALTERNATE_NAME ] ) ;
        $this->assertSame( [ 'fr' => 'notes' ] , $catalogues[ 0 ][ Schema::ALTERNATE_NAME ] , 'no label : its name, in the language of the API' ) ;
        $this->assertSame( 3    , $posters[ MediaCatalogue::MEDIA_COUNT ] ) ;
        $this->assertSame( 3000 , $posters[ MediaCatalogue::USED_BYTES ] ) ;
        $this->assertSame( 0    , $catalogues[ 0 ][ MediaCatalogue::MEDIA_COUNT ] ) ;
        $this->assertSame( 'ask' , $posters[ MediaCatalogue::PHOTO_DATA ][ 'location' ] , 'every data of a photo, with its rule' ) ;
    }

    public function testACatalogueTheCallerDoesNotReadIsNeverNamed() :void
    {
        $this->assertSame( [ 'posters' ] , array_column( $this->ask( 'list' , [ 'PARAM:catalogue.posters' ] )[ 1 ] , '_key' ) ) ;
        $this->assertSame( 404 , $this->ask( 'get' , [ 'PARAM:catalogue.posters' ] , 'notes' )[ 0 ] ) ;
        $this->assertSame( 404 , $this->ask( 'patch' , [ 'PARAM:manage.notes' , HttpMethod::PATCH ] , 'notes' , [ Schema::NAME => 'Notes' ] )[ 0 ] ) ;
    }

    public function testListsTheArchivedCataloguesWhenAsked() :void
    {
        [ $status , $catalogues ] = $this->ask( 'list' , query : [ 'active' => 'false' ] ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( [ 'drafts' ] , array_column( (array) $catalogues , '_key' ) ) ;
    }

    public function testReadsACatalogueArchivedOrNot() :void
    {
        [ $status , $drafts ] = $this->ask( 'get' , key : 'drafts' ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertFalse( $drafts[ Schema::ACTIVE ] ) ;
        $this->assertSame( 404 , $this->ask( 'get' , key : 'invoices' )[ 0 ] ) ;
    }

    public function testWritesSaysWhatAPatchTakes() :void
    {
        $patch = $this->ask( 'get' , key : 'posters' )[ 1 ][ MediaCatalogue::WRITES ][ 'patch' ] ;

        $this->assertSame( [ Write::TYPE => 'string' ] , $patch[ Schema::NAME ] ) ;
        $this->assertSame( [ Write::TYPE => 'i18n' , Write::ERASABLE => true ] , $patch[ Schema::ALTERNATE_NAME ] ) ;
        $this->assertSame( [ Write::TYPE => 'int' ] , $patch[ MediaCatalogue::MAX_BYTES ] ) ;
        $this->assertSame( [ Write::TYPE => 'string' , Write::ERASABLE => true ] , $patch[ MediaCatalogue::STORAGE ] ) ;
        $this->assertArrayNotHasKey( Schema::ACTIVE , $patch ) ;

        $this->catalogues->protect( 'posters' , true ) ;

        $patch = $this->ask( 'get' , key : 'posters' )[ 1 ][ MediaCatalogue::WRITES ][ 'patch' ] ;

        $this->assertSame( [ Schema::ALTERNATE_NAME , Schema::DESCRIPTION , Schema::NAME , MediaCatalogue::ORDER ] , array_keys( $patch ) , 'a protected catalogue : its display only' ) ;
    }

    public function testCanSaysWhatTheCallerMayDo() :void
    {
        $read = $this->ask( 'get' , key : 'posters' )[ 1 ][ MediaCatalogue::CAN ] ;

        $this->assertSame( [ 'upload' => false , 'manage' => false , 'publish' => false , 'update' => false , 'rules' => false , 'storage' => false ] , $read ) ;

        $all = [ ...self::READ_ALL , 'PARAM:upload.posters' , 'PARAM:manage.posters' , 'PARAM:publish.posters' , HttpMethod::PATCH , 'FIELDS:rules.update' , 'FIELDS:storage.update' ] ;

        $this->assertSame( [ 'upload' => true , 'manage' => true , 'publish' => true , 'update' => true , 'rules' => true , 'storage' => true ] , $this->ask( 'get' , $all , 'posters' )[ 1 ][ MediaCatalogue::CAN ] ) ;

        $this->catalogues->protect( 'posters' , true ) ;

        $this->assertSame( [ 'upload' => true , 'manage' => true , 'publish' => true , 'update' => true , 'rules' => false , 'storage' => false ] , $this->ask( 'get' , $all , 'posters' )[ 1 ][ MediaCatalogue::CAN ] ) ;

        $all = [ ...self::READ_ALL , 'PARAM:upload.drafts' ] ;

        $this->assertFalse( $this->ask( 'get' , $all , 'drafts' )[ 1 ][ MediaCatalogue::CAN ][ 'upload' ] , 'an archived catalogue takes no file' ) ;
    }

    public function testChangesTheDisplayWithTheCapabilityThatManagesIt() :void
    {
        $this->assertSame( 403 , $this->ask( 'patch' , [ ...self::READ_ALL , HttpMethod::PATCH ] , 'posters' , [ Schema::NAME => 'Posters' ] )[ 0 ] ) ;

        [ $status , $posters ] = $this->ask( 'patch' , [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' ] , 'posters' , [ MediaCatalogue::ORDER => 5 ] ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( 5 , $posters[ MediaCatalogue::ORDER ] ) ;
        $this->assertSame( 5 , $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] ) ;
    }

    public function testTheRulesAndTheStorageChangeWithTheirCapabilityOnly() :void
    {
        $manage = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' ] ;

        $this->assertSame( 403 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::MAX_BYTES => 2048 ] )[ 0 ] ) ;
        $this->assertSame( 403 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::STORAGE => 'disk' ] )[ 0 ] ) ;
        $this->assertSame( 1024 , $this->model->documents[ 'posters' ][ MediaCatalogue::MAX_BYTES ] ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , [ ...$manage , 'FIELDS:rules.update' ] , 'posters' , [ MediaCatalogue::MAX_BYTES => 2048 ] )[ 0 ] ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , [ ...$manage , 'FIELDS:storage.update' ] , 'posters' , [ MediaCatalogue::STORAGE => 'disk' ] )[ 0 ] ) ;
        $this->assertSame( 2048 , $this->model->documents[ 'posters' ][ MediaCatalogue::MAX_BYTES ] ) ;

        $this->catalogues->protect( 'posters' , true ) ;

        $this->assertSame( 403 , $this->ask( 'patch' , [ ...$manage , 'FIELDS:rules.update' ] , 'posters' , [ MediaCatalogue::MAX_BYTES => 512 ] )[ 0 ] ) ;
        $this->assertSame( 2048 , $this->model->documents[ 'posters' ][ MediaCatalogue::MAX_BYTES ] ) ;
    }

    public function testAFieldItDoesNotTakeOrARuleItCannotKeepIsRefused() :void
    {
        $manage = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' , 'FIELDS:rules.update' , 'FIELDS:storage.update' ] ;

        $this->assertSame( 422 , $this->ask( 'patch' , $manage , 'posters' , [ Schema::ACTIVE => false ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::SYSTEM => true ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::MAX_BYTES => 0 ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::STORAGE => 'cloud' ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , $manage , 'posters' , [] )[ 0 ] , 'a body that changes nothing' ) ;
        $this->assertTrue( $this->model->documents[ 'posters' ][ Schema::ACTIVE ] ) ;
    }
}
