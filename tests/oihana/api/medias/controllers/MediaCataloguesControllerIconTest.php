<?php

namespace tests\oihana\api\medias\controllers ;

use InvalidArgumentException ;

use oihana\api\enums\RoleName ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediaCataloguesController ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaCatalogueRights ;
use oihana\api\medias\MediaCatalogues ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\Storages ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;

use ReflectionProperty ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaCatalogueRecordsModel ;
use tests\oihana\api\medias\MediaHeldFixtureTrait ;
use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaRecordsModel ;
use tests\oihana\api\medias\MediaRightsModel ;

use xyz\oihana\schema\constants\Write ;
use xyz\oihana\schema\medias\MediaCatalogue ;

/**
 * The icon of a catalogue : shown with it, chosen in the request that makes it or changes it.
 *
 * The media 1 and 2 are icons ; 3 is too heavy to be one. The caller manages the catalogues `notes` and `drafts`.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaCataloguesController::class )]
final class MediaCataloguesControllerIconTest extends TestCase
{
    use MediaHeldFixtureTrait ;

    private MediaCatalogues $catalogues ;

    /**
     * The capabilities of the caller on the media library.
     *
     * @var list<string>
     */
    private array $granted = [ 'catalogue.icons' , 'catalogue.notes' , 'catalogue.drafts' , 'manage.notes' , 'manage.drafts' ] ;

    private MediaLinksModel $links ;

    private MediaRecordsModel $medias ;

    private MediaPropertiesModel $model ;

    /**
     * What happens once a catalogue is written.
     *
     * @var ( callable() :void )|null
     */
    private mixed $meanwhile = null ;

    /**
     * What the readings of the icons asked the model.
     *
     * @var list<array<mixed>>
     */
    private array $readings = [] ;

    protected function setUp() :void
    {
        $this->links      = new MediaLinksModel() ;
        $this->medias     = new MediaRecordsModel() ;
        $this->model      = new MediaPropertiesModel( MediaCatalogue::class ) ;
        $this->catalogues = new MediaCatalogues( $this->model , new MediaCatalogueRecordsModel() , new Storages( [ 'disk' => new DiskStorage( sys_get_temp_dir() ) ] ) ) ;

        foreach ( [ 'notes' , 'drafts' ] as $key )
        {
            $this->catalogues->create( $key , self::rules() ) ;
        }

        foreach ( [ '1' => 1024 , '2' => 1024 , '3' => 900000 ] as $key => $size )
        {
            $this->medias->records[] = [ '_key' => (string) $key , 'catalogue' => 'icons' , 'encodingFormat' => 'image/webp' , 'contentSize' => $size , 'nature' => 'hosted' , 'trashed' => null ] ;
        }
    }

    public function testTheIconIsChosenAloneThenShownThenTakenOut() :void
    {
        $writes = $this->model->writes ;

        [ $status , $notes ] = $this->patch( [ MediaCatalogue::ICON => '1' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $status ) ;
        $this->assertSame( '1' , $notes[ MediaCatalogue::ICON ][ Schema::_KEY ] ?? null ) ;
        $this->assertArrayNotHasKey( Schema::EXPIRES , $notes[ MediaCatalogue::ICON ] , 'the media is presented' ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->icons( 'notes' ) ) ;
        $this->assertSame( $writes , $this->model->writes , 'the document of the catalogue is not written' ) ;

        $list = array_column( $this->ask( 'list' )[ 1 ] , MediaCatalogue::ICON , Schema::NAME ) ;

        $this->assertSame( '1' , $list[ 'notes' ][ Schema::_KEY ] ?? null ) ;
        $this->assertNull( $list[ 'drafts' ] ?? null ) ;
        $this->assertSame( '1' , $this->ask( 'get' , 'notes' )[ 1 ][ MediaCatalogue::ICON ][ Schema::_KEY ] ?? null ) ;

        [ $status , $notes ] = $this->patch( [ MediaCatalogue::ICON => null ] ) ;

        $this->assertSame( HttpStatusCode::OK , $status ) ;
        $this->assertNull( $notes[ MediaCatalogue::ICON ] ?? null ) ;
        $this->assertSame( [] , $this->icons( 'notes' ) ) ;
    }

    public function testTheIconsAreReadInOneQueryWithTheCataloguesTheCallerReads() :void
    {
        $this->ask( 'list' ) ;

        $this->assertCount( 1 , $this->readings ) ;
        $this->assertSame( [ 'icons' ] , $this->readings[ 0 ][ Arango::BINDS ][ MediaRelation::BIND ] ?? null ) ;
        $this->assertSame( [ Schema::_KEY , MediaCatalogue::ICON ] , array_keys( (array) ( $this->readings[ 0 ][ Arango::QUERY_FIELDS ] ?? [] ) ) ) ;
    }

    public function testTheIconChangesWithTheOtherFields() :void
    {
        [ , $notes ] = $this->patch( [ MediaCatalogue::COLOR => '#22C55E' , MediaCatalogue::ICON => '2' ] ) ;

        $this->assertSame( '#22C55E' , $notes[ MediaCatalogue::COLOR ] ?? null ) ;
        $this->assertSame( '2' , $notes[ MediaCatalogue::ICON ][ Schema::_KEY ] ?? null ) ;

        [ , $notes ] = $this->patch( [ MediaCatalogue::COLOR => '#000000' ] ) ;

        $this->assertSame( '2' , $notes[ MediaCatalogue::ICON ][ Schema::_KEY ] ?? null , 'a body that does not name it leaves it' ) ;
    }

    /**
     * A rule made stricter does not break what is there : the icon the catalogue already has is given again without a refusal.
     */
    public function testTheIconItAlreadyHasIsNeverRefused() :void
    {
        $this->patch( [ MediaCatalogue::ICON => '1' ] ) ;

        $this->medias->records[ 0 ][ 'contentSize' ] = 900000 ;

        [ $status , $notes ] = $this->patch( [ MediaCatalogue::COLOR => '#22C55E' , MediaCatalogue::ICON => '1' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $status ) ;
        $this->assertSame( '#22C55E' , $notes[ MediaCatalogue::COLOR ] ?? null ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->icons( 'notes' ) ) ;
    }

    public function testWhatIsRefusedChangesNothing() :void
    {
        [ $status , $refusal ] = $this->patch( [ MediaCatalogue::COLOR => '#22C55E' , MediaCatalogue::ICON => '3' ] ) ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $status ) ;
        $this->assertSame( MediaRejection::NOT_ADMITTED , $refusal[ 'reason' ] ?? null ) ;
        $this->assertNull( $this->model->documents[ 'notes' ][ MediaCatalogue::COLOR ] ?? null ) ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->patch( [ 'unknown' => 1 , MediaCatalogue::ICON => '1' ] )[ 0 ] ) ;
        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->patch( [] )[ 0 ] , 'a body that changes nothing is refused still' ) ;
        $this->assertSame( [] , $this->icons( 'notes' ) ) ;
    }

    public function testAnIconOfACatalogueTheCallerDoesNotReadIsNotThere() :void
    {
        $this->granted = [ 'catalogue.notes' , 'manage.notes' ] ;

        $this->assertSame( MediaRejection::UNKNOWN_MEDIA , $this->patch( [ MediaCatalogue::ICON => '1' ] )[ 1 ][ 'reason' ] ?? null ) ;
        $this->assertSame( [] , $this->icons( 'notes' ) ) ;
    }

    public function testWhoDoesNotManageTheCatalogueDoesNotChooseItsIcon() :void
    {
        $this->granted = [ 'catalogue.icons' , 'catalogue.notes' ] ;

        $this->assertSame( HttpStatusCode::FORBIDDEN , $this->patch( [ MediaCatalogue::ICON => '1' ] )[ 0 ] ) ;
        $this->assertSame( [] , $this->icons( 'notes' ) ) ;
    }

    /**
     * The icon belongs to the display : a protected catalogue takes one, and `writes` says so, with the property whose rule it must meet.
     */
    public function testAProtectedCatalogueTakesAnIcon() :void
    {
        $this->catalogues->protect( 'notes' , true ) ;

        [ $status , $notes ] = $this->patch( [ MediaCatalogue::ICON => '1' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $status ) ;
        $this->assertSame( [ Write::TYPE => 'media' , Write::PROPERTY => 'catalogues.icon' , Write::ERASABLE => true ] , $notes[ MediaCatalogue::WRITES ][ 'patch' ][ MediaCatalogue::ICON ] ?? null ) ;
    }

    public function testANewCatalogueHasItsIcon() :void
    {
        [ $status , $catalogue ] = $this->ask( 'post' , body : [ Schema::_KEY => 'plans' , ...self::rules() , MediaCatalogue::ICON => '2' ] ) ;

        $this->assertSame( HttpStatusCode::CREATED , $status ) ;
        $this->assertSame( '2' , $catalogue[ MediaCatalogue::ICON ][ Schema::_KEY ] ?? null ) ;
        $this->assertSame( [ '0:medias/2' ] , $this->icons( 'plans' ) ) ;
    }

    public function testARefusedIconMakesNoCatalogue() :void
    {
        [ , $refusal ] = $this->ask( 'post' , body : [ Schema::_KEY => 'plans' , ...self::rules() , MediaCatalogue::ICON => '3' ] ) ;

        $this->assertSame( MediaRejection::NOT_ADMITTED , $refusal[ 'reason' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'plans' , $this->model->documents ) ;
    }

    /**
     * The icon is thrown away between its check and its link : the caller is told, the catalogue is made, with its rights.
     */
    public function testAnIconThatLeavesMeanwhileIsTold() :void
    {
        $this->meanwhile = function() :void
        {
            $this->medias->records[ 0 ][ 'trashed' ] = '2030-01-02T10:00:00Z' ;
        } ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->ask( 'post' , body : [ Schema::_KEY => 'plans' , ...self::rules() , MediaCatalogue::ICON => '1' ] )[ 0 ] ) ;
        $this->assertArrayHasKey( 'plans' , $this->model->documents ) ;
        $this->assertSame( [] , $this->icons( 'plans' ) ) ;
    }

    /**
     * Without the type of resource, a catalogue has no icon : nothing more is read, and the field is unknown.
     */
    public function testWithoutATypeOfResourceACatalogueHasNoIcon() :void
    {
        $controller = $this->controller( [ MediaRelation::RESOURCE => null ] ) ;

        [ , $notes ] = $this->ask( 'get' , 'notes' , controller : $controller ) ;

        $this->assertArrayNotHasKey( MediaCatalogue::ICON , $notes ) ;
        $this->assertArrayNotHasKey( MediaCatalogue::ICON , $notes[ MediaCatalogue::WRITES ][ 'patch' ] ) ;
        $this->assertSame( [] , $this->readings ) ;

        [ $status , $refusal ] = $this->ask( 'patch' , 'notes' , [ MediaCatalogue::ICON => '1' ] , $controller ) ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $status ) ;
        $this->assertStringContainsString( MediaCatalogue::ICON , (string) json_encode( $refusal ) ) ;
        $this->assertSame( [] , $this->icons( 'notes' ) ) ;
    }

    public function testATypeOfResourceNeedsWhatWritesItsMedia() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->controller( [ MediaRelation::ATTACHER => null ] ) ;
    }

    /**
     * Asks a method of the controller, and returns the status and the result of its response, or the refusal.
     *
     * @param array<string, mixed>|null $body
     *
     * @return array{ int , array<mixed> }
     */
    private function ask( string $method , ?string $key = null , ?array $body = null , ?MediaCataloguesController $controller = null ) :array
    {
        $request  = new ServerRequestFactory()->createServerRequest( HttpMethod::GET , '/medias/catalogues' )->withAttribute( RequestAttribute::USER_ID , 'u42' )->withParsedBody( $body ) ;
        $response = ( $controller ?? $this->controller() )->{ $method }( $request , new Response() , $key === null ? [] : [ Arango::ID => $key ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;
        $json = is_array( $json ) ? $json : [] ;

        return [ $response->getStatusCode() , (array) ( $json[ 'result' ] ?? $json ) ] ;
    }

    /**
     * Who holds the capabilities of a catalogue : the role 7 and the policy 21, each shown with its icon.
     */
    public function testTheRolesAndThePoliciesThatReachACatalogueHaveTheirIcon() :void
    {
        $rights = new MediaCatalogueRights
        (
            new MediaRightsModel() ,
            new MediaRightsModel( [ [ Schema::_KEY => 'r1' , Schema::NAME => RoleName::SUPERADMIN ] ] ) ,
            new MediaRightsModel() ,
            $this->held( [ Schema::_KEY => '7'  , Schema::NAME => 'seller'  , Schema::COLOR => '#F97316' ] ) ,
            $this->held( [ Schema::_KEY => '21' , Schema::NAME => 'readers' , Schema::COLOR => '#0EA5E9' ] ) ,
            '/medias' ,
            'medias'
        ) ;

        $rights->grant( new Catalogue( 'notes' , 'Notes' , [ 'text/plain' ] , 100 ) ) ;

        $icons =
        [
            MediaRelation::HELD        => [ MediaCatalogue::ICON => [ 'roles' => $this->heldRoles() , 'policies' => $this->heldPolicies() ] ] ,
            MediaRelation::HELD_READER => $this->heldReader() ,
        ] ;

        $access = [] ;

        foreach ( [ 'without' => [] , 'with' => $icons ] as $name => $options )
        {
            $request  = new ServerRequestFactory()->createServerRequest( HttpMethod::GET , '/medias/catalogues/notes/access' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
            $response = $this->controller( [ MediaCataloguesController::RIGHTS => $rights , ...$options ] )->access( $request , new Response() , [ Schema::ID => 'notes' ] ) ;

            $this->assertInstanceOf( ResponseInterface::class , $response ) ;
            $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

            $access[ $name ] = (array) ( ( (array) json_decode( (string) $response->getBody() , true ) )[ 'result' ] ?? [] ) ;
        }

        $this->assertSame( self::heldShown( '42' ) , $access[ 'with' ][ 'roles'    ][ 0 ][ 'icon' ] ?? null ) ;
        $this->assertSame( self::heldShown( '45' ) , $access[ 'with' ][ 'policies' ][ 0 ][ 'icon' ] ?? null ) ;

        unset( $access[ 'with' ][ 'roles' ][ 0 ][ 'icon' ] , $access[ 'with' ][ 'policies' ][ 0 ][ 'icon' ] ) ;

        $this->assertSame( $access[ 'without' ] , $access[ 'with' ] , 'nothing else changes' ) ;
    }

    /**
     * @param array<string, mixed> $options The options that take the place of those of the test.
     */
    private function controller( array $options = [] ) :MediaCataloguesController
    {
        $resources  = new MediaResources( [ new MediaResource( 'catalogues' , 'medias_catalogues' , 'models:catalogues' , '/medias/catalogues' ) ] ) ;
        $catalogues = new Catalogues( [ new Catalogue( 'icons' , 'Icons' , [ 'image/*' ] , 2097152 , maxPixels : 4000000 ) ] ) ;
        $properties = new MediaProperties( new MediaPropertiesModel() , $resources , $catalogues ) ;

        $properties->create( [ 'resource' => 'catalogues' , 'name' => MediaCatalogue::ICON , 'catalogues' => [ 'icons' ] , 'maxBytes' => 500000 ] ) ;

        $users = $this->createStub( Documents::class ) ;

        $users->method( 'get' )->willReturn( (object) [ Schema::_KEY => '73005' ] ) ;

        $controller = new MediaCataloguesController( ControllerContainer::create() ,
        [
            Arango::MODEL                          => $this->reader() ,
            MediaCataloguesController::CATALOGUES  => $this->catalogues ,
            MediaCataloguesController::MEDIAS      => '/medias' ,
            MediaCataloguesController::RIGHTS      => $this->rights() ,
            MediaCataloguesController::USERS_MODEL => $users ,
            MediaRelation::ATTACHER                => new MediaAttacher( $this->links , $this->medias , $properties , 'medias' ) ,
            MediaRelation::CATALOGUES              => $catalogues ,
            MediaRelation::FIELDS                  => [ MediaCatalogue::ICON ] ,
            MediaRelation::OBJECT                  => '/medias' ,
            MediaRelation::RESOURCE                => 'catalogues' ,
            MediaRelation::RESOURCES               => $resources ,
            ...$options ,
        ]) ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            fn( string $userId , string $object , string $capability ) :bool => $userId === 'u42' && $object === '/medias' && in_array( $capability , $this->granted , true )
        ) ;

        new ReflectionProperty( MediaCataloguesController::class , 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;

        return $controller ;
    }

    /**
     * Edges that lead to every permission from one holder.
     *
     * @param array<string, mixed> $holder The holder, as the base holds it.
     */
    private function held( array $holder ) :Edges
    {
        $edges = $this->getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' , 'getInboundVertices' ] )->getStub() ;

        $edges->method( 'insertEdge'         )->willReturn( (object) [] ) ;
        $edges->method( 'getInboundVertices' )->willReturn( [ (object) $holder ] ) ;

        return $edges ;
    }

    /**
     * The media linked to a catalogue.
     *
     * @return list<string>
     */
    private function icons( string $key ) :array
    {
        return $this->links->order( 'medias_catalogues/' . $key , MediaCatalogue::ICON ) ;
    }

    /**
     * Changes the catalogue `notes`.
     *
     * @param array<string, mixed> $body
     *
     * @return array{ int , array<mixed> }
     */
    private function patch( array $body ) :array
    {
        return $this->ask( 'patch' , 'notes' , $body ) ;
    }

    /**
     * The model that reads the icons : the key of each catalogue, and the media its link gives.
     */
    private function reader() :Documents
    {
        $model = $this->createStub( Documents::class ) ;

        $model->method( 'list' )->willReturnCallback( function( array $init = [] ) :array
        {
            $this->readings[] = $init ;

            $records = [] ;

            foreach ( array_keys( $this->model->documents ) as $key )
            {
                $link      = $this->icons( $key )[ 0 ] ?? null ;
                $icon      = $link === null ? null : [ Schema::_KEY => substr( $link , strlen( '0:medias/' ) ) , 'catalogue' => 'icons' , Schema::EXPIRES => '2040-01-01T00:00:00Z' ] ;
                $records[] = new MediaCatalogue( [ Schema::_KEY => $key , MediaCatalogue::ICON => $icon ] ) ;
            }

            return $records ;
        }) ;

        return $model ;
    }

    /**
     * The rights of a new catalogue : given to the role `superadmin`.
     */
    private function rights() :MediaCatalogueRights
    {
        $edges = $this->getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' ] )->getStub() ;

        $edges->method( 'insertEdge' )->willReturnCallback( function() :object
        {
            if ( $this->meanwhile !== null )
            {
                ( $this->meanwhile )() ;
            }

            return (object) [] ;
        }) ;

        return new MediaCatalogueRights( new MediaRightsModel() , new MediaRightsModel( [ [ Schema::_KEY => 'r1' , Schema::NAME => RoleName::SUPERADMIN ] ] ) , new MediaRightsModel() , $edges , $edges , '/medias' , 'medias' ) ;
    }

    /**
     * The rules of a catalogue of texts.
     *
     * @return array<string, mixed>
     */
    private static function rules() :array
    {
        return [ MediaCatalogue::MIME_TYPES => [ 'text/plain' ] , MediaCatalogue::MAX_BYTES => 100 ] ;
    }
}
