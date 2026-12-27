<?php

namespace tests\oihana\api\medias\controllers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaMover ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use ReflectionClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaMoverModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;

/**
 * Tests of {@see MediasController} on a media the resources use : thrown away, unpublished or hidden, it answers `409`
 * until the caller confirms it, and always when a property needs it.
 *
 * The posters are public, the drafts are not. The shops have a property `photos`, which takes both ; the shops 12 and 13
 * show the media of the test.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerUsedTest extends MediasControllerTestCase
{
    /**
     * The capabilities of a manager of the posters, who publishes them, and sends into the drafts.
     */
    private const array MANAGER = [ 'catalogue.drafts' , 'catalogue.posters' , 'manage.posters' , 'publish.posters' , 'upload.drafts' ] ;

    private MediaAttacher $attacher ;

    private string $key ;

    private MediaLinksModel $links ;

    private MediaProperties $properties ;

    private MediaResource $shops ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , public : true , maxPixels : 1000000 ) ,
            new Catalogue( 'drafts'  , 'Drafts'  , [ 'image/*' ] , 1048576 , maxPixels : 1000000 ) ,
        ]) ;

        $this->links      = new MediaLinksModel() ;
        $this->shops      = new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ;
        $this->properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $this->shops ] ) , $this->catalogues ) ;

        $this->properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' , 'drafts' ] , 'max' => 6 ] ) ;

        $medias = $this->createStub( GetModel::class ) ;

        $medias->method( 'get' )->willReturnCallback( fn( array $init = [] ) :object => (object) $this->records->find( $this->key ) ) ;

        $this->attacher = new MediaAttacher( $this->links , $medias , $this->properties , 'medias' ) ;

        $record = $this->recorder()->record( 'posters' , $this->png() , MediaProvenance::UPLOADED , [ Schema::NAME => 'Facade' ] ) ;
        $key    = is_object( $record ) ? ( $record->{ Schema::_KEY } ?? null ) : null ;

        $this->assertIsString( $key ) ;

        $this->key = $key ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ Schema::DATE_PUBLISHED => '2027-03-04T10:00:00Z' ] ] ) ;

        $this->attacher->attach( $this->shops , '12' , 'photos' , $key ) ;
        $this->attacher->attach( $this->shops , '13' , 'photos' , $key ) ;
    }

    /**
     * Asks a method of the controller about the media, and returns its status, its reason and its count.
     *
     * @param array<string, mixed>|null $body    The body of the request.
     * @param mixed                     $force   The parameter `force` of the address ; null without it.
     * @param list<string>              $granted The capabilities of the caller.
     *
     * @return array{int, mixed, mixed}
     */
    private function ask( string $method , ?array $body = null , mixed $force = null , array $granted = self::MANAGER ) :array
    {
        $controller = $this->controller( $granted ) ;
        $reflection = new ReflectionClass( MediasController::class ) ;
        $folders    = new MediaFolders( $this->folderRecords , $this->records ) ;

        $reflection->getProperty( 'attacher' )->setValue( $controller , $this->attacher ) ;
        $reflection->getProperty( 'mover'    )->setValue( $controller , new MediaMover( $this->catalogues , new MediaMoverModel( $this->records ) , $folders , $this->attacher , $this->properties ) ) ;

        $request  = $this->request( 'POST' , '/medias/' . $this->key )->withQueryParams( $force === null ? [] : [ 'force' => $force ] )->withParsedBody( $body ) ;
        $response = $controller->{ $method }( $request , $this->response() , [ 'id' => $this->key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $json = self::json( $response ) ;

        return [ $response->getStatusCode() , $json[ 'reason' ] ?? null , $json[ 'count' ] ?? null ] ;
    }

    private function field( string $field ) :mixed
    {
        return $this->records->find( $this->key )[ $field ] ?? null ;
    }

    public function testAMediaUsedIsThrownAwayOnceConfirmed() :void
    {
        $this->assertSame( [ 409 , MediaRejection::USED , 2 ] , $this->ask( 'delete' ) ) ;
        $this->assertSame( [ 409 , MediaRejection::USED , 2 ] , $this->ask( 'delete' , force : 'false' ) ) ;
        $this->assertSame( [ 409 , MediaRejection::USED , 2 ] , $this->ask( 'delete' , [ 'force' => true ] ) , 'the address confirms, never a body' ) ;
        $this->assertNull( $this->field( MediaProp::TRASHED ) ) ;

        $this->assertSame( [ 204 , null , null ] , $this->ask( 'delete' , force : 'true' ) ) ;
        $this->assertNotNull( $this->field( MediaProp::TRASHED ) ) ;
        $this->assertCount( 2 , $this->links->edges , 'the links stay' ) ;

        $this->assertSame( 200 , $this->ask( 'restore' )[ 0 ] , 'restored, it is shown again' ) ;
    }

    public function testAMediaUsedNowhereNeedsNoConfirmation() :void
    {
        $this->links->edges = [] ;

        $this->assertSame( [ 204 , null , null ] , $this->ask( 'delete' ) ) ;
    }

    public function testWhoMayNotThrowItAwayIsNotToldHowManyTimesItIsUsed() :void
    {
        $this->assertSame( [ 403 , null , null ] , $this->ask( 'delete' , granted : [ 'catalogue.posters' ] ) ) ;
        $this->assertSame( [ 404 , null , null ] , $this->ask( 'delete' , granted : [] ) ) ;
        $this->assertSame( [ 403 , 'publish' , null ] , $this->ask( 'patch' , [ 'published' => false ] , granted : [ 'catalogue.posters' , 'manage.posters' ] ) ) ;
        $this->assertSame( [ 403 , 'upload' , null ] , $this->ask( 'move' , [ MediaProp::CATALOGUE => 'drafts' ] , granted : [ 'catalogue.posters' , 'manage.posters' ] ) ) ;
    }

    public function testAMediaAPropertyNeedsStays() :void
    {
        $this->properties->change( 'shops.photos' , [ 'required' => true ] ) ;

        foreach ( [ [ 'delete' , null ] , [ 'patch' , [ 'published' => false ] ] , [ 'move' , [ MediaProp::CATALOGUE => 'drafts' ] ] ] as [ $method , $body ] )
        {
            $this->assertSame( [ 409 , MediaRejection::REQUIRED_PROPERTY , 2 ] , $this->ask( $method , $body , 'true' ) , $method ) ;
        }

        $this->assertNull( $this->field( MediaProp::TRASHED ) ) ;
        $this->assertNotNull( $this->field( Schema::DATE_PUBLISHED ) ) ;
        $this->assertSame( 'posters' , $this->field( MediaProp::CATALOGUE ) ) ;
    }

    public function testAMediaUsedIsUnpublishedOnceConfirmed() :void
    {
        $body = [ 'published' => false , Schema::NAME => 'North facade' ] ;

        $this->assertSame( [ 409 , MediaRejection::USED , 2 ] , $this->ask( 'patch' , $body ) ) ;
        $this->assertSame( 'Facade' , $this->field( Schema::NAME ) , 'nothing of the body is written' ) ;

        $this->assertSame( [ 200 , null , null ] , $this->ask( 'patch' , $body , 'true' ) ) ;
        $this->assertNull( $this->field( Schema::DATE_PUBLISHED ) ) ;

        $this->assertSame( [ 200 , null , null ] , $this->ask( 'patch' , $body ) , 'no longer published : nothing to take away' ) ;
    }

    public function testChangingItsNameOrTheEndOfItsRightsNeedsNoConfirmation() :void
    {
        $this->assertSame( [ 200 , null , null ] , $this->ask( 'patch' , [ Schema::NAME => 'North facade' ] ) ) ;
        $this->assertSame( [ 200 , null , null ] , $this->ask( 'patch' , [ Schema::EXPIRES => '2027-01-01' ] , granted : [ ...self::MANAGER , 'FIELDS:rights.update' ] ) , 'the end of the rights is owed' ) ;
    }

    public function testFilingItInAnOpenFolderNeedsNoConfirmation() :void
    {
        $folder = $this->folderRecords->add( 'Facades' , 'posters' ) ;

        $this->assertSame( [ 200 , null , null ] , $this->ask( 'patch' , [ Schema::IS_PART_OF => $folder ] ) ) ;
        $this->assertSame( $folder , $this->field( Schema::IS_PART_OF ) ) ;
    }

    public function testAMediaUsedLosesItsPublicationByAMoveOnceConfirmed() :void
    {
        $body = [ MediaProp::CATALOGUE => 'drafts' ] ;

        $this->assertSame( [ 409 , MediaRejection::USED , 2 ] , $this->ask( 'move' , $body ) ) ;
        $this->assertSame( 'posters' , $this->field( MediaProp::CATALOGUE ) ) ;

        $this->assertSame( [ 200 , null , null ] , $this->ask( 'move' , $body , 'true' ) ) ;
        $this->assertSame( 'drafts' , $this->field( MediaProp::CATALOGUE ) ) ;
    }
}
