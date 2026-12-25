<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionProperty ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaMover ;
use oihana\api\medias\MediaShares ;
use oihana\arango\enums\Arango ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\UploadedFile ;

use tests\oihana\api\medias\MediaMoverModel ;
use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaSharesModel ;

/**
 * Tests of a catalogue that publishes its files as soon as they enter (`autoPublish`) in {@see MediasController} : a
 * file sent, a media moved, the right it asks for, and what a closed folder keeps.
 *
 * `icons` publishes at once ; `drafts` does not, and is not public. In `icons`, « Shapes » (100) is open, « Prices »
 * (101) is closed. The caller ({@see self::USER}) receives one of them with {@see self::share()}.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerAutoPublishTest extends MediasControllerTestCase
{
    /**
     * A caller who sends into both catalogues, and publishes in none.
     */
    private const array SENDER = [ 'catalogue.drafts' , 'manage.drafts' , 'upload.drafts' , 'catalogue.icons' , 'upload.icons' ] ;

    /**
     * A caller who publishes in `icons` too.
     */
    private const array PUBLISHER = [ ...self::SENDER , 'publish.icons' ] ;

    private MediaSharesModel $edges ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'icons'  , 'Icons'  , [ 'image/*' ] , 1048576 , public : true , maxPixels : 1000000 , duplicates : MediaDuplicates::REUSE , autoPublish : true ) ,
            new Catalogue( 'drafts' , 'Drafts' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , duplicates : MediaDuplicates::ALLOW ) ,
        ]) ;

        $this->folderRecords->add( 'Shapes' , 'icons' ) ;

        $prices = $this->folderRecords->add( 'Prices' , 'icons' ) ;

        $this->folderRecords->update( [ Arango::VALUE => $prices , Arango::DOC => [ MediaProp::CLOSED => true , MediaProp::CLOSED_IN => $prices ] ] ) ;

        $this->edges = new MediaSharesModel() ;
    }

    /**
     * The controller, with the shares and the way to another catalogue.
     *
     * @param list<string> $granted
     */
    private function wired( array $granted ) :MediasController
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

        new ReflectionProperty( MediasController::class , 'mover'      )->setValue( $controller , $mover ) ;
        new ReflectionProperty( MediasController::class , 'readShares' )->setValue( $controller , $shares ) ;

        return $controller ;
    }

    /**
     * Moves a media to `icons`.
     *
     * @param list<string> $granted
     */
    private function move( string $key , array $granted , ?string $folder = null ) :Response
    {
        $request  = $this->request( 'POST' , '/medias/' . $key . '/move' )->withParsedBody( [ 'catalogue' => 'icons' , ...( $folder === null ? [] : [ Schema::IS_PART_OF => $folder ] ) ] ) ;
        $response = $this->wired( $granted )->move( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * What is stored of the publication of a media : its date, and who published it.
     *
     * @return array{0: mixed, 1: mixed}
     */
    private function publication( string $key ) :array
    {
        $record = $this->records->find( $key ) ?? [] ;

        return [ $record[ Schema::DATE_PUBLISHED ] ?? null , $record[ MediaProp::PUBLISHED_BY ] ?? null ] ;
    }

    /**
     * Sends a file, and returns the response.
     *
     * @param list<string> $granted
     */
    private function send( string $file , array $granted , ?string $folder = null , string $catalogue = 'icons' ) :Response
    {
        $upload = $this->work . '/' . bin2hex( random_bytes( 4 ) ) . '.png' ;

        copy( $file , $upload ) ;

        $request = $this->request( 'POST' , '/medias' )
            ->withParsedBody( [ 'catalogue' => $catalogue , ...( $folder === null ? [] : [ Schema::IS_PART_OF => $folder ] ) ] )
            ->withUploadedFiles( [ 'file' => new UploadedFile( $upload , 'star.png' , 'image/png' , (int) filesize( $upload ) ) ] ) ;

        $response = $this->wired( $granted )->post( $request , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Shares a folder of `icons` with the caller, who may then send files into it.
     */
    private function share( string $folder ) :void
    {
        $this->edges->edges = [ '9001' =>
        [
            Schema::_KEY  => '9001' ,
            Schema::_FROM => 'medias_folders/' . $folder ,
            Schema::_TO   => 'users/' . self::USER ,
            'catalogue'   => 'icons' ,
            'role'        => 'contribute' ,
        ] ] ;
    }

    // ------------------------------------------------------------------ a file sent

    public function testAFileSentIsPublishedAtOnceByWhoSendsIt() :void
    {
        $response = $this->send( $this->png() , self::PUBLISHER ) ;

        $this->assertSame( 201 , $response->getStatusCode() , (string) $response->getBody() ) ;

        [ $date , $account ] = $this->publication( '1' ) ;

        $this->assertIsString( $date ) ;
        $this->assertSame( self::USER , $account ) ;
    }

    public function testWithoutTheRightToPublishNothingEnters() :void
    {
        $response = $this->send( $this->png() , self::SENDER ) ;

        $this->assertSame( 403 , $response->getStatusCode() ) ;
        $this->assertStringContainsString( 'publishing there is not allowed' , (string) $response->getBody() ) ;
        $this->assertSame( [] , $this->records->records ) ;
        $this->assertSame( [] , [ ...$this->storages->get( 'disk' )?->keys() ?? [] ] , 'no file is kept' ) ;
    }

    public function testACatalogueThatDoesNotPublishAtOnceAsksForNothingMore() :void
    {
        $this->assertSame( 201 , $this->send( $this->png() , self::SENDER , catalogue : 'drafts' )->getStatusCode() ) ;
        $this->assertSame( [ null , null ] , $this->publication( '1' ) ) ;
    }

    public function testAFileAlreadyThereKeepsItsRecordAsItIs() :void
    {
        $file = $this->png() ;

        $this->send( $file , self::PUBLISHER ) ;
        $this->records->update( [ Arango::VALUE => '1' , Arango::DOC => [ Schema::DATE_PUBLISHED => null , MediaProp::PUBLISHED_BY => null ] ] ) ;

        $this->assertSame( 200 , $this->send( $file , self::PUBLISHER )->getStatusCode() ) ;
        $this->assertSame( [ null , null ] , $this->publication( '1' ) , 'someone ended its publication : it stays so' ) ;
    }

    /**
     * A share opens the folder, it does not give the right to publish.
     */
    public function testASharedFolderAsksForTheRightToPublishToo() :void
    {
        $this->share( '100' ) ;

        $this->assertSame( 403 , $this->send( $this->png() , [] , '100' )->getStatusCode() ) ;
        $this->assertSame( [] , $this->records->records ) ;

        $this->assertSame( 201 , $this->send( $this->png() , [ 'publish.icons' ] , '100' )->getStatusCode() ) ;
        $this->assertIsString( $this->publication( '1' )[ 0 ] ) ;
    }

    public function testNothingIsPublishedInAClosedFolderAndNothingMoreIsAsked() :void
    {
        $this->share( '101' ) ;

        $this->assertSame( 201 , $this->send( $this->png() , [] , '101' )->getStatusCode() ) ;
        $this->assertSame( [ null , null ] , $this->publication( '1' ) ) ;
    }

    // ------------------------------------------------------------------ a media moved

    public function testAMediaMovedIsPublishedByWhoMovesIt() :void
    {
        $this->send( $this->png() , self::SENDER , catalogue : 'drafts' ) ;

        $refused = $this->move( '1' , self::SENDER ) ;

        $this->assertSame( 403 , $refused->getStatusCode() ) ;
        $this->assertSame( [ 'drafts' , null ] , [ $this->records->find( '1' )[ MediaProp::CATALOGUE ] ?? null , $this->publication( '1' )[ 0 ] ] , 'it stays' ) ;

        $moved = $this->move( '1' , self::PUBLISHER ) ;

        $this->assertSame( 200 , $moved->getStatusCode() , (string) $moved->getBody() ) ;
        $this->assertSame( 'icons' , $this->records->find( '1' )[ MediaProp::CATALOGUE ] ?? null ) ;

        [ $date , $account ] = $this->publication( '1' ) ;

        $this->assertIsString( $date ) ;
        $this->assertSame( self::USER , $account ) ;
    }

    public function testAMediaMovedToAClosedFolderIsNotPublished() :void
    {
        $this->send( $this->png() , self::SENDER , catalogue : 'drafts' ) ;
        $this->share( '101' ) ;

        $this->assertSame( 200 , $this->move( '1' , self::SENDER , '101' )->getStatusCode() ) ;
        $this->assertSame( '101' , $this->records->find( '1' )[ MediaProp::CLOSED_IN ] ?? null ) ;
        $this->assertSame( [ null , null ] , $this->publication( '1' ) ) ;
    }
}
