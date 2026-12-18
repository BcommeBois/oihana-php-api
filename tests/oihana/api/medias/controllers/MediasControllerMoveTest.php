<?php

namespace tests\oihana\api\medias\controllers ;

use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaMover ;
use oihana\arango\enums\Arango ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use ReflectionProperty ;

use tests\oihana\api\medias\MediaMoverModel ;

/**
 * Tests of {@see MediasController::move()} : `POST /medias/{id}/move`.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerMoveTest extends MediasControllerTestCase
{
    /**
     * The capabilities of a caller who manages the invoices and sends into the datasheets.
     */
    private const array MOVER = [ 'catalogue.invoices' , 'manage.invoices' , 'catalogue.datasheets' , 'upload.datasheets' ] ;

    /**
     * Asks the controller to move a media, and returns its response.
     *
     * @param list<string>         $granted The capabilities of the caller.
     * @param array<string, mixed> $body    The body of the request.
     */
    private function move( array $granted , string $key , array $body ) :Response
    {
        $controller = $this->controller( $granted ) ;

        new ReflectionProperty( MediasController::class , 'mover' )->setValue
        (
            $controller ,
            new MediaMover( $this->catalogues , new MediaMoverModel( $this->records ) , new MediaFolders( $this->folderRecords , $this->records ) )
        ) ;

        $response = $controller->move( $this->request( 'POST' , '/medias/' . $key . '/move' )->withParsedBody( $body ) , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Writes a record, and gives its key.
     */
    private function record( string $catalogue , string $file ) :string
    {
        $record = $this->recorder()->record( $catalogue , $file , MediaProvenance::UPLOADED , [ Schema::NAME => 'Notice' ] ) ;

        $this->assertIsObject( $record ) ;

        $key = $record->{ Schema::_KEY } ?? null ;

        $this->assertIsString( $key ) ;

        return $key ;
    }

    public function testACallerWhoManagesTheSourceAndSendsIntoTheTargetMovesTheMedia() :void
    {
        $key    = $this->record( 'invoices' , $this->pdf() ) ;
        $folder = $this->folderRecords->add( 'Notices' , 'datasheets' ) ;

        $response = $this->move( self::MOVER , $key , [ MediaProp::CATALOGUE => 'datasheets' , Schema::IS_PART_OF => $folder ] ) ;
        $record   = $this->records->find( $key ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( 'datasheets' , $record[ MediaProp::CATALOGUE ] ?? null ) ;
        $this->assertSame( $folder , $record[ Schema::IS_PART_OF ] ?? null ) ;
        $this->assertSame( $key , self::json( $response )[ 'result' ][ Schema::_KEY ] ?? null , 'the same record' ) ;
    }

    public function testWithoutEitherCapabilityTheMediaStays() :void
    {
        $key = $this->record( 'invoices' , $this->pdf() ) ;

        $this->assertSame( 403 , $this->move( [ 'catalogue.invoices' , 'upload.datasheets' ] , $key , [ MediaProp::CATALOGUE => 'datasheets' ] )->getStatusCode() , 'without manage.invoices' ) ;
        $this->assertSame( 403 , $this->move( [ 'catalogue.invoices' , 'manage.invoices' ] , $key , [ MediaProp::CATALOGUE => 'datasheets' ] )->getStatusCode() , 'without upload.datasheets' ) ;
        $this->assertSame( 404 , $this->move( self::MOVER , '999' , [ MediaProp::CATALOGUE => 'datasheets' ] )->getStatusCode() ) ;
        $this->assertSame( 'invoices' , $this->records->find( $key )[ MediaProp::CATALOGUE ] ?? null ) ;
    }

    public function testTheBodyNamesTheTarget() :void
    {
        $key = $this->record( 'invoices' , $this->pdf() ) ;

        $this->assertSame( 422 , $this->move( self::MOVER , $key , [] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->move( self::MOVER , $key , [ MediaProp::CATALOGUE => 'datasheets' , Schema::IS_PART_OF => 7 ] )->getStatusCode() ) ;
    }

    public function testARefusalGivesTheStatusAndTheReasonOfASending() :void
    {
        $key = $this->record( 'invoices' , $this->pdf() ) ;

        $same = $this->move( [ ...self::MOVER , 'upload.invoices' ] , $key , [ MediaProp::CATALOGUE => 'invoices' ] ) ;
        $type = $this->move( [ ...self::MOVER , 'upload.posters' ] , $key , [ MediaProp::CATALOGUE => 'posters' ] ) ;

        $this->assertSame( [ 422 , MediaRejection::SAME_CATALOGUE   ] , [ $same->getStatusCode() , self::json( $same )[ 'reason' ] ?? null ] ) ;
        $this->assertSame( [ 415 , MediaRejection::TYPE_NOT_ALLOWED ] , [ $type->getStatusCode() , self::json( $type )[ 'reason' ] ?? null ] ) ;
    }

    public function testAFolderOfAnotherCatalogueIsRefusedAsForASending() :void
    {
        $key    = $this->record( 'invoices' , $this->pdf() ) ;
        $folder = $this->folderRecords->add( 'Old' , 'invoices' ) ;

        $response = $this->move( self::MOVER , $key , [ MediaProp::CATALOGUE => 'datasheets' , Schema::IS_PART_OF => $folder ] ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
        $this->assertArrayNotHasKey( 'reason' , self::json( $response ) ) ;
        $this->assertSame( 'invoices' , $this->records->find( $key )[ MediaProp::CATALOGUE ] ?? null ) ;
    }

    public function testAMediaOfTheTrashDoesNotMove() :void
    {
        $key = $this->record( 'invoices' , $this->pdf() ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::TRASHED => '2027-03-05T10:00:00Z' ] ] ) ;

        $this->assertSame( 404 , $this->move( self::MOVER , $key , [ MediaProp::CATALOGUE => 'datasheets' ] )->getStatusCode() ) ;
    }
}
