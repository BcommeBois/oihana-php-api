<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;
use ReflectionProperty ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRefusal ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaLinks ;
use oihana\api\medias\MediaMover ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\MediaShares ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\UploadedFile ;

use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaMoverModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaSharesModel ;

/**
 * Tests of the media of a closed folder in {@see MediasController} : who reads them, sends them, takes them out, and
 * what no longer lets them out — the publication, the links, the duplicates, the trash.
 *
 * The tree : in `posters` (public, one record per file), « Contracts » (100), closed, holds « 2026 » (101) ; « Fences »
 * (102) is open. In `gallery` (public), « Shows » (103). The caller ({@see self::USER}) manages both catalogues ;
 * {@see self::enter()} shares the closed folder with him.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerClosedTest extends MediasControllerTestCase
{
    /**
     * The capabilities of the caller by default.
     */
    private const array MANAGER =
    [
        'catalogue.posters' , 'manage.posters' , 'publish.posters' , 'upload.posters' ,
        'catalogue.gallery' , 'manage.gallery' , 'publish.gallery' , 'upload.gallery' ,
    ] ;

    private MediaSharesModel $edges ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , public : true , maxPixels : 1000000 , duplicates : MediaDuplicates::REUSE ) ,
            new Catalogue( 'gallery' , 'Gallery' , [ 'image/*' ] , 1048576 , public : true , maxPixels : 1000000 , duplicates : MediaDuplicates::REFUSE ) ,
        ]) ;

        $contracts = $this->folderRecords->add( 'Contracts' , 'posters' ) ;
        $inside    = $this->folderRecords->add( '2026'      , 'posters' , $contracts ) ;

        $this->folderRecords->add( 'Fences' , 'posters' ) ;
        $this->folderRecords->add( 'Shows'  , 'gallery' ) ;

        $this->folderRecords->update( [ Arango::VALUE => $contracts , Arango::DOC => [ MediaProp::CLOSED => true , MediaProp::CLOSED_IN => $contracts ] ] ) ;
        $this->folderRecords->update( [ Arango::VALUE => $inside    , Arango::DOC => [ MediaProp::CLOSED_IN => $contracts ] ] ) ;

        $this->edges = new MediaSharesModel() ;
    }

    /**
     * Asks a method about a media, and returns its response.
     *
     * @param array<string, mixed>|null $body
     * @param list<string>              $granted
     */
    private function ask( string $method , string $key , ?array $body = null , array $granted = self::MANAGER ) :Response
    {
        $response = $this->closed( $granted )->{ $method }( $this->request( 'POST' , '/medias/' . $key )->withParsedBody( $body ) , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * The controller, with the shares, the links, the public route and the way to another catalogue.
     *
     * @param list<string> $granted
     */
    private function closed( array $granted = self::MANAGER ) :MediasController
    {
        $controller = $this->controller( $granted ) ;

        $shares = new MediaShares
        (
            $this->edges ,
            [
                'folder' => $this->folderRecords ,
                'media'  => new MediaShareEndsModel() ,
                'user'   => new MediaShareEndsModel( [ self::USER => [ 'status' => 'active' ] ] ) ,
                'role'   => new MediaShareEndsModel() ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            static fn() :string => gmdate( 'Y-m-d\TH:i:s.000\Z' )
        ) ;

        $mover = new MediaMover( $this->catalogues , new MediaMoverModel( $this->records ) , new MediaFolders( $this->folderRecords , $this->records ) ) ;

        new ReflectionProperty( MediasController::class , 'links'      )->setValue( $controller , new MediaLinks( 'a-fictitious-secret' ) ) ;
        new ReflectionProperty( MediasController::class , 'mover'      )->setValue( $controller , $mover ) ;
        new ReflectionProperty( MediasController::class , 'publicUrl'  )->setValue( $controller , 'https://api.example.org/files' ) ;
        new ReflectionProperty( MediasController::class , 'readShares' )->setValue( $controller , $shares ) ;

        return $controller ;
    }

    /**
     * Shares the closed folder with the caller.
     *
     * @param array<string, mixed> $rights
     */
    private function enter( string $role , array $rights = [] ) :void
    {
        $this->edges->edges = [ '9001' =>
        [
            Schema::_KEY  => '9001' ,
            Schema::_FROM => 'medias_folders/100' ,
            Schema::_TO   => 'users/' . self::USER ,
            'catalogue'   => 'posters' ,
            'role'        => $role ,
            ...$rights ,
        ] ] ;
    }

    /**
     * Reads a file without a token.
     */
    private function file( string $url ) :int
    {
        $path  = (string) parse_url( $url , PHP_URL_PATH ) ;
        $query = (string) parse_url( $url , PHP_URL_QUERY ) ;

        parse_str( $query , $params ) ;

        $request  = $this->request( 'GET' , $path . ( $query === '' ? '' : '?' . $query ) , null )->withQueryParams( $params ) ;
        $response = $this->closed( [] )->file( $request , $this->response() , [ 'id' => basename( $path ) ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response->getStatusCode() ;
    }

    /**
     * Records a picture, owned by the caller, and returns its key.
     */
    private function photo( ?string $folder , string $catalogue = 'posters' , ?string $file = null ) :string
    {
        $tree   = new MediaFolders( $this->folderRecords , $this->records ) ;
        $record = $this->recorder()->record( $catalogue , $file ?? $this->png() , 'uploaded' ,
        [
            Schema::IS_PART_OF   => $folder ,
            Schema::OWNER        => self::USER ,
            MediaProp::ANCESTORS => $tree->ancestorsOf( $folder ) ,
            MediaProp::CLOSED_IN => $tree->closedInOf( $folder ) ,
        ]) ;

        $key = is_object( $record ) ? ( $record->{ Schema::_KEY } ?? null ) : null ;

        $this->assertIsString( $key ) ;

        return $key ;
    }

    /**
     * Sends a file.
     *
     * @param list<string> $granted
     */
    private function send( string $file , ?string $folder , array $granted = self::MANAGER ) :Response
    {
        $upload  = $this->work . '/' . bin2hex( random_bytes( 4 ) ) . '.png' ;
        copy( $file , $upload ) ;

        $request = $this->request( 'POST' , '/medias' )
            ->withParsedBody( [ 'catalogue' => 'posters' , ...( $folder === null ? [] : [ Schema::IS_PART_OF => $folder ] ) ] )
            ->withUploadedFiles( [ 'file' => new UploadedFile( $upload , 'photo.png' , 'image/png' , (int) filesize( $upload ) ) ] ) ;

        $response = $this->closed( $granted )->post( $request , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    // ------------------------------------------------------------------ read, send, file

    public function testTheMediaOfAClosedFolderIsReadByThoseItIsSharedWithOnly() :void
    {
        $key = $this->photo( '101' ) ;

        $this->assertSame( 404 , $this->ask( 'link'   , $key )->getStatusCode() , 'its own owner, who manages the catalogue' ) ;
        $this->assertSame( 404 , $this->ask( 'patch'  , $key , [ 'name' => 'Mine' ] )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'delete' , $key )->getStatusCode() ) ;

        $this->enter( 'view' ) ;

        $this->assertSame( 201 , $this->ask( 'link'  , $key , granted : [] )->getStatusCode() , 'without any capability' ) ;
        $this->assertSame( 403 , $this->ask( 'patch' , $key , [ 'name' => 'Mine' ] )->getStatusCode() , 'to see is not to change, even for its owner' ) ;

        $this->enter( 'contribute' ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , $key , [ 'name' => 'Mine' ] , [] )->getStatusCode() ) ;
    }

    public function testAFileIsSentIntoAClosedFolderByAShareThatWritesOnly() :void
    {
        $file = $this->png() ;
        $out  = $this->send( $file , '101' ) ;
        $none = $this->send( $file , '999' ) ;

        $this->assertRefused( 422 , 'foreignFolder' , $out , 'as a folder that is not there' ) ;
        $this->assertSame( (string) $none->getBody() , (string) $out->getBody() ) ;

        $this->enter( 'view' ) ;
        $this->assertRefused( 403 , 'place' , $this->send( $file , '101' ) ) ;

        $this->enter( 'contribute' ) ;
        $this->assertSame( 201 , $this->send( $file , '101' , [] )->getStatusCode() ) ;
        $this->assertSame( '100' , $this->records->find( '1' )[ MediaProp::CLOSED_IN ] ?? null ) ;
    }

    public function testAMediaGoesInAndOutWithTheRightOnBothSides() :void
    {
        $key = $this->photo( '102' ) ;

        $this->assertRefused( 422 , 'foreignFolder' , $this->ask( 'patch' , $key , [ Schema::IS_PART_OF => '101' ] ) , 'a closed folder he does not enter' ) ;

        $this->enter( 'contribute' ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , $key , [ Schema::IS_PART_OF => '101' ] )->getStatusCode() ) ;
        $this->assertSame( '100' , $this->records->find( $key )[ MediaProp::CLOSED_IN ] ?? null ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , $key , [ Schema::IS_PART_OF => null ] )->getStatusCode() , 'his own, and the capability outside' ) ;
        $this->assertNull( $this->records->find( $key )[ MediaProp::CLOSED_IN ] ?? null ) ;
        $this->assertNull( $this->records->find( $key )[ Schema::IS_PART_OF ] ?? null ) ;

        $key = $this->photo( '101' ) ;

        $this->assertRefused( 403 , 'place' , $this->ask( 'patch' , $key , [ Schema::IS_PART_OF => null ] , [] ) , 'nothing lets him file it outside' ) ;
    }

    public function testAMediaChangesItsCatalogueWithTheCapabilityAndAShareThatManages() :void
    {
        $key  = $this->photo( '101' ) ;
        $body = [ 'catalogue' => 'gallery' ] ;

        $this->enter( 'contribute' , [ 'allFiles' => true ] ) ;
        $this->assertSame( 403 , $this->ask( 'move' , $key , $body )->getStatusCode() ) ;

        $this->enter( 'manage' ) ;
        $this->assertSame( 403 , $this->ask( 'move' , $key , $body , [ 'catalogue.posters' , 'catalogue.gallery' , 'upload.gallery' ] )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->ask( 'move' , $key , $body )->getStatusCode() ) ;
        $this->assertNull( $this->records->find( $key )[ MediaProp::CLOSED_IN ] ?? null ) ;
    }

    public function testAMediaMovedToAnotherCatalogueEntersAClosedFolderByAShareOnly() :void
    {
        $key  = $this->photo( '103' , 'gallery' ) ;
        $body = [ 'catalogue' => 'posters' , Schema::IS_PART_OF => '101' ] ;

        $this->assertRefused( 422 , 'foreignFolder' , $this->ask( 'move' , $key , $body ) ) ;

        $this->enter( 'view' ) ;

        $this->assertRefused( 403 , 'place' , $this->ask( 'move' , $key , $body ) , 'a share to see' ) ;

        $this->enter( 'contribute' ) ;

        $this->ask( 'move' , $key , $body ) ;
        $this->assertSame( '100' , $this->records->find( $key )[ MediaProp::CLOSED_IN ] ?? null ) ;
    }

    public function testAMediaUsedGoesIntoAClosedFolderOnceConfirmed() :void
    {
        $key        = $this->photo( '102' ) ;
        $links      = new MediaLinksModel() ;
        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) , $this->catalogues ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' ] ] ) ;

        $links->edges[ 'e1' ] = [ Schema::_KEY => 'e1' , Schema::_FROM => 'places/7' , Schema::_TO => 'medias/' . $key , Schema::ADDITIONAL_TYPE => 'shops' , 'property' => 'photos' ] ;

        $file = function( ?string $folder , bool $force = false ) use ( $key , $links , $properties ) :array
        {
            $controller = $this->closed() ;

            new ReflectionProperty( MediasController::class , 'attacher' )->setValue( $controller , new MediaAttacher( $links , $this->createStub( GetModel::class ) , $properties , 'medias' ) ) ;

            $request  = $this->request( 'PATCH' , '/medias/' . $key )->withQueryParams( $force ? [ 'force' => 'true' ] : [] )->withParsedBody( [ Schema::IS_PART_OF => $folder ] ) ;
            $response = $controller->patch( $request , $this->response() , [ 'id' => $key ] ) ;

            $this->assertInstanceOf( Response::class , $response ) ;

            return [ $response->getStatusCode() , self::json( $response )[ 'reason' ] ?? null ] ;
        } ;

        $this->assertSame( [ 422 , MediaRefusal::FOREIGN_FOLDER ] , $file( '101' ) , 'a folder he does not enter : not told that the media is used' ) ;

        $this->enter( 'contribute' ) ;

        $this->assertSame( [ 409 , MediaRejection::USED ] , $file( '101' ) ) ;
        $this->assertSame( '102' , $this->records->find( $key )[ Schema::IS_PART_OF ] ?? null ) ;
        $this->assertSame( [ 200 , null ] , $file( '101' , force : true ) ) ;
        $this->assertSame( '100' , $this->records->find( $key )[ MediaProp::CLOSED_IN ] ?? null ) ;
        $this->assertSame( [ 200 , null ] , $file( '100' ) , 'already hidden : nothing more to take away' ) ;
        $this->assertSame( [ 200 , null ] , $file( null ) , 'out of it, it is shown again' ) ;
    }

    // ------------------------------------------------------------------ what no longer lets it out

    public function testAPublishedMediaIsNoLongerReadWithoutATokenWhileItsFolderIsClosed() :void
    {
        $key = $this->photo( '102' ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ Schema::DATE_PUBLISHED => '2026-01-02T10:00:00Z' ] ] ) ;
        $this->assertSame( 200 , $this->file( '/files/' . $key ) ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::CLOSED_IN => '100' ] ] ) ;
        $this->assertSame( 404 , $this->file( '/files/' . $key ) ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::CLOSED_IN => null ] ] ) ;
        $this->assertSame( 200 , $this->file( '/files/' . $key ) , 'the folder opened again' ) ;
    }

    public function testAMediaOfAClosedFolderIsNotPublished() :void
    {
        $key = $this->photo( '101' ) ;

        $this->enter( 'manage' ) ;

        $response = $this->ask( 'patch' , $key , [ 'published' => true ] ) ;

        $this->assertSame( 409 , $response->getStatusCode() ) ;
        $this->assertSame( 'closed' , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , $key , [ 'published' => false ] )->getStatusCode() ) ;
    }

    public function testALinkMadeBeforeTheClosingFallsAndANewOneLivesAnHourAtMost() :void
    {
        $key = $this->photo( '102' ) ;
        $url = fn( ?array $body = null ) :mixed => self::json( $this->ask( 'link' , $key , $body ) )[ 'result' ][ 'url' ] ?? null ;
        $old = $url() ;

        $this->assertIsString( $old ) ;
        $this->assertSame( 200 , $this->file( $old ) ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::CLOSED_IN => '100' , MediaProp::ANCESTORS => [ '100' ] ] ] ) ;
        $this->enter( 'view' ) ;

        $this->assertNotSame( 200 , $this->file( $old ) , 'at once' ) ;

        $new = $url() ;

        $this->assertIsString( $new ) ;
        $this->assertSame( 200 , $this->file( $new ) ) ;

        $tooLong = $this->ask( 'link' , $key , [ 'expires' => gmdate( 'c' , time() + 2 * 3600 ) ] ) ;

        $this->assertSame( 422 , $tooLong->getStatusCode() ) ;
        $this->assertSame( 'tooLong' , self::json( $tooLong )[ 'reason' ] ?? null ) ;

        $this->enter( 'view' , [ 'expires' => gmdate( 'Y-m-d\TH:i:s\Z' , time() + 600 ) ] ) ;

        $expires = self::json( $this->ask( 'link' , $key ) )[ 'result' ][ 'expires' ] ?? null ;

        $this->assertIsString( $expires ) ;
        $this->assertLessThanOrEqual( time() + 600 , strtotime( $expires ) , 'nor longer than the share' ) ;
    }

    public function testAFileSentElsewhereSaysNothingOfTheOneAClosedFolderHolds() :void
    {
        $file = $this->png( 'red' ) ;
        $copy = $this->work . '/copy.png' ;

        copy( $file , $copy ) ;

        $closed   = $this->photo( '101' , file : $copy ) ;
        $response = $this->send( $file , '102' ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertNotSame( $closed , self::json( $response )[ 'result' ][ '_key' ] ?? null , 'a record of its own' ) ;
        $this->assertCount( 2 , $this->records->records ) ;

        $this->enter( 'contribute' ) ;
        $this->send( $file , '100' ) ;

        $this->assertCount( 2 , $this->records->records , 'in the closed folder, its own record is found' ) ;
    }

    public function testAMediaRestoredNeverComesOutOfItsClosedFolder() :void
    {
        $key = $this->photo( '101' ) ;

        $this->assertSame( 404 , $this->ask( 'restore' , $key )->getStatusCode() ) ;

        $this->enter( 'manage' ) ;

        $this->assertSame( 204 , $this->ask( 'delete' , $key )->getStatusCode() ) ;

        $this->folderRecords->delete( [ Arango::VALUE => '101' ] ) ;

        $this->assertSame( 200 , $this->ask( 'restore' , $key )->getStatusCode() ) ;
        $this->assertSame( '100'     , $this->records->find( $key )[ Schema::IS_PART_OF ] ?? null , 'the closed folder, never the root' ) ;
        $this->assertSame( [ '100' ] , $this->records->find( $key )[ MediaProp::ANCESTORS ] ?? null ) ;
        $this->assertSame( '100'     , $this->records->find( $key )[ MediaProp::CLOSED_IN ] ?? null ) ;
    }

    public function testTheTrashIsReadUnderTheSameRule() :void
    {
        $init = [ Arango::CONDITIONS => [ 'doc.trashed != null' ] ] ;

        new ReflectionClass( MediasController::class )->getMethod( 'beforeModelCall' )->invokeArgs( $this->closed() , [ $this->request( 'GET' , '/medias/trash' ) , &$init ] ) ;

        $this->assertContains( 'doc.closedIn == null' , $init[ Arango::CONDITIONS ] ) ;
    }
}
