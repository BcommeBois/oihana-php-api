<?php

namespace tests\oihana\api\medias\controllers ;

use Imagick ;
use LogicException ;
use ReflectionProperty ;

use GuzzleHttp\Client ;
use GuzzleHttp\Handler\MockHandler ;
use GuzzleHttp\HandlerStack ;
use GuzzleHttp\Psr7\Response as SiteResponse ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaLinks ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\MediaThumbnailer ;
use oihana\api\medias\Storages ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\embeds\MediaEmbedReader ;
use oihana\api\medias\embeds\MediaEmbedRecorder ;
use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaQuery ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\arango\enums\Arango ;
use oihana\enums\http\GuzzleOption ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\files\enums\ImageFit ;
use oihana\files\enums\ImageMimeType ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\UploadedFile ;

use tests\oihana\api\medias\MediaCopiesModel ;

/**
 * Tests of the picture that shows a media of another site, in {@see MediasController} : sent with its address, given or taken
 * away afterwards, and read in the sizes of its catalogue.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[ CoversClass( MediasController::class ) ]
final class MediasControllerEmbedThumbnailTest extends MediasControllerTestCase
{
    /**
     * The address of a video.
     */
    private const string ADDRESS = 'https://youtu.be/jNQXAC9IVRw' ;

    /**
     * The capabilities of a caller who does all in the catalogue of the videos.
     */
    private const array GRANTED = [ 'catalogue.videos' , 'upload.videos' , 'manage.videos' ] ;

    /**
     * The sizes of the catalogue.
     */
    private const string LARGE = 'large' ;
    private const string THUMB = 'thumb' ;

    /**
     * The key of the storage of the catalogue.
     */
    private const string DISK = 'disk' ;

    /**
     * The key of the catalogue of the videos, with the rule `reuse`.
     */
    private const string VIDEOS = 'videos' ;

    private MockHandler $site ;

    private MediaThumbnailer $thumbnailer ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $cache = dirname( $this->root ) . '/copies' ;

        mkdir( $cache , 0700 , true ) ;

        $sizes = [ new MediaSize( self::THUMB , 8 , 8 , ImageFit::COVER ) , new MediaSize( self::LARGE , 16 ) ] ;

        $this->catalogues  = new Catalogues( [ new Catalogue( self::VIDEOS , 'Videos' , [ 'video/*' ] , 1048576 , storage : self::DISK , duplicates : MediaDuplicates::REUSE , sizes : $sizes , embeds : [ YouTube::NAME ] ) ] ) ;
        $this->site        = new MockHandler() ;
        $this->storages    = new Storages( [ self::DISK => new DiskStorage( $this->root ) ] , [ self::DISK => new DiskStorage( $cache ) ] ) ;
        $this->thumbnailer = new MediaThumbnailer( $this->storages ) ;

        $this->embedRecorder = $this->wayIn( $this->thumbnailer ) ;
    }

    /**
     * The controller, with the copies, the links and the keeper of the pictures.
     */
    private function complete() :MediasController
    {
        $controller = $this->controller( self::GRANTED ) ;

        $options =
        [
            MediasController::COPIER      => new MediaCopier( $this->catalogues , $this->storages , new MediaCopiesModel() , temporary : $this->work ) ,
            MediasController::LINKS       => new MediaLinks( 'a-fictitious-secret' ) ,
            MediasController::PUBLIC_URL  => 'https://api.example.org/files' ,
            MediasController::THUMBNAILER => $this->thumbnailer ,
        ] ;

        foreach ( $options as $name => $value )
        {
            new ReflectionProperty( MediasController::class , $name )->setValue( $controller , $value ) ;
        }

        return $controller ;
    }

    /**
     * Asks what a media holds, or a copy.
     */
    private function content( ?string $size = null ) :Response
    {
        $request = $this->request( HttpMethod::GET , '/medias/1/content' )->withQueryParams( $size === null ? [] : [ MediaQuery::SIZE => $size ] ) ;

        return $this->answered( $this->complete()->content( $request , $this->response() , [ Schema::ID => '1' ] ) ) ;
    }

    private function answered( mixed $response ) :Response
    {
        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * The hashes in the storage.
     *
     * @return list<string>
     */
    private function files() :array
    {
        return iterator_to_array( new DiskStorage( $this->root )->keys() , false ) ;
    }

    /**
     * Gives the first media its picture.
     */
    private function give( string $picture ) :Response
    {
        $request = $this->request( HttpMethod::POST , '/medias/1/thumbnail' )->withUploadedFiles( [ MediaUploadField::THUMBNAIL => self::upload( $picture ) ] ) ;

        return $this->answered( $this->complete()->postThumbnail( $request , $this->response() , [ Schema::ID => '1' ] ) ) ;
    }

    /**
     * The hash of the picture of the first media, and its storage, as its record writes them.
     *
     * @return array{ mixed , mixed }
     */
    private function kept() :array
    {
        $record     = $this->records->records[ 0 ] ?? [] ;
        $companions = (array) ( $record[ MediaProp::COMPANIONS ] ?? [] ) ;

        $this->assertLessThan( 2 , count( $companions ) , 'one picture at most' ) ;

        return [ array_column( $companions , Schema::SHA256 )[ 0 ] ?? null , $record[ MediaProp::STORAGE ] ?? null ] ;
    }

    /**
     * Sends the address of the video, with a picture or without.
     */
    private function send( ?string $picture = null , int $error = UPLOAD_ERR_OK ) :Response
    {
        $this->site->append( new SiteResponse( HttpStatusCode::OK , [] , '{"title":"Me at the zoo","author_name":"jawed"}' ) ) ;

        $request = $this->request( HttpMethod::POST , '/medias' )
                        ->withParsedBody( [ MediaUploadField::CATALOGUE => self::VIDEOS , MediaUploadField::EMBED_URL => self::ADDRESS ] )
                        ->withUploadedFiles( $picture === null ? [] : [ MediaUploadField::THUMBNAIL => self::upload( $picture , $error ) ] ) ;

        return $this->answered( $this->complete()->post( $request , $this->response() ) ) ;
    }

    /**
     * The temporary files left behind.
     *
     * @return list<string>
     */
    private static function temporaries() :array
    {
        return glob( sys_get_temp_dir() . '/{uploaded,' . MediaThumbnailer::TEMPORARY_PREFIX . '}*' , GLOB_BRACE ) ?: [] ;
    }

    private static function upload( string $file , int $error = UPLOAD_ERR_OK ) :UploadedFile
    {
        return new UploadedFile( $file , basename( $file ) , null , (int) filesize( $file ) , $error ) ;
    }

    private function wayIn( ?MediaThumbnailer $thumbnailer ) :MediaEmbedRecorder
    {
        return new MediaEmbedRecorder
        (
            $this->catalogues ,
            $this->records ,
            reader      : new MediaEmbedReader( new Client( [ GuzzleOption::HANDLER => HandlerStack::create( $this->site ) ] ) ) ,
            thumbnailer : $thumbnailer
        ) ;
    }

    public function testAnAddressEntersWithItsPicture() :void
    {
        $before = self::temporaries() ;

        $this->assertSame( HttpStatusCode::CREATED , $this->send( $this->png() )->getStatusCode() ) ;

        [ $picture , $storage ] = $this->kept() ;

        $this->assertSame( [ $picture ] , $this->files() ) ;
        $this->assertSame( self::DISK , $storage ) ;
        $this->assertSame( $before , self::temporaries() ) ;
    }

    public function testWithoutAPictureItsRecordNamesNoStorage() :void
    {
        $this->assertSame( HttpStatusCode::CREATED , $this->send()->getStatusCode() ) ;

        $this->assertArrayNotHasKey( MediaProp::STORAGE    , $this->records->records[ 0 ] ) ;
        $this->assertArrayNotHasKey( MediaProp::COMPANIONS , $this->records->records[ 0 ] ) ;
    }

    public function testAPictureThatCannotBeUsedRefusesTheAddressToo() :void
    {
        $before   = self::temporaries() ;
        $unread   = $this->send( $this->pdf() ) ;
        $tooLarge = $this->send( $this->png() , UPLOAD_ERR_INI_SIZE ) ;

        $this->assertSame( [ HttpStatusCode::UNPROCESSABLE_ENTITY , MediaRejection::THUMBNAIL ] , [ $unread->getStatusCode() , self::json( $unread )[ Output::REASON ] ?? null ] ) ;
        $this->assertSame( HttpStatusCode::PAYLOAD_TOO_LARGE , $tooLarge->getStatusCode() ) ;
        $this->assertSame( [ [] , [] ] , [ $this->files() , $this->records->records ] ) ;
        $this->assertSame( $before , self::temporaries() ) ;
    }

    public function testAVideoItsSiteDoesNotHaveLeavesNoPicture() :void
    {
        $this->site->append( new SiteResponse( HttpStatusCode::NOT_FOUND ) ) ;

        $refused = $this->send( $this->png() ) ;

        $this->assertSame( MediaRejection::EMBED_NOT_FOUND , self::json( $refused )[ Output::REASON ] ?? null ) ;
        $this->assertSame( [ [] , [] ] , [ $this->files() , $this->records->records ] ) ;
    }

    public function testARecordAnsweredAgainKeepsItsPicture() :void
    {
        $this->send( $this->png() ) ;

        $kept = $this->kept() ;

        $this->assertSame( HttpStatusCode::OK , $this->send( $this->png( 'red' ) )->getStatusCode() ) ;
        $this->assertSame( $kept , $this->kept() ) ;
        $this->assertCount( 1 , $this->files() , 'the picture sent again is not kept' ) ;
    }

    public function testOnlyTheCopiesOfThePictureAreRead() :void
    {
        $this->send( $this->png() ) ;

        $copy  = $this->content( self::LARGE ) ;
        $image = new Imagick() ;

        $this->assertSame( [ HttpStatusCode::OK , ImageMimeType::WEBP ] , [ $copy->getStatusCode() , $copy->getHeaderLine( HttpHeader::CONTENT_TYPE ) ] ) ;

        $image->readImageBlob( (string) $copy->getBody() ) ;

        $this->assertSame( [ 16 , 8 ] , [ $image->getImageWidth() , $image->getImageHeight() ] ) ;
        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->content()->getStatusCode() , 'the picture is not the file of the media' ) ;
    }

    public function testWithoutAPictureItHasNoCopy() :void
    {
        $this->send() ;

        $copy = $this->content( self::THUMB ) ;

        $this->assertSame( [ HttpStatusCode::UNPROCESSABLE_ENTITY , MediaRejection::UNKNOWN_SIZE ] , [ $copy->getStatusCode() , self::json( $copy )[ Output::REASON ] ?? null ] ) ;
    }

    public function testNothingOpensItWithoutAnAccount() :void
    {
        $this->send( $this->png() ) ;

        $this->records->update( [ Arango::VALUE => '1' , Arango::DOC => [ Schema::DATE_PUBLISHED => '2026-01-02T10:00:00Z' ] ] ) ;

        $link = $this->complete()->link( $this->request( HttpMethod::POST , '/medias/1/links' )->withParsedBody( [ MediaQuery::SIZE => self::THUMB ] ) , $this->response() , [ Schema::ID => '1' ] ) ;
        $file = $this->complete()->file( $this->request( HttpMethod::GET , '/files/1' , null )->withQueryParams( [ MediaQuery::SIZE => self::THUMB ] ) , $this->response() , [ Schema::ID => '1' ] ) ;

        $this->assertSame( [ HttpStatusCode::NOT_FOUND , HttpStatusCode::NOT_FOUND ] , [ $this->answered( $link )->getStatusCode() , $this->answered( $file )->getStatusCode() ] ) ;
    }

    public function testAPictureIsGivenThenReplacedThenTakenAway() :void
    {
        $this->send() ;

        $this->assertSame( HttpStatusCode::OK , $this->give( $this->png() )->getStatusCode() ) ;

        [ $first , $storage ] = $this->kept() ;

        $this->assertSame( [ [ $first ] , self::DISK ] , [ $this->files() , $storage ] ) ;
        $this->assertSame( HttpStatusCode::OK , $this->give( $this->png( 'red' ) )->getStatusCode() ) ;

        [ $second , $storage ] = $this->kept() ;

        $this->assertNotSame( $first , $second ) ;
        $this->assertSame( [ [ $second ] , self::DISK ] , [ $this->files() , $storage ] , 'the former one is erased' ) ;

        $gone = $this->answered( $this->complete()->deleteThumbnail( $this->request( HttpMethod::DELETE , '/medias/1/thumbnail' ) , $this->response() , [ Schema::ID => '1' ] ) ) ;

        $this->assertSame( HttpStatusCode::NO_CONTENT , $gone->getStatusCode() ) ;
        $this->assertSame( [ null , null ] , $this->kept() , 'it names no storage any more' ) ;
        $this->assertSame( [] , $this->files() ) ;
    }

    public function testAPictureGoesWhereTheFormerOneWas() :void
    {
        $archive = dirname( $this->root ) . '/archive' ;

        mkdir( $archive , 0700 , true ) ;

        $this->send() ;

        $this->storages    = new Storages( [ self::DISK => new DiskStorage( $this->root ) , 'archive' => new DiskStorage( $archive ) ] , [ self::DISK => new DiskStorage( $this->work ) ] ) ;
        $this->thumbnailer = new MediaThumbnailer( $this->storages ) ;

        $this->records->update( [ Arango::VALUE => '1' , Arango::DOC => [ MediaProp::STORAGE => 'archive' ] ] ) ;

        $this->assertSame( HttpStatusCode::OK , $this->give( $this->png() )->getStatusCode() ) ;
        $this->assertSame( [ [] , 'archive' ] , [ $this->files() , $this->kept()[ 1 ] ] , 'the storage of the record goes before the one of the catalogue' ) ;
    }

    public function testAPictureNeedsItsKeeper() :void
    {
        $this->embedRecorder = $this->wayIn( null ) ;

        $this->expectException( LogicException::class ) ;

        $this->send( $this->png() ) ;
    }
}
