<?php

namespace tests\oihana\api\medias\controllers ;

use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\Storages ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

/**
 * Tests of {@see MediasController::content()} : the file of a media, under the rule of reading.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerContentTest extends MediasControllerTestCase
{
    /**
     * Records a file through the way in, and returns the key of its record.
     *
     * @param array<string, mixed> $fields
     */
    private function record( string $catalogue , string $file , array $fields = [] ) :string
    {
        $record = $this->recorder()->record( $catalogue , $file , MediaProvenance::UPLOADED , $fields ) ;

        $this->assertIsObject( $record ) ;

        $key = $record->{ Schema::_KEY } ?? null ;

        $this->assertIsString( $key ) ;

        return $key ;
    }

    /**
     * Asks the content of a media.
     *
     * @param list<string>          $granted The capabilities of the caller.
     * @param array<string, string> $headers The headers of the request.
     */
    private function content( array $granted , string $key , array $headers = [] ) :Response
    {
        $request = $this->request( 'GET' , '/medias/' . $key . '/content' ) ;

        foreach ( $headers as $name => $value )
        {
            $request = $request->withHeader( $name , $value ) ;
        }

        $response = $this->controller( $granted )->content( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    public function testTheFileIsSentWithItsRecordedTypeItsHashAndItsName() :void
    {
        $file = $this->png() ;
        $key  = $this->record( 'posters' , $file , [ Schema::NAME => 'Spring fair' ] ) ;

        $response = $this->content( [ 'catalogue.posters' ] , $key ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( 'image/png'                                  , $response->getHeaderLine( 'Content-Type'  ) ) ;
        $this->assertSame( '"' . hash_file( 'sha256' , $file ) . '"'    , $response->getHeaderLine( 'ETag'          ) ) ;
        $this->assertSame( 'private, no-cache'                          , $response->getHeaderLine( 'Cache-Control' ) ) ;
        $this->assertSame( 'bytes'                                      , $response->getHeaderLine( 'Accept-Ranges' ) ) ;
        $this->assertStringStartsWith( 'inline; filename="Spring fair.png"' , $response->getHeaderLine( 'Content-Disposition' ) ) ;
        $this->assertSame( file_get_contents( $file ) , (string) $response->getBody() ) ;
    }

    public function testARangeSendsASliceOfTheFile() :void
    {
        $file = $this->pdf( str_repeat( 'x' , 100 ) ) ;
        $key  = $this->record( 'invoices' , $file ) ;

        $response = $this->content( [ 'catalogue.invoices' ] , $key , [ 'Range' => 'bytes=0-7' ] ) ;

        $this->assertSame( 206 , $response->getStatusCode() ) ;
        $this->assertSame( '%PDF-1.4' , (string) $response->getBody() ) ;
        $this->assertSame( 'application/pdf' , $response->getHeaderLine( 'Content-Type' ) ) ;
        $this->assertStringStartsWith( 'inline; filename="' . $key . '.pdf"' , $response->getHeaderLine( 'Content-Disposition' ) ) ;
    }

    public function testTheHashTheClientHoldsAnswersNotModified() :void
    {
        $file = $this->png() ;
        $key  = $this->record( 'posters' , $file ) ;
        $etag = '"' . hash_file( 'sha256' , $file ) . '"' ;

        $response = $this->content( [ 'catalogue.posters' ] , $key , [ 'If-None-Match' => $etag ] ) ;

        $this->assertSame( 304 , $response->getStatusCode() ) ;
        $this->assertSame( $etag , $response->getHeaderLine( 'ETag' ) ) ;
        $this->assertSame( 'private, no-cache' , $response->getHeaderLine( 'Cache-Control' ) ) ;
        $this->assertSame( '' , (string) $response->getBody() ) ;
    }

    public function testAMediaOfACatalogueTheCallerCannotReadAnswersAsOneThatDoesNotExist() :void
    {
        $key = $this->record( 'posters' , $this->png() ) ;

        $hidden  = $this->content( [ 'catalogue.invoices' , 'upload.posters' ] , $key ) ;
        $missing = $this->content( [ 'catalogue.posters' ] , '999' ) ;

        $this->assertSame( 404 , $hidden->getStatusCode()  ) ;
        $this->assertSame( 404 , $missing->getStatusCode() ) ;
        $this->assertSame( self::json( $missing )[ 'message' ] ?? null , self::json( $hidden )[ 'message' ] ?? null ) ;
    }

    public function testAMediaWhoseFileTheApiDoesNotKeepHasNoContent() :void
    {
        $key = $this->record( 'posters' , $this->png() ) ;

        $this->records->records[ 0 ][ 'nature' ] = 'remote' ;

        $this->assertSame( 404 , $this->content( [ 'catalogue.posters' ] , $key )->getStatusCode() ) ;
    }

    public function testAFileMissingInItsStorageIsAFailure() :void
    {
        $file = $this->png() ;
        $key  = $this->record( 'posters' , $file ) ;

        new DiskStorage( $this->root )->delete( (string) hash_file( 'sha256' , $file ) ) ;

        $response = $this->content( [ 'catalogue.posters' ] , $key ) ;

        $this->assertSame( 500 , $response->getStatusCode() ) ;
        $this->assertStringNotContainsString( $this->root , (string) $response->getBody() , 'the path of the storage never reaches the client' ) ;
    }

    public function testAFileWhoseStorageCannotBeReadIsUnavailable() :void
    {
        $key = $this->record( 'posters' , $this->png() ) ;

        $this->storages = new Storages( unreadable : [ 'disk' => 'The storage "disk" names a driver it does not know : "cloud".' ] ) ;

        $response = $this->content( [ 'catalogue.posters' ] , $key ) ;

        $this->assertSame( 503 , $response->getStatusCode() ) ;
        $this->assertStringNotContainsString( 'cloud' , (string) $response->getBody() , 'why stays in the diagnosis' ) ;
    }
}
