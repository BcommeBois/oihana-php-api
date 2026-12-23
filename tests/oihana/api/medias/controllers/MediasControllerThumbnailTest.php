<?php

namespace tests\oihana\api\medias\controllers ;

use Imagick ;
use LogicException ;
use ReflectionProperty ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaLinks ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\MediaThumbnailer ;
use oihana\api\medias\Storages ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Arango ;
use oihana\files\enums\ImageFit ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\UploadedFile ;

use tests\oihana\api\medias\MediaCopiesModel ;

/**
 * Tests of the picture kept with a media that is not an image, in {@see MediasController} : sent with the file, given or
 * taken away afterwards, and read in the sizes of its catalogue — never in place of the file.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerThumbnailTest extends MediasControllerTestCase
{
    /**
     * What a manager of the catalogue `files` holds.
     */
    private const array MANAGER = [ 'catalogue.files' , 'manage.files' , 'upload.files' ] ;

    /**
     * The address of the public route.
     */
    private const string PUBLIC_URL = 'https://api.example.org/files' ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $cache = dirname( $this->root ) . '/copies' ;

        mkdir( $cache , 0700 , true ) ;

        $sizes = [ new MediaSize( 'thumb' , 8 , 8 , ImageFit::COVER ) , new MediaSize( 'large' , 16 ) ] ;

        $this->catalogues = new Catalogues
        ([
            new Catalogue( 'files'  , 'Files'  , [ 'application/pdf' , 'image/*' ] , 1048576 , public : true , maxPixels : 1000000 , duplicates : MediaDuplicates::REUSE , sizes : $sizes ) ,
            new Catalogue( 'plain'  , 'Plain'  , [ 'application/pdf' ]             , 1048576 ) ,
        ]) ;

        $this->storages = new Storages( [ 'disk' => new DiskStorage( $this->root ) ] , [ 'disk' => new DiskStorage( $cache ) ] ) ;
    }

    /**
     * The controller, with the copies, the public route, the links and the keeper of the pictures.
     *
     * @param list<string> $granted
     */
    private function complete( array $granted = self::MANAGER ) :MediasController
    {
        $controller = $this->controller( $granted ) ;

        $options =
        [
            'copier'      => new MediaCopier( $this->catalogues , $this->storages , new MediaCopiesModel() , temporary : $this->work ) ,
            'links'       => new MediaLinks( 'a-fictitious-secret' ) ,
            'publicUrl'   => self::PUBLIC_URL ,
            'thumbnailer' => new MediaThumbnailer( $this->storages ) ,
        ] ;

        foreach ( $options as $name => $value )
        {
            new ReflectionProperty( MediasController::class , $name )->setValue( $controller , $value ) ;
        }

        return $controller ;
    }

    /**
     * Asks the file of a media, or a copy.
     *
     * @param list<string> $granted
     */
    private function content( string $key , ?string $size = null , array $granted = self::MANAGER ) :Response
    {
        $request  = $this->request( 'GET' , '/medias/' . $key . '/content' )->withQueryParams( $size === null ? [] : [ 'size' => $size ] ) ;
        $response = $this->complete( $granted )->content( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * The hashes in the storage of the files, sorted.
     *
     * @return list<string>
     */
    private function files() :array
    {
        $files = iterator_to_array( new DiskStorage( $this->root )->keys() , false ) ;

        sort( $files ) ;

        return $files ;
    }

    /**
     * The hash of the picture of a media ; null for none.
     */
    private function pictureOf( string $key ) :?string
    {
        $entries = array_values( array_filter( $this->companions( $key ) , static fn( array $entry ) :bool => ( $entry[ 'role' ] ?? null ) === 'thumbnail' ) ) ;

        $this->assertLessThan( 2 , count( $entries ) , 'one picture at most' ) ;

        $sha256 = $entries[ 0 ][ 'sha256' ] ?? null ;

        return is_string( $sha256 ) ? $sha256 : null ;
    }

    /**
     * The files kept with a media, as its record writes them.
     *
     * @return list<array<mixed>>
     */
    private function companions( string $key ) :array
    {
        return array_values( array_filter( (array) ( $this->records->find( $key )[ MediaProp::COMPANIONS ] ?? [] ) , is_array( ... ) ) ) ;
    }

    /**
     * The key of a record served.
     *
     * @param array<mixed> $result
     */
    private static function keyOf( array $result ) :string
    {
        $key = $result[ Schema::_KEY ] ?? null ;

        self::assertIsString( $key ) ;

        return $key ;
    }

    /**
     * The record of a response.
     *
     * @return array<mixed>
     */
    private static function served( Response $response ) :array
    {
        $result = self::json( $response )[ 'result' ] ?? null ;

        self::assertIsArray( $result ) ;

        return $result ;
    }

    /**
     * Sends a file with its picture, and returns the response.
     *
     * @param array<string, mixed> $form
     */
    private function send( string $file , ?string $thumbnail , array $form = [ 'catalogue' => 'files' ] , int $error = UPLOAD_ERR_OK ) :Response
    {
        $files = [ 'file' => self::upload( $file ) , ...( $thumbnail === null ? [] : [ 'thumbnail' => self::upload( $thumbnail , $error ) ] ) ] ;

        $request  = $this->request( 'POST' , '/medias' )->withParsedBody( $form )->withUploadedFiles( $files ) ;
        $response = $this->complete( [ ...self::MANAGER , 'upload.plain' ] )->post( $request , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Sends a file, and returns the key of its record.
     */
    private function sent( string $file , ?string $thumbnail = null ) :string
    {
        $response = $this->send( $file , $thumbnail ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;

        return self::keyOf( self::served( $response ) ) ;
    }

    /**
     * Gives a media its picture.
     *
     * @param list<string> $granted
     */
    private function give( string $key , ?string $thumbnail , array $granted = self::MANAGER , int $error = UPLOAD_ERR_OK ) :Response
    {
        $request = $this->request( 'POST' , '/medias/' . $key . '/thumbnail' ) ;

        if ( $thumbnail !== null )
        {
            $request = $request->withUploadedFiles( [ 'thumbnail' => self::upload( $thumbnail , $error ) ] ) ;
        }

        $response = $this->complete( $granted )->postThumbnail( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Takes away the picture of a media.
     *
     * @param list<string> $granted
     */
    private function takeAway( string $key , array $granted = self::MANAGER ) :Response
    {
        $response = $this->complete( $granted )->deleteThumbnail( $this->request( 'DELETE' , '/medias/' . $key . '/thumbnail' ) , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * The temporary files left behind.
     *
     * @return list<string>
     */
    private static function temporaries() :array
    {
        return glob( sys_get_temp_dir() . '/{uploaded,media-thumbnail-}*' , GLOB_BRACE ) ?: [] ;
    }

    /**
     * A file as a form sends it.
     */
    private static function upload( string $file , int $error = UPLOAD_ERR_OK ) :UploadedFile
    {
        return new UploadedFile( $file , basename( $file ) , 'application/octet-stream' , (int) filesize( $file ) , $error ) ;
    }

    // ------------------------------------------------------------------ with the file

    public function testAFileEntersWithItsPictureWhichIsNeverServedAsItIs() :void
    {
        $before = self::temporaries() ;
        $pdf    = $this->pdf() ;
        $sha256 = (string) hash_file( 'sha256' , $pdf ) ;

        $response = $this->send( $pdf , $this->png() ) ;
        $result   = self::served( $response ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertSame( [ $sha256 , 'application/pdf' ] , [ $result[ 'sha256' ] , $result[ 'encodingFormat' ] ] ) ;
        $this->assertArrayNotHasKey( 'companions' , $result ) ;

        $companions = $this->companions( self::keyOf( $result ) ) ;

        $this->assertSame( [ 'role' , 'sha256' , 'encodingFormat' , 'contentSize' , 'width' , 'height' ] , array_keys( $companions[ 0 ] ?? [] ) ) ;
        $this->assertSame( [ 'image/webp' , 20 , 10 ] , [ $companions[ 0 ][ 'encodingFormat' ] ?? null , $companions[ 0 ][ 'width' ] ?? null , $companions[ 0 ][ 'height' ] ?? null ] ) ;
        $this->assertCount( 2 , $this->files() ) ;
        $this->assertContains( $companions[ 0 ][ 'sha256' ] ?? null , $this->files() ) ;
        $this->assertSame( $before , self::temporaries() ) ;
    }

    public function testAFileEntersWithoutAPicture() :void
    {
        $this->assertArrayNotHasKey( MediaProp::COMPANIONS , (array) $this->records->find( $this->sent( $this->pdf() ) ) ) ;
        $this->assertSame( 201 , $this->send( $this->pdf( 'other' ) , $this->png() , error : UPLOAD_ERR_NO_FILE )->getStatusCode() , 'a field left empty' ) ;
    }

    public function testAPictureThatCannotBeUsedRefusesTheFileToo() :void
    {
        $before = self::temporaries() ;

        $unread   = $this->send( $this->pdf() , $this->pdf( 'not a picture' ) ) ;
        $tooLarge = $this->send( $this->pdf() , $this->png() , error : UPLOAD_ERR_INI_SIZE ) ;

        $this->assertSame( [ 422 , 'thumbnail' ] , [ $unread->getStatusCode() , self::json( $unread )[ 'reason' ] ?? null ] ) ;
        $this->assertSame( 413 , $tooLarge->getStatusCode() ) ;
        $this->assertSame( [ [] , [] ] , [ $this->files() , $this->records->records ] ) ;
        $this->assertSame( $before , self::temporaries() ) ;
    }

    public function testThePictureOfAnImageIsLeftAside() :void
    {
        $key = $this->sent( $this->png() , $this->pdf() ) ;

        $this->assertArrayNotHasKey( MediaProp::COMPANIONS , (array) $this->records->find( $key ) ) ;
        $this->assertCount( 1 , $this->files() ) ;
    }

    public function testARecordAnsweredAgainKeepsItsPicture() :void
    {
        $pdf   = $this->pdf() ;
        $again = $this->work . '/again.pdf' ;

        copy( $pdf , $again ) ;

        $key     = $this->sent( $pdf , $this->png() ) ;
        $picture = $this->pictureOf( $key ) ;

        $this->assertSame( 200 , $this->send( $again , $this->png( 'red' ) )->getStatusCode() ) ;
        $this->assertSame( $picture , $this->pictureOf( $key ) ) ;
        $this->assertCount( 2 , $this->files() ) ;
    }

    // ------------------------------------------------------------------ read

    public function testTheCopiesAreThoseOfThePictureAndTheFileStaysItself() :void
    {
        $pdf  = $this->pdf() ;
        $body = (string) file_get_contents( $pdf ) ;
        $key  = $this->sent( $pdf , $this->png() ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ Schema::NAME => 'quote.pdf' ] ] ) ;

        $file = $this->content( $key ) ;
        $copy = $this->content( $key , 'large' ) ;

        $this->assertSame( [ 200 , 'application/pdf' , $body ] , [ $file->getStatusCode() , $file->getHeaderLine( 'Content-Type' ) , (string) $file->getBody() ] , 'without the right to the originals' ) ;
        $this->assertSame( [ 200 , 'image/webp' ] , [ $copy->getStatusCode() , $copy->getHeaderLine( 'Content-Type' ) ] ) ;
        $this->assertStringStartsWith( 'inline; filename="quote.webp"' , $copy->getHeaderLine( 'Content-Disposition' ) ) ;

        $image = new Imagick() ;
        $image->readImageBlob( (string) $copy->getBody() ) ;

        $this->assertSame( [ 16 , 8 ] , [ $image->getImageWidth() , $image->getImageHeight() ] ) ;
    }

    public function testTheAddressOfACopyFollowsThePicture() :void
    {
        $key = $this->sent( $this->pdf() , $this->png() ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ Schema::CONTENT_URL => 'https://api.example.org/medias/1/content' ] ] ) ;

        $address = function( Response $response ) :string
        {
            $urls = array_column( (array) ( self::served( $response )[ 'thumbnail' ] ?? [] ) , 'contentUrl' , 'name' ) ;

            $this->assertSame( [ 'thumb' , 'large' ] , array_keys( $urls ) ) ;
            $this->assertIsString( $urls[ 'thumb' ] ) ;

            return $urls[ 'thumb' ] ;
        } ;

        $red  = $address( $this->give( $key , $this->png( 'red' ) ) ) ;
        $blue = $address( $this->give( $key , $this->png( 'blue' ) ) ) ;

        $this->assertNotSame( $red , $blue ) ;

        parse_str( (string) parse_url( $blue , PHP_URL_QUERY ) , $query ) ;

        $request  = $this->request( 'GET' , '/medias/' . $key . '/content' )->withQueryParams( $query ) ;
        $response = $this->complete()->content( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 'private, max-age=31536000, immutable' , $response->getHeaderLine( 'Cache-Control' ) , 'the version is that of the picture' ) ;
    }

    public function testAPublishedFileAndItsCopiesAreReadWithoutAToken() :void
    {
        $key  = $this->sent( $this->pdf() , $this->png() ) ;
        $read = function( array $query ) use ( $key ) :Response
        {
            $response = $this->complete()->file( $this->request( 'GET' , '/files/' . $key , null )->withQueryParams( $query ) , $this->response() , [ 'id' => $key ] ) ;

            $this->assertInstanceOf( Response::class , $response ) ;

            return $response ;
        } ;

        $this->assertSame( 404 , $read( [ 'size' => 'thumb' ] )->getStatusCode() , 'not published' ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ Schema::DATE_PUBLISHED => '2026-01-02T10:00:00Z' ] ] ) ;

        $this->assertSame( 'image/webp'      , $read( [ 'size' => 'thumb' ] )->getHeaderLine( 'Content-Type' ) ) ;
        $this->assertSame( 'application/pdf' , $read( [] )->getHeaderLine( 'Content-Type' ) ) ;
    }

    public function testASignedLinkOpensACopyOfThePictureOrTheFile() :void
    {
        $with    = $this->sent( $this->pdf() , $this->png() ) ;
        $without = $this->sent( $this->pdf( 'other' ) ) ;
        $link    = function( string $key , array $body ) :Response
        {
            $response = $this->complete()->link( $this->request( 'POST' , '/medias/' . $key . '/links' )->withParsedBody( $body ) , $this->response() , [ 'id' => $key ] ) ;

            $this->assertInstanceOf( Response::class , $response ) ;

            return $response ;
        } ;

        $this->assertSame( 201 , $link( $with , [ 'size' => 'thumb' ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $link( $with , [ 'size' => 'huge'  ] )->getStatusCode() ) ;
        $this->assertSame( 201 , $link( $with , [] )->getStatusCode() , 'a PDF asks for no right to the originals' ) ;
        $this->assertSame( 'unknownSize' , self::json( $link( $without , [ 'size' => 'thumb' ] ) )[ 'reason' ] ?? null ) ;
    }

    // ------------------------------------------------------------------ given, taken away

    public function testAPictureIsGivenThenReplacedThenTakenAway() :void
    {
        $before = self::temporaries() ;
        $key    = $this->sent( $this->pdf() ) ;

        $this->assertSame( 200 , $this->give( $key , $this->png() )->getStatusCode() ) ;

        $first = $this->pictureOf( $key ) ;

        $this->assertNotNull( $first ) ;
        $this->assertSame( 200 , $this->give( $key , $this->png( 'red' ) )->getStatusCode() ) ;

        $second = $this->pictureOf( $key ) ;

        $this->assertNotSame( $first , $second ) ;
        $this->assertNotContains( $first , $this->files() , 'the former one is erased' ) ;
        $this->assertContains( $second , $this->files() ) ;

        $this->assertSame( 204 , $this->takeAway( $key )->getStatusCode() ) ;
        $this->assertSame( [ $this->records->find( $key )[ Schema::SHA256 ] ?? null ] , $this->files() , 'the file alone' ) ;
        $this->assertSame( [] , $this->companions( $key ) ) ;
        $this->assertSame( 422 , $this->content( $key , 'thumb' )->getStatusCode() ) ;
        $this->assertSame( 204 , $this->takeAway( $key )->getStatusCode() , 'nothing left to take away' ) ;
        $this->assertSame( $before , self::temporaries() ) ;
    }

    public function testThePictureSentAgainIsKept() :void
    {
        $picture = $this->png() ;
        $again   = $this->work . '/again.png' ;

        copy( $picture , $again ) ;

        $key = $this->sent( $this->pdf() , $picture ) ;

        $this->assertSame( 200 , $this->give( $key , $again )->getStatusCode() ) ;
        $this->assertContains( $this->pictureOf( $key ) , $this->files() ) ;
    }

    public function testAPictureAnotherMediaHoldsStays() :void
    {
        $picture = $this->png() ;
        $again   = $this->work . '/again.png' ;

        copy( $picture , $again ) ;

        $one = $this->sent( $this->pdf() , $picture ) ;
        $two = $this->sent( $this->pdf( 'other' ) , $again ) ;

        $this->assertSame( $this->pictureOf( $one ) , $this->pictureOf( $two ) ) ;
        $this->assertSame( 204 , $this->takeAway( $one )->getStatusCode() ) ;
        $this->assertContains( $this->pictureOf( $two ) , $this->files() ) ;
    }

    public function testTheOtherFilesKeptWithTheMediaStayAsTheyAre() :void
    {
        $key       = $this->sent( $this->pdf() , $this->png() ) ;
        $subtitles = [ 'role' => 'subtitles' , 'sha256' => str_repeat( 'b' , 64 ) , 'inLanguage' => 'fr' ] ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::COMPANIONS => [ $subtitles , ...$this->companions( $key ) ] ] ] ) ;

        $this->give( $key , $this->png( 'red' ) ) ;

        $this->assertSame( $subtitles , $this->companions( $key )[ 0 ] ?? null ) ;
        $this->assertCount( 2 , $this->companions( $key ) ) ;

        $this->takeAway( $key ) ;

        $this->assertSame( [ $subtitles ] , $this->companions( $key ) ) ;
    }

    public function testAPictureThatCannotBeUsedLeavesTheFormerOne() :void
    {
        $key     = $this->sent( $this->pdf() , $this->png() ) ;
        $picture = $this->pictureOf( $key ) ;
        $files   = $this->files() ;
        $unread  = $this->give( $key , $this->pdf( 'not a picture' ) ) ;

        $this->assertSame( [ 422 , 'thumbnail' ] , [ $unread->getStatusCode() , self::json( $unread )[ 'reason' ] ?? null ] ) ;
        $this->assertSame( 422 , $this->give( $key , null )->getStatusCode() , 'no picture' ) ;
        $this->assertSame( 413 , $this->give( $key , $this->png() , error : UPLOAD_ERR_FORM_SIZE )->getStatusCode() ) ;
        $this->assertSame( [ $picture , $files ] , [ $this->pictureOf( $key ) , $this->files() ] ) ;
    }

    public function testAnImageOrAFileKeptElsewhereTakesNoPicture() :void
    {
        $image  = $this->sent( $this->png() ) ;
        $remote = $this->sent( $this->pdf() ) ;

        $this->records->update( [ Arango::VALUE => $remote , Arango::DOC => [ MediaProp::NATURE => 'remote' ] ] ) ;

        foreach ( [ $image , $remote ] as $key )
        {
            $response = $this->give( $key , $this->png( 'red' ) ) ;

            $this->assertSame( [ 422 , 'thumbnail' ] , [ $response->getStatusCode() , self::json( $response )[ 'reason' ] ?? null ] ) ;
            $this->assertNull( $this->pictureOf( $key ) ) ;
        }
    }

    public function testOnlyWhoMayChangeTheMediaChangesItsPicture() :void
    {
        $key = $this->sent( $this->pdf() , $this->png() ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ Schema::OWNER => 'other' , Schema::AUTHOR => 'other' ] ] ) ;

        $picture = $this->pictureOf( $key ) ;

        $this->assertSame( [ 403 , 403 ] , [ $this->give( $key , $this->png( 'red' ) , [ 'catalogue.files' ] )->getStatusCode() , $this->takeAway( $key , [ 'catalogue.files' ] )->getStatusCode() ] , 'who reads it only' ) ;
        $this->assertSame( [ 404 , 404 ] , [ $this->give( $key , $this->png( 'red' ) , [] )->getStatusCode() , $this->takeAway( $key , [] )->getStatusCode() ] , 'who does not read it' ) ;

        $this->records->update( [ Arango::VALUE => $key , Arango::DOC => [ MediaProp::TRASHED => '2027-01-10T08:00:00Z' ] ] ) ;

        $this->assertSame( [ 404 , 404 ] , [ $this->give( $key , $this->png( 'red' ) )->getStatusCode() , $this->takeAway( $key )->getStatusCode() ] , 'in the trash' ) ;
        $this->assertSame( $picture , $this->pictureOf( $key ) ) ;
    }

    public function testAPictureNeedsItsKeeper() :void
    {
        $this->expectException( LogicException::class ) ;

        $this->controller( self::MANAGER )->postThumbnail( $this->request( 'POST' , '/medias/1/thumbnail' ) , $this->response() , [ 'id' => '1' ] ) ;
    }

    public function testACatalogueWithoutSizesKeepsThePictureAndShowsNone() :void
    {
        $response = $this->send( $this->pdf() , $this->png() , [ 'catalogue' => 'plain' ] ) ;
        $result   = self::served( $response ) ;

        $this->assertArrayNotHasKey( 'thumbnail' , $result ) ;
        $this->assertNotNull( $this->pictureOf( self::keyOf( $result ) ) ) ;
    }
}
