<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionMethod ;
use stdClass ;

use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaPhotoData ;
use oihana\api\medias\enums\MediaPhotoRule ;
use oihana\api\medias\enums\MediaUploadField ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\UploadedFile ;

use tests\oihana\api\medias\PhotoFixtureTrait ;

use xyz\oihana\schema\medias\ImageObject ;

/**
 * Tests of what {@see MediasController} does with the data a photo tells of itself : the choices of the form
 * (`photoData`), and the position, read only with `FIELDS:location.read`.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerPhotoDataTest extends MediasControllerTestCase
{
    use PhotoFixtureTrait ;

    /**
     * The capability that reads the position.
     */
    private const string LOCATION_READ = 'FIELDS:location.read' ;

    /**
     * Sends the photo of a phone into the posters, and returns the response.
     *
     * @param list<string>  $granted The capabilities of the caller, `upload.posters` added.
     * @param mixed         $choices The choices of the form on the data of the photo.
     */
    private function send( array $granted , mixed $choices ) :Response
    {
        $file    = self::phonePhoto( $this->work ) ;
        $request = $this->request( 'POST' , '/medias' )
                        ->withParsedBody( [ MediaUploadField::CATALOGUE => 'posters' , MediaUploadField::PHOTO_DATA => $choices ] )
                        ->withUploadedFiles( [ MediaUploadField::FILE => new UploadedFile( $file , 'photo.jpg' , 'image/jpeg' , (int) filesize( $file ) , UPLOAD_ERR_OK ) ] ) ;

        $response = $this->controller( [ 'upload.posters' , ...$granted ] )->post( $request , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    public function testTheFormKeepsThePositionWhichOnlyItsReadersRead() :void
    {
        $response = $this->send( [ self::LOCATION_READ ] , [ MediaPhotoData::LOCATION => MediaPhotoRule::KEEP ] ) ;
        $result   = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertSame( [ Schema::GEO => [ Schema::LATITUDE => 43.6 , Schema::LONGITUDE => 1.45 , Schema::ELEVATION => 146 ] ] , $result[ Schema::CONTENT_LOCATION ] ?? null ) ;
        $this->assertSame( 'Façade nord' , $result[ Schema::CAPTION ] ?? null ) ;
    }

    public function testWithoutTheCapabilityTheRecordIsReadWithoutItsPosition() :void
    {
        $response = $this->send( [] , [ MediaPhotoData::LOCATION => MediaPhotoRule::KEEP ] ) ;
        $result   = self::json( $response )[ 'result' ] ?? null ;
        $record   = end( $this->records->records ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertArrayNotHasKey( Schema::CONTENT_LOCATION , $result ) ;
        $this->assertArrayHasKey( Schema::EXIF_DATA , $result ) ;
        $this->assertIsArray( $record ) ;
        $this->assertArrayHasKey( Schema::CONTENT_LOCATION , $record , 'kept, only hidden' ) ;
    }

    public function testEveryReadingHidesThePositionFromWhoCannotReadIt() :void
    {
        $located = static fn() :stdClass => (object) [ Schema::NAME => 'Facade' , Schema::CONTENT_LOCATION => [ Schema::GEO => [ Schema::LATITUDE => 1.0 , Schema::LONGITUDE => 2.0 ] ] ] ;

        $after = new ReflectionMethod( MediasController::class , 'afterModelCall' ) ;
        $init  = [] ;

        $list = [ $located() , $located() , (object) [ Schema::NAME => 'Plain' ] ] ;
        $after->invokeArgs( $this->controller() , [ $this->request( 'GET' , '/medias' ) , &$init , &$list ] ) ;

        $this->assertSame( [ [ Schema::NAME => 'Facade' ] , [ Schema::NAME => 'Facade' ] , [ Schema::NAME => 'Plain' ] ] , array_map( get_object_vars( ... ) , $list ) ) ;

        $one = $located() ;
        $after->invokeArgs( $this->controller() , [ $this->request( 'GET' , '/medias/1' , null ) , &$init , &$one ] ) ;

        $this->assertObjectNotHasProperty( Schema::CONTENT_LOCATION , $one , 'never without an authenticated user' ) ;

        $kept = $located() ;
        $after->invokeArgs( $this->controller( [ self::LOCATION_READ ] ) , [ $this->request( 'GET' , '/medias/1' ) , &$init , &$kept ] ) ;

        $this->assertObjectHasProperty( Schema::CONTENT_LOCATION , $kept ) ;
    }

    public function testAMediaOfItsClassIsReadWithoutItsPositionToo() :void
    {
        $position = [ Schema::GEO => [ Schema::LATITUDE => 1.0 , Schema::LONGITUDE => 2.0 ] ] ;

        $after = new ReflectionMethod( MediasController::class , 'afterModelCall' ) ;
        $init  = [] ;

        $list = [ new ImageObject( [ Schema::NAME => 'Facade' , Schema::CONTENT_LOCATION => $position ] ) , new ImageObject( [ Schema::NAME => 'Inside' , Schema::CONTENT_LOCATION => null ] ) , new ImageObject( [ Schema::NAME => 'Plain' ] ) ] ;
        $after->invokeArgs( $this->controller() , [ $this->request( 'GET' , '/medias' ) , &$init , &$list ] ) ;

        foreach ( $list as $media )
        {
            $this->assertArrayNotHasKey( Schema::CONTENT_LOCATION , $media->jsonSerialize() ) ;
        }

        $kept = new ImageObject( [ Schema::CONTENT_LOCATION => $position ] ) ;
        $after->invokeArgs( $this->controller( [ self::LOCATION_READ ] ) , [ $this->request( 'GET' , '/medias/1' ) , &$init , &$kept ] ) ;

        $this->assertSame( $position , $kept->jsonSerialize()[ Schema::CONTENT_LOCATION ] ?? null ) ;
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unreadableChoices() :array
    {
        return
        [
            'a text'          => [ MediaPhotoRule::KEEP ] ,
            'an unknown data' => [ [ 'heartbeat' => MediaPhotoRule::KEEP ] ] ,
            'ask'             => [ [ MediaPhotoData::LOCATION => MediaPhotoRule::ASK ] ] ,
        ] ;
    }

    #[DataProvider( 'unreadableChoices' )]
    public function testAnUnreadableChoiceIsRefused( mixed $choices ) :void
    {
        $this->assertSame( 422 , $this->send( [] , $choices )->getStatusCode() ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }
}
