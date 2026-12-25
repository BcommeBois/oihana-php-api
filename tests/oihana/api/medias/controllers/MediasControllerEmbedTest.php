<?php

namespace tests\oihana\api\medias\controllers ;

use GuzzleHttp\Client ;
use GuzzleHttp\Handler\MockHandler ;
use GuzzleHttp\HandlerStack ;
use GuzzleHttp\Psr7\Response as SiteResponse ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\embeds\MediaEmbedReader ;
use oihana\api\medias\embeds\MediaEmbedRecorder ;
use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaCan ;
use oihana\api\medias\enums\MediaDuplicates ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\enums\http\GuzzleOption ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\UploadedFile ;

/**
 * Tests of {@see MediasController::post()} with the address of a media of another site, and of the change of its record.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[ CoversClass( MediasController::class ) ]
final class MediasControllerEmbedTest extends MediasControllerTestCase
{
    /**
     * The address of a video.
     */
    private const string ADDRESS = 'https://youtu.be/jNQXAC9IVRw?si=abc' ;

    /**
     * The catalogue of the videos : public, with the rule `reuse`.
     */
    private const string VIDEOS = 'videos' ;

    /**
     * The capabilities of a caller who does all in the catalogue of the videos.
     */
    private const array GRANTED = [ 'catalogue.videos' , 'upload.videos' , 'manage.videos' , 'publish.videos' ] ;

    private MockHandler $site ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->catalogues = new Catalogues
        ([
            ...$this->catalogues->values() ,
            new Catalogue( self::VIDEOS , 'Videos' , [ 'video/*' ] , 1048576 , public : true , duplicates : MediaDuplicates::REUSE , embeds : [ YouTube::NAME ] ) ,
        ]) ;

        $this->site = new MockHandler() ;

        $this->embedRecorder = new MediaEmbedRecorder
        (
            $this->catalogues ,
            $this->records ,
            reader : new MediaEmbedReader( new Client( [ GuzzleOption::HANDLER => HandlerStack::create( $this->site ) ] ) )
        ) ;
    }

    /**
     * Sends a form, with files or without.
     *
     * @param array<string, mixed>  $form
     * @param list<string>          $granted
     * @param array<string, string> $files
     */
    private function send( array $form , array $granted = self::GRANTED , array $files = [] ) :Response
    {
        $this->site->append( new SiteResponse( HttpStatusCode::OK , [] , '{"title":"Me at the zoo","author_name":"jawed"}' ) ) ;

        $request = $this->request( HttpMethod::POST , '/medias' )
                        ->withParsedBody( [ MediaUploadField::CATALOGUE => self::VIDEOS , ...$form ] )
                        ->withUploadedFiles( array_map( static fn( string $path ) :UploadedFile => new UploadedFile( $path , basename( $path ) , null , (int) filesize( $path ) ) , $files ) ) ;

        $response = $this->controller( $granted )->post( $request , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Changes the record of the first video sent.
     *
     * @param array<string, mixed> $body
     */
    private function change( array $body ) :Response
    {
        $request  = $this->request( HttpMethod::PATCH , '/medias/1' )->withParsedBody( $body ) ;
        $response = $this->controller( self::GRANTED )->patch( $request , $this->response() , [ Schema::ID => '1' ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    private static function reasonOf( Response $response ) :mixed
    {
        return self::json( $response )[ Output::REASON ] ?? null ;
    }

    public function testAnAddressGivesARecordAsAFileDoes() :void
    {
        $folder   = $this->folderRecords->add( 'Tutorials' , self::VIDEOS ) ;
        $response = $this->send( [ MediaUploadField::EMBED_URL => ' ' . self::ADDRESS . ' ' , Schema::IS_PART_OF => $folder ] ) ;
        $record   = $this->records->records[ 0 ] ?? [] ;
        $result   = self::json( $response )[ Output::RESULT ] ?? null ;

        $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertSame( 'Me at the zoo' , $result[ Schema::NAME ] ?? null ) ;
        $this->assertSame( 'https://www.youtube.com/watch?v=jNQXAC9IVRw' , $record[ Schema::EMBED_URL ] ?? null ) ;
        $this->assertSame( [ $folder , [ $folder ] ] , [ $record[ Schema::IS_PART_OF ] ?? null , $record[ MediaProp::ANCESTORS ] ?? null ] ) ;
        $this->assertSame( [ self::USER , self::USER ] , [ $record[ Schema::OWNER ] ?? null , $record[ Schema::AUTHOR ] ?? null ] ) ;

        $can = $result[ MediaProp::CAN ] ?? null ;

        $this->assertIsArray( $can ) ;
        $this->assertTrue( $can[ MediaCan::UPDATE ] ?? null ) ;

        foreach ( [ MediaCan::LINK , MediaCan::SHARE_LINK , MediaCan::SHARE_CODE ] as $action )
        {
            $this->assertFalse( $can[ $action ] ?? null , $action ) ;
        }
    }

    public function testTheRuleReuseAnswersTheRecordOfTheVideo() :void
    {
        $this->assertSame( HttpStatusCode::CREATED , $this->send( [ MediaUploadField::EMBED_URL => self::ADDRESS ] )->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::OK      , $this->send( [ MediaUploadField::EMBED_URL => 'https://www.youtube.com/embed/jNQXAC9IVRw' ] )->getStatusCode() ) ;
        $this->assertCount( 1 , $this->records->records ) ;
    }

    public function testWithoutTheRightToSendNothingIsAsked() :void
    {
        $this->assertSame( HttpStatusCode::FORBIDDEN , $this->send( [ MediaUploadField::EMBED_URL => self::ADDRESS ] , [ 'catalogue.videos' ] )->getStatusCode() ) ;
        $this->assertCount( 1 , $this->site , 'the site was not called' ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    /**
     * @return array<string, array{ array<string, mixed> , string }>
     */
    public static function refusals() :array
    {
        return
        [
            'an address of no site'         => [ [ MediaUploadField::EMBED_URL => 'https://example.org/video' ] , MediaRejection::UNREADABLE_EMBED ] ,
            'a site the catalogue refuses'  => [ [ MediaUploadField::EMBED_URL => 'https://vimeo.com/76979871' ] , MediaRejection::EMBED_NOT_ALLOWED ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $form
     */
    #[ DataProvider( 'refusals' ) ]
    public function testARefusalGivesItsReason( array $form , string $reason ) :void
    {
        $response = $this->send( $form ) ;

        $this->assertSame( [ HttpStatusCode::UNPROCESSABLE_ENTITY , $reason ] , [ $response->getStatusCode() , self::reasonOf( $response ) ] ) ;
        $this->assertCount( 1 , $this->site , 'the site was not called' ) ;
    }

    public function testAFileOrAnAddressNeverBothNorNone() :void
    {
        $address = [ MediaUploadField::EMBED_URL => self::ADDRESS ] ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->send( $address , files : [ MediaUploadField::FILE => $this->mp4() ] )->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->send( [] , files : [ MediaUploadField::THUMBNAIL => $this->png() ] )->getStatusCode() , 'a picture alone' ) ;
        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->send( [ MediaUploadField::EMBED_URL => ' ' ] )->getStatusCode() , 'an empty address is none' ) ;
        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->send( [ MediaUploadField::EMBED_URL => [ self::ADDRESS ] ] )->getStatusCode() , 'one address' ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    public function testWithoutItsWayInTheFormTakesNoAddress() :void
    {
        $this->embedRecorder = null ;

        $response = $this->send( [ MediaUploadField::EMBED_URL => self::ADDRESS ] , files : [ MediaUploadField::FILE => $this->mp4() ] ) ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $response->getStatusCode() ) ;
        $this->assertStringContainsString( 'fields a media does not take : ' . MediaUploadField::EMBED_URL , (string) $response->getBody() ) ;
    }

    public function testItsLengthIsChangedByHandItsAddressNever() :void
    {
        $this->send( [ MediaUploadField::EMBED_URL => self::ADDRESS ] ) ;

        $this->assertSame( HttpStatusCode::OK , $this->change( [ Schema::DURATION => 19 ] )->getStatusCode() ) ;
        $this->assertSame( 19.0 , $this->records->records[ 0 ][ Schema::DURATION ] ?? null ) ;
        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->change( [ Schema::NUMBER_OF_PAGES => 3 ] )->getStatusCode() , 'a video has no pages' ) ;
        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->change( [ Schema::EMBED_URL => 'https://vimeo.com/76979871' ] )->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->change( [ MediaProp::SOURCE => null ] )->getStatusCode() ) ;
    }

    public function testItIsNeverPublished() :void
    {
        $this->send( [ MediaUploadField::EMBED_URL => self::ADDRESS ] ) ;

        $response = $this->change( [ MediaProp::PUBLISHED => true ] ) ;

        $this->assertSame( [ HttpStatusCode::CONFLICT , MediaRejection::NOT_HOSTED ] , [ $response->getStatusCode() , self::reasonOf( $response ) ] ) ;
        $this->assertSame( MediaNature::EMBEDDED , $this->records->records[ 0 ][ MediaProp::NATURE ] ?? null ) ;
        $this->assertArrayNotHasKey( Schema::DATE_PUBLISHED , $this->records->records[ 0 ] ) ;
    }
}
