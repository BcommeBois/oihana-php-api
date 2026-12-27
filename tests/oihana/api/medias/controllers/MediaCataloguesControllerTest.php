<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;

use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaCatalogueRefusal ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\controllers\MediaCataloguesController ;
use oihana\api\medias\MediaCatalogueProperties ;
use oihana\api\medias\MediaCatalogueRights ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaCatalogues ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaPropertyField ;
use oihana\api\enums\RoleName ;
use oihana\arango\models\Edges ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\medias\MediaCatalogueRecordsModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaRightsModel ;

use xyz\oihana\schema\constants\Oihana ;
use xyz\oihana\schema\constants\Write ;
use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\files\deleteDirectory ;
use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;
use tests\oihana\api\medias\controllers\traits\MediaRefusalAssertionTrait ;

/**
 * Tests of {@see MediaCataloguesController} : the list and the reading under the capabilities of the catalogues,
 * `writes` and `can`, the change of the display, of the rules and of the storage ; a catalogue made, archived, opened
 * again ; a change refused for the properties of media it would break.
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
    use MediaAccountsStubTrait ,
        MediaRefusalAssertionTrait ;

    /**
     * Every capability that reads a catalogue of the test.
     */
    private const array READ_ALL = [ 'PARAM:catalogue.posters' , 'PARAM:catalogue.notes' , 'PARAM:catalogue.drafts' ] ;

    private MediaCatalogues $catalogues ;

    private string $directory ;

    private MediaPropertiesModel $model ;

    private MediaRightsModel $permissions ;

    private MediaCatalogueRecordsModel $records ;

    private ?MediaCatalogueRights $rights = null ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-catalogues-controller-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory , 0700 , true ) ;

        $this->model      = new MediaPropertiesModel( MediaCatalogue::class ) ;
        $this->records    = new MediaCatalogueRecordsModel() ;
        $this->catalogues = new MediaCatalogues( $this->model , $this->records , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) ) ;

        $this->catalogues->create( 'posters' , [ MediaCatalogue::MIME_TYPES => [ 'image/*' ] , MediaCatalogue::MAX_BYTES => 1024 , MediaCatalogue::MAX_PIXELS => 1000000 , MediaCatalogue::SIZES => [ [ MediaConfig::NAME => 'thumb' , MediaConfig::WIDTH => 320 ] ] , MediaCatalogue::PUBLIC => true , MediaCatalogue::ORDER => 2 , Schema::ALTERNATE_NAME => [ 'fr' => 'Affiches' , 'en' => 'Posters' ] ] ) ;
        $this->catalogues->create( 'notes'   , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 , MediaCatalogue::ORDER => 1 ] ) ;
        $this->catalogues->create( 'drafts'  , [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;
        $this->catalogues->archive( 'drafts' ) ;

        $this->permissions = new MediaRightsModel() ;

        $this->records->counts     = [ 'posters' => 3 ] ;
        $this->records->trash      = [ 'posters' => 2 ] ;
        $this->records->bytes      = [ 'posters' => 3000 ] ;
        $this->records->trashBytes = [ 'posters' => 1200 ] ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Asks a method of the controller, and returns the status and the JSON of its response.
     *
     * @param list<string>              $granted The routes (`PATCH`, `archive`) and the capabilities (`PARAM:…` on
     *                                           `/medias`, `FIELDS:…` on `/medias/catalogues`) the caller holds.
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
     * Returns a catalogue as the base keeps it.
     */
    private function catalogue( string $key ) :Catalogue
    {
        $catalogue = Catalogues::fromDocuments( [ $this->catalogues->find( $key ) ] )->get( $key ) ;

        $this->assertNotNull( $catalogue ) ;

        return $catalogue ;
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
                $userId === 'u42'
                && (
                    ( $object === '/medias/catalogues/:id' && in_array( $action , $granted , true ) )
                    || ( $object === '/medias/catalogues/:id/archive' && $action === HttpMethod::POST && in_array( 'archive' , $granted , true ) )
                    || ( $object === '/medias/catalogues/:id/restore' && $action === HttpMethod::POST && in_array( 'restore' , $granted , true ) )
                    || ( $object === '/medias/catalogues/:id/security' && $action === HttpMethod::PATCH && in_array( 'security' , $granted , true ) )
                    || ( $object === '/medias/catalogues/:id/access' && $action === HttpMethod::GET && in_array( 'access' , $granted , true ) )
                )
                || ( $object === '/medias' && $action === HttpMethod::GET && in_array( 'reads:' . $userId , $granted , true ) )
        ) ;

        $reflection->getProperty( 'baseUrl'            )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias/catalogues' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , $this->catalogues ) ;
        $reflection->getProperty( 'defaultLang'        )->setValue( $controller , 'fr' ) ;
        $reflection->getProperty( 'medias'             )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'rights'             )->setValue( $controller , $this->rights ) ;

        return $this->withAccounts( $controller ) ;
    }

    /**
     * Gives the controller the rights of a catalogue : the role `superadmin`, the policy `readers`.
     *
     * @param array<string, list<string>> $byCatalogue The roles of the catalogues that have their own.
     */
    private function rights( array $byCatalogue = [] ) :void
    {
        $roles  = [ 'r1' => [ Schema::_KEY => 'r1' , Schema::NAME => RoleName::SUPERADMIN , Schema::ALTERNATE_NAME => [ 'fr' => 'Super administrateur' , 'en' => 'Super administrator' ] , Schema::COLOR => '#7C3AED' ] ] ;
        $linked = [] ;
        $edges  = $this->getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' , 'deleteEdgeTo' , 'getInboundVertices' ] )->getStub() ;

        $edges->method( 'insertEdge' )->willReturnCallback( function( string $from , string $to ) use ( &$linked ) :object
        {
            $linked[ $to ][] = $from ;
            return (object) [] ;
        }) ;

        $edges->method( 'deleteEdgeTo' )->willReturnCallback( function( string $to ) use ( &$linked ) :?object
        {
            unset( $linked[ $to ] ) ;
            return null ;
        }) ;

        $edges->method( 'getInboundVertices' )->willReturnCallback
        (
            function( string $to ) use ( &$linked , $roles ) :array
            {
                return array_values( array_map( fn( string $from ) :object => (object) ( $roles[ $from ] ?? [] ) , array_filter( $linked[ $to ] ?? [] , fn( string $from ) :bool => isset( $roles[ $from ] ) ) ) ) ;
            }
        ) ;

        $this->rights = new MediaCatalogueRights
        (
            $this->permissions ,
            new MediaRightsModel( array_values( $roles ) ) ,
            new MediaRightsModel( [ [ Schema::_KEY => 'readers' ] ] ) ,
            $edges ,
            $edges ,
            '/medias' ,
            'medias' ,
            givenToByCatalogue : $byCatalogue
        ) ;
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
        $this->assertSame( 2    , $posters[ MediaCatalogue::TRASH_COUNT ] ) ;
        $this->assertSame( 3000 , $posters[ MediaCatalogue::USED_BYTES ] ) ;
        $this->assertSame( 1200 , $posters[ MediaCatalogue::TRASH_BYTES ] ) ;
        $this->assertSame( 0    , $catalogues[ 0 ][ MediaCatalogue::MEDIA_COUNT ] ) ;
        $this->assertSame( 0    , $catalogues[ 0 ][ MediaCatalogue::TRASH_COUNT ] ) ;
        $this->assertSame( 'ask' , $posters[ MediaCatalogue::PHOTO_DATA ][ 'location' ] , 'every data of a photo, with its rule' ) ;
    }

    public function testCountsTheMediaItsTypesNoLongerTakeAndTheChangeOfItsRulesSaysSo() :void
    {
        $this->records->formats =
        [
            [ 'posters' , 'image/webp' , false , 2 ] ,
            [ 'posters' , 'image/gif'  , false , 3 ] ,
            [ 'posters' , 'image/gif'  , true  , 1 ] ,
        ] ;

        $this->assertSame( 0 , $this->ask( 'get' , key : 'posters' )[ 1 ][ MediaCatalogue::UNADMITTED_COUNT ] ) ;

        [ $status , $posters ] = $this->ask
        (
            'patch' ,
            [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' , 'FIELDS:rules.update' ] ,
            'posters' ,
            [ MediaCatalogue::MIME_TYPES => [ 'image/webp' ] ]
        ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( 3 , $posters[ MediaCatalogue::UNADMITTED_COUNT ] , 'the GIF out of the trash, still in the catalogue' ) ;
        $this->assertSame( 3 , array_column( $this->ask( 'list' )[ 1 ] , MediaCatalogue::UNADMITTED_COUNT , '_key' )[ 'posters' ] ) ;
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
        $this->assertSame( [ Write::TYPE => 'string' , Write::ERASABLE => true ] , $patch[ MediaCatalogue::COLOR ] ) ;
        $this->assertArrayNotHasKey( Schema::ACTIVE , $patch ) ;

        $this->catalogues->protect( 'posters' , true ) ;

        $patch = $this->ask( 'get' , key : 'posters' )[ 1 ][ MediaCatalogue::WRITES ][ 'patch' ] ;

        $this->assertSame( [ Schema::ALTERNATE_NAME , MediaCatalogue::COLOR , Schema::DESCRIPTION , Schema::NAME , MediaCatalogue::ORDER ] , array_keys( $patch ) , 'a protected catalogue : its display only' ) ;
    }

    /**
     * Archiving and restoring are two rights : each key of `can` follows its own route.
     */
    public function testCanSaysArchiveAndRestoreApart() :void
    {
        $manage = [ ...self::READ_ALL , 'PARAM:manage.posters' ] ;

        $can = $this->ask( 'get' , [ ...$manage , 'restore' ] , 'posters' )[ 1 ][ MediaCatalogue::CAN ] ;

        $this->assertFalse( $can[ 'archive' ] , 'the restore without the archive' ) ;
        $this->assertTrue ( $can[ 'restore' ] ) ;

        $can = $this->ask( 'get' , [ ...$manage , 'archive' ] , 'posters' )[ 1 ][ MediaCatalogue::CAN ] ;

        $this->assertTrue ( $can[ 'archive' ] , 'the archive without the restore' ) ;
        $this->assertFalse( $can[ 'restore' ] ) ;
    }

    public function testCanSaysWhatTheCallerMayDo() :void
    {
        $read = $this->ask( 'get' , key : 'posters' )[ 1 ][ MediaCatalogue::CAN ] ;

        $this->assertSame( [ 'access' => false , 'archive' => false , 'restore' => false , 'upload' => false , 'manage' => false , 'publish' => false , 'update' => false , 'rules' => false , 'security' => false , 'storage' => false ] , $read ) ;

        $this->assertFalse( $this->ask( 'get' , [ ...self::READ_ALL , 'archive' , 'access' ] , 'posters' )[ 1 ][ MediaCatalogue::CAN ][ 'archive' ] , 'the route of the archive, without managing it' ) ;
        $this->assertFalse( $this->ask( 'get' , [ ...self::READ_ALL , 'restore' ] , 'posters' )[ 1 ][ MediaCatalogue::CAN ][ 'restore' ] , 'the route of the restore, without managing it' ) ;

        $all = [ ...self::READ_ALL , 'PARAM:upload.posters' , 'PARAM:manage.posters' , 'PARAM:publish.posters' , HttpMethod::PATCH , 'FIELDS:rules.update' , 'FIELDS:storage.update' , 'archive' , 'restore' , 'access' ] ;

        $this->assertSame( [ 'access' => false , 'archive' => true , 'restore' => true , 'upload' => true , 'manage' => true , 'publish' => true , 'update' => true , 'rules' => true , 'security' => false , 'storage' => true ] , $this->ask( 'get' , $all , 'posters' )[ 1 ][ MediaCatalogue::CAN ] , 'no access without the rights' ) ;

        $this->rights() ;

        $this->assertTrue( $this->ask( 'get' , $all , 'posters' )[ 1 ][ MediaCatalogue::CAN ][ 'access' ] ) ;

        $this->catalogues->protect( 'posters' , true ) ;
        $this->catalogues->system( 'posters' , true ) ;

        $this->assertSame( [ 'access' => true , 'archive' => false , 'restore' => false , 'upload' => true , 'manage' => true , 'publish' => true , 'update' => true , 'rules' => false , 'security' => false , 'storage' => false ] , $this->ask( 'get' , $all , 'posters' )[ 1 ][ MediaCatalogue::CAN ] , 'a system catalogue is never archived' ) ;

        $all = [ ...self::READ_ALL , 'PARAM:upload.drafts' ] ;

        $this->assertFalse( $this->ask( 'get' , $all , 'drafts' )[ 1 ][ MediaCatalogue::CAN ][ 'upload' ] , 'an archived catalogue takes no file' ) ;

        $all = [ ...self::READ_ALL , 'PARAM:publish.notes' ] ;

        $this->assertFalse( $this->ask( 'get' , $all , 'notes' )[ 1 ][ MediaCatalogue::CAN ][ 'publish' ] , 'a catalogue that is not public publishes nothing' ) ;
    }

    public function testChangesTheDisplayWithTheCapabilityThatManagesIt() :void
    {
        $this->assertRefused( 403 , 'manage' , $this->ask( 'patch' , [ ...self::READ_ALL , HttpMethod::PATCH ] , 'posters' , [ Schema::NAME => 'Posters' ] ) ) ;

        [ $status , $posters ] = $this->ask( 'patch' , [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' ] , 'posters' , [ MediaCatalogue::ORDER => 5 ] ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( 5 , $posters[ MediaCatalogue::ORDER ] ) ;
        $this->assertSame( 5 , $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] ) ;
    }

    public function testTheRulesAndTheStorageChangeWithTheirCapabilityOnly() :void
    {
        $manage = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' ] ;

        $this->assertRefused( 403 , 'rules' , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::MAX_BYTES => 2048 ] ) ) ;
        $this->assertRefused( 403 , 'storage' , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::STORAGE => 'disk' ] ) ) ;
        $this->assertSame( 1024 , $this->model->documents[ 'posters' ][ MediaCatalogue::MAX_BYTES ] ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , [ ...$manage , 'FIELDS:rules.update' ] , 'posters' , [ MediaCatalogue::MAX_BYTES => 2048 ] )[ 0 ] ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , [ ...$manage , 'FIELDS:storage.update' ] , 'posters' , [ MediaCatalogue::STORAGE => 'disk' ] )[ 0 ] ) ;
        $this->assertSame( 2048 , $this->model->documents[ 'posters' ][ MediaCatalogue::MAX_BYTES ] ) ;

        $this->catalogues->protect( 'posters' , true ) ;

        $this->assertRefused( 403 , 'protected' , $this->ask( 'patch' , [ ...$manage , 'FIELDS:rules.update' ] , 'posters' , [ MediaCatalogue::MAX_BYTES => 512 ] ) ) ;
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

    public function testPostMakesACatalogueWithItsRights() :void
    {
        $this->rights() ;

        [ $status , $sheets ] = $this->ask( 'post' , [] , body : [ '_key' => 'sheets' , MediaCatalogue::MIME_TYPES => [ 'application/pdf' ] , MediaCatalogue::MAX_BYTES => 4096 , 'policies' => [ 'readers' ] ] ) ;

        $this->assertSame( 201 , $status ) ;
        $this->assertSame( 'sheets' , $sheets[ '_key' ] ?? null , 'read before the enforcer knows its capabilities' ) ;
        $this->assertSame( self::USER , $this->model->documents[ 'sheets' ][ Schema::AUTHOR ] , 'the user, by its key' ) ;
        $this->assertCount( 3 , $this->permissions->documents , 'not public : no capability to publish' ) ;
    }

    public function testACatalogueMadePublicReceivesTheCapabilityToPublishOnly() :void
    {
        $this->rights() ;

        $manage = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' , 'FIELDS:rules.update' ] ;
        $access = [ ...self::READ_ALL , 'PARAM:manage.posters' , 'reads:superadmin' ] ;

        $this->assertSame( 200 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::PUBLIC => false ] )[ 0 ] ) ;

        $this->rights?->grant( $this->catalogue( 'posters' ) ) ;

        $this->assertSame( [ 'medias:catalogue.posters' , 'medias:upload.posters' , 'medias:manage.posters' ] , array_column( $this->permissions->documents , Oihana::SUBJECT ) ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::PUBLIC => true ] )[ 0 ] ) ;
        $this->assertSame( [ 'medias:catalogue.posters' , 'medias:upload.posters' , 'medias:manage.posters' , 'medias:publish.posters' ] , array_column( $this->permissions->documents , Oihana::SUBJECT ) ) ;

        $read = $this->ask( 'access' , $access , 'posters' )[ 1 ] ;

        $this->assertIsArray( $read ) ;
        $this->assertSame( [ 'catalogue' , 'upload' , 'manage' , 'publish' ] , $read[ 'roles' ][ 0 ][ 'rights' ] ?? null , 'the role of the rights reads it : it may publish' ) ;
    }

    public function testACatalogueMadePublicGivesNothingToARoleThatNoLongerReadsIt() :void
    {
        $this->rights() ;

        $manage = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' , 'FIELDS:rules.update' ] ;
        $access = [ ...self::READ_ALL , 'PARAM:manage.posters' , 'reads:superadmin' ] ;

        $this->assertSame( 200 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::PUBLIC => false ] )[ 0 ] ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::PUBLIC => true ] )[ 0 ] ) ;
        $this->assertSame( [ 'medias:publish.posters' ] , array_column( $this->permissions->documents , Oihana::SUBJECT ) , 'neither read, nor sent, nor managed : given back by none' ) ;

        $read = $this->ask( 'access' , $access , 'posters' )[ 1 ] ;

        $this->assertIsArray( $read ) ;
        $this->assertSame( [] , $read[ 'roles' ] , 'the role of the rights does not read it : it may not publish' ) ;
    }

    public function testACatalogueAlreadyPublicKeepsItsRightsAsTheyAre() :void
    {
        $this->rights() ;

        $manage = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' , 'FIELDS:rules.update' ] ;

        $this->assertSame( 200 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::MAX_BYTES => 2048 ] )[ 0 ] ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::PUBLIC => true ] )[ 0 ] ) ;
        $this->assertSame( [] , $this->permissions->documents , 'public already : no right is given again' ) ;
    }

    public function testACatalogueMadeNotPublicLosesTheCapabilityToPublish() :void
    {
        $this->rights() ;

        $manage = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' , 'FIELDS:rules.update' ] ;
        $access = [ ...self::READ_ALL , 'PARAM:manage.posters' , 'reads:superadmin' ] ;

        $this->rights?->grant( $this->catalogue( 'posters' ) ) ;

        $read = $this->ask( 'access' , $access , 'posters' )[ 1 ] ;

        $this->assertIsArray( $read ) ;
        $this->assertSame( [ 'catalogue' => 'p1' , 'upload' => 'p2' , 'manage' => 'p3' , 'publish' => 'p4' ] , $read[ 'permissions' ] ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::PUBLIC => false ] )[ 0 ] ) ;
        $this->assertSame( [ 'medias:catalogue.posters' , 'medias:upload.posters' , 'medias:manage.posters' ] , array_column( $this->permissions->documents , Oihana::SUBJECT ) , 'the permission that publishes is gone' ) ;

        [ $status , $read ] = $this->ask( 'access' , $access , 'posters' ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertIsArray( $read ) ;
        $this->assertSame( [ 'catalogue' => 'p1' , 'upload' => 'p2' , 'manage' => 'p3' , 'publish' => null ] , $read[ 'permissions' ] ) ;
        $this->assertSame
        (
            [ [ '_key' => 'r1' , 'name' => 'superadmin' , 'alternateName' => [ 'fr' => 'Super administrateur' , 'en' => 'Super administrator' ] , 'color' => '#7C3AED' , 'rights' => [ 'catalogue' , 'upload' , 'manage' ] , 'blocked' => false ] ] ,
            $read[ 'roles' ]
        ) ;

        $this->permissions->insert( [ 'doc' => [ Oihana::SUBJECT => 'medias:publish.posters' ] ] ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::PUBLIC => false ] )[ 0 ] , 'not public already' ) ;
        $this->assertNotContains( 'medias:publish.posters' , array_column( $this->permissions->documents , Oihana::SUBJECT ) , 'a permission left is taken away each time' ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::PUBLIC => true ] )[ 0 ] ) ;
        $this->assertContains( 'medias:publish.posters' , array_column( $this->permissions->documents , Oihana::SUBJECT ) , 'made public again : given anew' ) ;
    }

    public function testPostRefusesAKeyTakenAFlagOrAPolicyMissing() :void
    {
        $this->rights() ;

        $this->assertRefused( 409 , 'exists' , $this->ask( 'post' , [] , body : [ '_key' => 'notes' , MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ) ;
        $this->assertSame( 422 , $this->ask( 'post' , [] , body : [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] )[ 0 ] , 'no key' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , [] , body : [ '_key' => 'sheets' , MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 , MediaCatalogue::SYSTEM => true ] )[ 0 ] , 'never its flags' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , [] , body : [ '_key' => 'sheets' , MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 , 'policies' => [ 'writers' ] ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'post' , [] , body : [ '_key' => 'sheets' , MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 , 'policies' => 'readers' ] )[ 0 ] ) ;
        $this->assertArrayNotHasKey( 'sheets' , $this->model->documents , 'nothing is written' ) ;
        $this->assertSame( [] , $this->permissions->documents ) ;
    }

    /**
     * The roles of the catalogue itself are looked for before it is written : found missing after, it would stay without its rights.
     */
    public function testPostWritesNothingWhenARoleOfTheCatalogueIsMissing() :void
    {
        $this->rights( [ 'sheets' => [ 'librarian' ] ] ) ;

        $this->assertSame( 422 , $this->ask( 'post' , [] , body : [ '_key' => 'sheets' , MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] )[ 0 ] ) ;
        $this->assertArrayNotHasKey( 'sheets' , $this->model->documents , 'nothing is written' ) ;
    }

    public function testPostRefusesAReservedKeyWithItsReason() :void
    {
        $this->rights() ;

        $this->catalogues = new MediaCatalogues( $this->model , $this->records , new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) , reserved : [ 'shared' ] ) ;

        [ $status , $refusal ] = $this->ask( 'post' , [] , body : [ '_key' => 'shared' , MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;

        $this->assertSame( 422 , $status ) ;
        $this->assertSame( MediaCatalogueRefusal::RESERVED , $refusal[ 'reason' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'shared' , $this->model->documents , 'nothing is written' ) ;
        $this->assertSame( [] , $this->permissions->documents ) ;
    }

    public function testACatalogueNamingATypeTheMediaLibraryDoesNotTakeIsRefusedWithTheTypes() :void
    {
        $this->rights() ;

        [ $status , $refusal ] = $this->ask( 'post' , [] , body : [ '_key' => 'sheets' , MediaCatalogue::MIME_TYPES => [ 'text/plain' , 'text/html' ] , MediaCatalogue::MAX_BYTES => 100 ] ) ;

        $this->assertSame( 422 , $status ) ;
        $this->assertSame( 'mimeTypes' , $refusal[ 'reason' ] ?? null ) ;
        $this->assertSame( [ 'text/html' ] , $refusal[ MediaCatalogue::MIME_TYPES ] ?? null ) ;
        $this->assertArrayNotHasKey( 'sheets' , $this->model->documents , 'nothing is written' ) ;
        $this->assertSame( [] , $this->permissions->documents ) ;

        $manage = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.notes' , 'FIELDS:rules.update' ] ;

        [ $status , $refusal ] = $this->ask( 'patch' , $manage , 'notes' , [ MediaCatalogue::MIME_TYPES => [ 'application/*' ] ] ) ;

        $this->assertSame( 422 , $status ) ;
        $this->assertSame( [ 'application/*' ] , $refusal[ MediaCatalogue::MIME_TYPES ] ?? null ) ;
        $this->assertSame( [ 'text/plain' ] , $this->model->documents[ 'notes' ][ MediaCatalogue::MIME_TYPES ] , 'its types are kept' ) ;
    }

    public function testACatalogueOfImagesWithoutTheSizesOfItsCopiesIsRefused() :void
    {
        $this->rights() ;

        [ $status , $refusal ] = $this->ask( 'post' , [] , body : [ '_key' => 'logos' , MediaCatalogue::MIME_TYPES => [ 'image/png' ] , MediaCatalogue::MAX_BYTES => 4096 , MediaCatalogue::MAX_PIXELS => 1000000 ] ) ;

        $this->assertSame( 422 , $status ) ;
        $this->assertSame( 'sizes' , $refusal[ 'reason' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'logos' , $this->model->documents , 'nothing is written' ) ;
        $this->assertSame( [] , $this->permissions->documents ) ;

        $manage = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' , 'FIELDS:rules.update' ] ;

        [ $status , $refusal ] = $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::SIZES => [] ] ) ;

        $this->assertSame( 422 , $status ) ;
        $this->assertSame( 'sizes' , $refusal[ 'reason' ] ?? null ) ;
        $this->assertNotSame( [] , $this->model->documents[ 'posters' ][ MediaCatalogue::SIZES ] , 'its sizes are kept' ) ;

        $this->assertSame( 201 , $this->ask( 'post' , [] , body : [ '_key' => 'logos' , MediaCatalogue::MIME_TYPES => [ 'image/png' ] , MediaCatalogue::MAX_BYTES => 4096 , MediaCatalogue::MAX_PIXELS => 1000000 , MediaCatalogue::COPIES => 'none' ] )[ 0 ] , 'no copy, said' ) ;
    }

    public function testPostWithoutTheRightsMakesNothing() :void
    {
        $this->assertSame( 500 , $this->ask( 'post' , [] , body : [ '_key' => 'sheets' , MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] )[ 0 ] ) ;
        $this->assertArrayNotHasKey( 'sheets' , $this->model->documents ) ;
    }

    public function testArchivesAndRestoresACatalogue() :void
    {
        $manage = [ ...self::READ_ALL , 'PARAM:manage.notes' ] ;

        [ $status , $notes ] = $this->ask( 'archive' , $manage , 'notes' ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertFalse( $notes[ Schema::ACTIVE ] ) ;
        $this->assertSame( 200 , $this->ask( 'archive' , $manage , 'notes' )[ 0 ] , 'archived already : left as it is' ) ;

        [ $status , $notes ] = $this->ask( 'restore' , $manage , 'notes' ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertTrue( $notes[ Schema::ACTIVE ] ) ;
        $this->assertTrue( $this->model->documents[ 'notes' ][ Schema::ACTIVE ] ) ;
    }

    public function testASystemCatalogueIsNotArchivedAndAnUnreadOneIsNotFound() :void
    {
        $this->catalogues->system( 'notes' , true ) ;

        [ $status , $refusal ] = $this->ask( 'archive' , [ ...self::READ_ALL , 'PARAM:manage.notes' ] , 'notes' ) ;

        $this->assertSame( 403 , $status ) ;
        $this->assertSame( 'system' , $refusal[ 'reason' ] ?? null ) ;
        $this->assertTrue( $this->model->documents[ 'notes' ][ Schema::ACTIVE ] ) ;
        $this->assertSame( 404 , $this->ask( 'archive' , [ 'PARAM:catalogue.posters' ] , 'notes' )[ 0 ] ) ;
        $this->assertSame( 404 , $this->ask( 'restore' , key : 'invoices' )[ 0 ] ) ;
    }

    public function testACatalogueTheCallerDoesNotManageIsNeitherArchivedNorRestored() :void
    {
        $this->assertRefused( 403 , 'manage' , $this->ask( 'archive' , key : 'notes' ) ) ;
        $this->assertTrue( $this->model->documents[ 'notes' ][ Schema::ACTIVE ] ) ;
        $this->assertRefused( 403 , 'manage' , $this->ask( 'restore' , key : 'drafts' ) ) ;
        $this->assertFalse( $this->model->documents[ 'drafts' ][ Schema::ACTIVE ] ) ;
    }

    public function testAccessReadsWhoHoldsTheCapabilitiesOfACatalogue() :void
    {
        $this->rights() ;

        $this->rights?->grant( new Catalogue( 'posters' , 'posters' , [ 'image/*' ] , 1024 , public : true , maxPixels : 1000000 ) ) ;

        [ $status , $access ] = $this->ask( 'access' , [ ...self::READ_ALL , 'PARAM:manage.posters' , 'reads:superadmin' ] , 'posters' ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( 'posters' , $access[ 'catalogue' ] ) ;
        $this->assertSame( [ 'catalogue' => 'p1' , 'upload' => 'p2' , 'manage' => 'p3' , 'publish' => 'p4' ] , $access[ 'permissions' ] ) ;
        $this->assertSame
        (
            [ [ '_key' => 'r1' , 'name' => 'superadmin' , 'alternateName' => [ 'fr' => 'Super administrateur' , 'en' => 'Super administrator' ] , 'color' => '#7C3AED' , 'rights' => [ 'catalogue' , 'upload' , 'manage' , 'publish' ] , 'blocked' => false ] ] ,
            $access[ 'roles' ]
        ) ;
        $this->assertSame( [] , $access[ 'users' ] ) ;
        $this->assertSame( [] , $access[ 'services' ] ) ;

        $this->assertTrue( $this->ask( 'access' , [ ...self::READ_ALL , 'PARAM:manage.posters' ] , 'posters' )[ 1 ][ 'roles' ][ 0 ][ 'blocked' ] , 'a role that cannot read the media library' ) ;
    }

    public function testAccessNeedsTheRightsAndTheCapabilityThatManagesTheCatalogue() :void
    {
        $manage = [ ...self::READ_ALL , 'PARAM:manage.posters' ] ;

        $this->assertSame( 404 , $this->ask( 'access' , $manage , 'posters' )[ 0 ] , 'without the rights' ) ;

        $this->rights() ;

        $this->assertSame( 404 , $this->ask( 'access' , $manage , 'videos' )[ 0 ] , 'a catalogue that is not there' ) ;
        $this->assertSame( 404 , $this->ask( 'access' , [ 'PARAM:manage.posters' ] , 'posters' )[ 0 ] , 'a catalogue the caller cannot read' ) ;
        $this->assertRefused( 403 , 'manage' , $this->ask( 'access' , key : 'posters' ) , 'a catalogue the caller does not manage' ) ;
        $this->assertSame( 200 , $this->ask( 'access' , [ ...self::READ_ALL , 'PARAM:manage.drafts' ] , 'drafts' )[ 0 ] , 'an archived catalogue is read' ) ;
    }

    public function testAChangeThatWouldBreakAPropertyIsAConflictThatNamesIt() :void
    {
        $properties = new MediaPropertiesModel() ;

        $properties->insert
        ([
            'doc' =>
            [
                Schema::_KEY                   => 'shops.note' ,
                MediaPropertyField::RESOURCE   => 'shops' ,
                MediaPropertyField::NAME       => 'note' ,
                MediaPropertyField::CATALOGUES => [ 'notes' ] ,
                MediaPropertyField::MAX_BYTES  => 100 ,
            ] ,
        ]) ;

        $this->catalogues = new MediaCatalogues
        (
            $this->model ,
            $this->records ,
            new Storages( [ 'disk' => new DiskStorage( $this->directory ) ] ) ,
            new MediaCatalogueProperties( $properties , new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) )
        ) ;

        [ $status , $refusal ] = $this->ask( 'patch' , [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.notes' , 'FIELDS:rules.update' ] , 'notes' , [ MediaCatalogue::MAX_BYTES => 50 ] ) ;

        $this->assertSame( 409 , $status ) ;
        $this->assertSame( 'properties' , $refusal[ 'reason' ] ?? null ) ;
        $this->assertSame( [ 'shops.note' ] , $refusal[ 'properties' ] ?? null ) ;
        $this->assertSame( 100 , $this->model->documents[ 'notes' ][ MediaCatalogue::MAX_BYTES ] ) ;
    }

    public function testTheMethodsOfTheRoutesAreNamed() :void
    {
        $this->assertTrue( method_exists( MediaCataloguesController::class , MediaCataloguesController::ARCHIVE ) ) ;
        $this->assertTrue( method_exists( MediaCataloguesController::class , MediaCataloguesController::RESTORE ) ) ;
    }

    public function testOrdersTheActiveCataloguesInOneCallAndAnswersTheList() :void
    {
        $manage = [ ...self::READ_ALL , 'PARAM:manage.posters' , 'PARAM:manage.notes' ] ;

        [ $status , $catalogues ] = $this->ask( 'order' , $manage , body : [ 'catalogues' => [ 'posters' , 'notes' ] ] ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( [ 'posters' , 'notes' ] , array_column( $catalogues , '_key' ) ) ;
        $this->assertSame( [ 1 , 2 ] , array_column( $catalogues , MediaCatalogue::ORDER ) ) ;
        $this->assertNull( $this->model->documents[ 'drafts' ][ MediaCatalogue::ORDER ] , 'an archived catalogue is not ordered' ) ;
    }

    public function testAnOrderByWhoDoesNotManageEveryActiveCatalogueIsForbiddenAndNamesNone() :void
    {
        [ $status , $refusal ] = $this->ask( 'order' , [ ...self::READ_ALL , 'PARAM:manage.posters' ] , body : [ 'catalogues' => [ 'posters' , 'notes' ] ] ) ;

        $this->assertSame( 403 , $status ) ;
        $this->assertSame( 'manage' , $refusal[ 'reason' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'missing' , $refusal ) ;
        $this->assertSame( 2 , $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] ) ;
    }

    public function testAnOrderThatCannotBeReadOrIsNotTheActiveCataloguesIsRefusedWithItsKeys() :void
    {
        $manage = [ ...self::READ_ALL , 'PARAM:manage.posters' , 'PARAM:manage.notes' ] ;

        [ $status , $refusal ] = $this->ask( 'order' , $manage , body : [ 'catalogues' => [ 'posters' , 'posters' , 'notes' ] ] ) ;

        $this->assertSame( 422 , $status ) ;
        $this->assertSame( 'invalid' , $refusal[ 'reason' ] ?? null ) ;
        $this->assertSame( [ 'posters' ] , $refusal[ 'duplicates' ] ?? null ) ;
        $this->assertSame( 422 , $this->ask( 'order' , $manage , body : [] )[ 0 ] ) ;

        [ $status , $refusal ] = $this->ask( 'order' , $manage , body : [ 'catalogues' => [ 'posters' , 'drafts' , 'videos' ] ] ) ;

        $this->assertSame( 409 , $status ) ;
        $this->assertSame( 'catalogues' , $refusal[ 'reason' ] ?? null ) ;
        $this->assertSame( [ 'videos' ] , $refusal[ 'unknown'  ] ?? null ) ;
        $this->assertSame( [ 'drafts' ] , $refusal[ 'archived' ] ?? null ) ;
        $this->assertSame( [ 'notes'  ] , $refusal[ 'missing'  ] ?? null ) ;
        $this->assertSame( [ 2 , 1 ] , [ $this->model->documents[ 'posters' ][ MediaCatalogue::ORDER ] , $this->model->documents[ 'notes' ][ MediaCatalogue::ORDER ] ] ) ;
    }

    public function testARestoredCatalogueComesLastInTheList() :void
    {
        [ $status , $drafts ] = $this->ask( 'restore' , [ ...self::READ_ALL , 'PARAM:manage.drafts' ] , 'drafts' ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( 3 , $drafts[ MediaCatalogue::ORDER ] ) ;
        $this->assertSame( [ 'notes' , 'posters' , 'drafts' ] , array_column( $this->ask( 'list' )[ 1 ] , '_key' ) ) ;
    }

    public function testTheSecurityChangesWithTheRightOfItsRoute() :void
    {
        $this->catalogues->protect( 'posters' , true ) ;

        $this->assertTrue( $this->ask( 'get' , [ ...self::READ_ALL , 'security' ] , 'posters' )[ 1 ][ MediaCatalogue::CAN ][ 'security' ] , 'without managing it, protected or not' ) ;

        $this->assertSame( 200 , $this->ask( 'security' , [ ...self::READ_ALL , 'security' ] , 'posters' , [ 'external' => [ 'link' ] , 'maxExpires' => 15 ] )[ 0 ] ) ;

        $this->assertSame( [ 'link' ] , $this->catalogue( 'posters' )->security->external ) ;
        $this->assertSame( 15 , $this->catalogue( 'posters' )->security->maxExpires ) ;

        $this->ask( 'security' , body : [ 'external' => [] ] , key : 'posters' ) ;

        $this->assertSame( [] , $this->catalogue( 'posters' )->security->external ) ;
        $this->assertSame( 15 , $this->catalogue( 'posters' )->security->maxExpires , 'what is not given is kept' ) ;
    }

    public function testASecurityThatCannotBeReadIsRefused() :void
    {
        $this->assertSame( 422 , $this->ask( 'security' , key : 'posters' , body : [] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'security' , key : 'posters' , body : [ 'external' => [ 'post' ] ] )[ 0 ] , 'a way it does not know' ) ;
        $this->assertSame( 422 , $this->ask( 'security' , key : 'posters' , body : [ 'maxExpires' => 0 ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'security' , key : 'posters' , body : [ 'color' => '#7C3AED' ] )[ 0 ] ) ;
        $this->assertSame( 404 , $this->ask( 'security' , [ 'security' ] , 'posters' , [ 'external' => [ 'link' ] ] )[ 0 ] , 'a catalogue he does not read' ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' , 'FIELDS:rules.update' ] , 'posters' , [ 'security' => [ 'external' => [ 'link' ] ] ] )[ 0 ] , 'never by the route of its other fields' ) ;
    }

    /**
     * 🔑 Served to whoever reads the catalogue, one written before `captures` included : an empty list, never a null.
     */
    public function testTheCapturesAreAlwaysServedAndChangeWithTheRightOfTheRules() :void
    {
        unset( $this->model->documents[ 'posters' ][ MediaCatalogue::CAPTURES ] ) ;

        $this->assertSame( [ [] , [] ] , array_column( $this->ask( 'list' )[ 1 ] , MediaCatalogue::CAPTURES ) ) ;
        $this->assertSame( [] , $this->ask( 'get' , key : 'posters' )[ 1 ][ MediaCatalogue::CAPTURES ] ) ;
        $this->assertSame( [ Write::TYPE => 'array' ] , $this->ask( 'get' , key : 'posters' )[ 1 ][ MediaCatalogue::WRITES ][ 'patch' ][ MediaCatalogue::CAPTURES ] ) ;

        $manage = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' ] ;
        $voice  = [ MediaCatalogue::CAPTURES => [ [ 'additionalType' => 'voice' ] ] ] ;

        $this->assertSame( 403 , $this->ask( 'patch' , $manage , 'posters' , $voice )[ 0 ] ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , [ ...$manage , 'FIELDS:rules.update' ] , 'posters' , $voice )[ 0 ] ) ;
        $this->assertSame( [ [ 'additionalType' => 'voice' , 'maxDuration' => 300 ] ] , $this->ask( 'get' , key : 'posters' )[ 1 ][ MediaCatalogue::CAPTURES ] , 'plain, as a client sends it back' ) ;

        $this->assertSame( 422 , $this->ask( 'patch' , [ ...$manage , 'FIELDS:rules.update' ] , 'posters' , [ MediaCatalogue::CAPTURES => [ [ 'additionalType' => 'screen' ] ] ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , [ ...$manage , 'FIELDS:rules.update' ] , 'posters' , [ MediaCatalogue::CAPTURES => null ] )[ 0 ] , 'an empty list, not a null' ) ;
    }

    /**
     * 🔑 Served to whoever reads the catalogue, one written before `embeds` included : an empty list, never a null.
     */
    public function testTheSitesAreAlwaysServedAndOneNotKnownIsNamed() :void
    {
        unset( $this->model->documents[ 'posters' ][ MediaCatalogue::EMBEDS ] ) ;

        $this->assertSame( [ [] , [] ] , array_column( $this->ask( 'list' )[ 1 ] , MediaCatalogue::EMBEDS ) ) ;
        $this->assertSame( [ Write::TYPE => 'array' ] , $this->ask( 'get' , key : 'posters' )[ 1 ][ MediaCatalogue::WRITES ][ HttpMethod::patch ][ MediaCatalogue::EMBEDS ] ) ;

        $manage = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' ] ;
        $rules  = [ ...$manage , 'FIELDS:rules.update' ] ;

        $this->assertSame( 403 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::EMBEDS => [ YouTube::NAME ] ] )[ 0 ] ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , $rules  , 'posters' , [ MediaCatalogue::EMBEDS => [ YouTube::NAME ] ] )[ 0 ] ) ;
        $this->assertSame( [ YouTube::NAME ] , $this->ask( 'get' , key : 'posters' )[ 1 ][ MediaCatalogue::EMBEDS ] ) ;

        [ $status , $refusal ] = $this->ask( 'patch' , $rules , 'posters' , [ MediaCatalogue::EMBEDS => [ YouTube::NAME , 'elsewhere' ] ] ) ;

        $this->assertSame( 422 , $status ) ;
        $this->assertSame( MediaCatalogueRefusal::EMBEDS , $refusal[ Output::REASON ] ?? null ) ;
        $this->assertSame( [ 'elsewhere' ] , $refusal[ MediaCatalogue::EMBEDS ] ?? null ) ;
        $this->assertArrayNotHasKey( MediaCatalogue::MIME_TYPES , $refusal ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , $rules , 'posters' , [ MediaCatalogue::EMBEDS => null ] )[ 0 ] , 'an empty list, not a null' ) ;
    }

    // ------------------------------------------------------------------ the files published at once

    public function testAPublicCataloguePublishesItsFilesAtOnceWhenItsRulesSaySo() :void
    {
        $rules = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' , 'PARAM:manage.notes' , 'FIELDS:rules.update' ] ;

        $read = $this->ask( 'get' , $rules , 'posters' )[ 1 ] ;

        $this->assertFalse( $read[ MediaCatalogue::AUTO_PUBLISH ] , 'told, even when nothing is stored' ) ;
        $this->assertSame( [ Write::TYPE => 'bool' ] , $read[ MediaCatalogue::WRITES ][ 'patch' ][ MediaCatalogue::AUTO_PUBLISH ] ) ;

        [ $status , $posters ] = $this->ask( 'patch' , $rules , 'posters' , [ MediaCatalogue::AUTO_PUBLISH => true ] ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertTrue( $posters[ MediaCatalogue::AUTO_PUBLISH ] ) ;
        $this->assertTrue( $this->catalogue( 'posters' )->autoPublish ) ;

        $this->assertSame( 422 , $this->ask( 'patch' , $rules , 'posters' , [ MediaCatalogue::PUBLIC => false ] )[ 0 ] , 'no longer public : both are ended together' ) ;
        $this->assertTrue( $this->catalogue( 'posters' )->public ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , $rules , 'posters' , [ MediaCatalogue::PUBLIC => false , MediaCatalogue::AUTO_PUBLISH => false ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , $rules , 'notes'   , [ MediaCatalogue::AUTO_PUBLISH => true ] )[ 0 ] , 'not public' ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , $rules , 'posters' , [ MediaCatalogue::AUTO_PUBLISH => null ] )[ 0 ] , 'true or false' ) ;
    }

    public function testItIsARuleOfTheCatalogue() :void
    {
        $manage = [ ...self::READ_ALL , HttpMethod::PATCH , 'PARAM:manage.posters' ] ;

        $this->assertSame( 403 , $this->ask( 'patch' , $manage , 'posters' , [ MediaCatalogue::AUTO_PUBLISH => true ] )[ 0 ] ) ;
        $this->assertFalse( $this->catalogue( 'posters' )->autoPublish ) ;
    }

    public function testSendingThereAsksForTheRightToPublishToo() :void
    {
        $upload = [ ...self::READ_ALL , 'PARAM:upload.posters' ] ;

        $this->assertTrue( $this->ask( 'get' , $upload , 'posters' )[ 1 ][ MediaCatalogue::CAN ][ 'upload' ] ) ;

        $this->catalogues->change( 'posters' , [ MediaCatalogue::AUTO_PUBLISH => true ] ) ;

        $this->assertFalse( $this->ask( 'get' , $upload , 'posters' )[ 1 ][ MediaCatalogue::CAN ][ 'upload' ] ) ;
        $this->assertTrue ( $this->ask( 'get' , [ ...$upload , 'PARAM:publish.posters' ] , 'posters' )[ 1 ][ MediaCatalogue::CAN ][ 'upload' ] ) ;
    }
}
