<?php

namespace tests\oihana\api\medias\controllers ;

use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\UploadedFile ;

/**
 * Tests of the folder of a media, `isPartOf`, in {@see MediasController} : sent with the file, changed, and given up
 * when the media comes back from the trash and its folder is gone. Its path, `ancestors`, follows it.
 *
 * The folders : « Decks » (100) in `posters`, « Sheets » (101) in `datasheets`.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerFolderTest extends MediasControllerTestCase
{
    /**
     * The capabilities of a manager of the posters.
     */
    private const array MANAGER = [ 'catalogue.posters' , 'manage.posters' , 'upload.posters' ] ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->folderRecords->add( 'Decks'  , 'posters'    ) ;
        $this->folderRecords->add( 'Sheets' , 'datasheets' ) ;
    }

    /**
     * Asks a method of the controller about a media, and returns its response.
     *
     * @param array<string, mixed>|null $body The body of the request.
     */
    private function ask( string $method , string $key , ?array $body = null ) :Response
    {
        $request = $this->request( 'POST' , '/medias/' . $key ) ;

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $response = $this->controller( self::MANAGER )->{ $method }( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Records a picture of the posters, and returns the key of its record.
     */
    private function record( ?string $folder = null ) :string
    {
        $fields = $folder === null ? [] : [ Schema::IS_PART_OF => $folder ] ;
        $record = $this->recorder()->record( 'posters' , $this->png() , MediaProvenance::UPLOADED , $fields ) ;

        $this->assertIsObject( $record ) ;

        $key = $record->{ Schema::_KEY } ?? null ;

        $this->assertIsString( $key ) ;

        return $key ;
    }

    /**
     * Sends a picture of the posters.
     *
     * @param array<string, mixed> $form The fields of the form.
     */
    private function send( array $form ) :Response
    {
        $file    = $this->png() ;
        $request = $this->request( 'POST' , '/medias' )->withParsedBody( [ 'catalogue' => 'posters' , ...$form ] )->withUploadedFiles
        ([
            'file' => new UploadedFile( $file , basename( $file ) , 'image/png' , (int) filesize( $file ) ) ,
        ]) ;

        $response = $this->controller( self::MANAGER )->post( $request , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    public function testAFileIsSentIntoAFolderOfItsCatalogue() :void
    {
        $response = $this->send( [ Schema::IS_PART_OF => '100' ] ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertSame( '100' , $this->records->find( '1' )[ Schema::IS_PART_OF ] ?? null ) ;
        $this->assertSame( [ '100' ] , $this->records->find( '1' )[ MediaProp::ANCESTORS ] ?? null ) ;
    }

    public function testAFileSentDeepKeepsItsWholePath() :void
    {
        $pine = $this->folderRecords->add( 'Pine' , 'posters' , '100' ) ;

        $this->assertSame( 201 , $this->send( [ Schema::IS_PART_OF => $pine ] )->getStatusCode() ) ;
        $this->assertSame( [ '100' , $pine ] , $this->records->find( '1' )[ MediaProp::ANCESTORS ] ?? null ) ;
    }

    public function testAFileIsNeverSentIntoAFolderOfAnotherCatalogueOrOneThatIsNot() :void
    {
        $this->assertRefused( 422 , 'foreignFolder' , $this->send( [ Schema::IS_PART_OF => '101' ] ) ) ;
        $this->assertRefused( 422 , 'foreignFolder' , $this->send( [ Schema::IS_PART_OF => '999' ] ) ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    public function testAFileSentWithAnEmptyFolderLiesAtTheRoot() :void
    {
        $this->assertSame( 201 , $this->send( [ Schema::IS_PART_OF => '' ] )->getStatusCode() ) ;
        $this->assertNull( $this->records->find( '1' )[ Schema::IS_PART_OF ] ?? null ) ;
        $this->assertSame( [] , $this->records->find( '1' )[ MediaProp::ANCESTORS ] ?? null , 'the root' ) ;
    }

    public function testAMediaMovesToAFolderAndBackToTheRoot() :void
    {
        $key = $this->record() ;

        $this->assertSame( 200 , $this->ask( 'patch' , $key , [ Schema::IS_PART_OF => '100' ] )->getStatusCode() ) ;
        $this->assertSame( '100' , $this->records->find( $key )[ Schema::IS_PART_OF ] ?? null ) ;
        $this->assertSame( [ '100' ] , $this->records->find( $key )[ MediaProp::ANCESTORS ] ?? null ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , $key , [ Schema::IS_PART_OF => null ] )->getStatusCode() ) ;
        $this->assertNull( $this->records->find( $key )[ Schema::IS_PART_OF ] ?? null ) ;
        $this->assertSame( [] , $this->records->find( $key )[ MediaProp::ANCESTORS ] ?? null ) ;
    }

    public function testAMediaNeverMovesToAFolderOfAnotherCatalogue() :void
    {
        $key = $this->record() ;

        $this->assertRefused( 422 , 'foreignFolder' , $this->ask( 'patch' , $key , [ Schema::IS_PART_OF => '101' ] ) ) ;
        $this->assertNull( $this->records->find( $key )[ Schema::IS_PART_OF ] ?? null ) ;
    }

    public function testARestoredMediaKeepsAFolderStillThere() :void
    {
        $key = $this->record( '100' ) ;

        $this->ask( 'delete'  , $key ) ;
        $this->ask( 'restore' , $key ) ;

        $this->assertSame( '100' , $this->records->find( $key )[ Schema::IS_PART_OF ] ?? null ) ;
    }

    public function testARestoredMediaWhoseFolderIsGoneGoesBackToTheRoot() :void
    {
        $key = $this->record( '100' ) ;

        $this->ask( 'delete' , $key ) ;

        $this->folderRecords->folders = array_values( array_filter( $this->folderRecords->folders , fn( array $folder ) :bool => $folder[ Schema::_KEY ] !== '100' ) ) ;

        $this->assertSame( 200 , $this->ask( 'restore' , $key )->getStatusCode() ) ;
        $this->assertNull( $this->records->find( $key )[ Schema::IS_PART_OF ] ?? null ) ;
        $this->assertSame( [] , $this->records->find( $key )[ MediaProp::ANCESTORS ] ?? null ) ;
    }
}
