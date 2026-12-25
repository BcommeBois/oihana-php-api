<?php

namespace tests\oihana\api\medias\controllers ;

use GuzzleHttp\Client ;
use GuzzleHttp\Handler\MockHandler ;
use GuzzleHttp\HandlerStack ;
use GuzzleHttp\Psr7\Response as SiteResponse ;

use ReflectionClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaReleaser ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\controllers\MediaAttachmentsController ;
use oihana\api\medias\embeds\MediaEmbedReader ;
use oihana\api\medias\embeds\MediaEmbedRecorder ;
use oihana\api\medias\embeds\YouTube ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\enums\MediaUploadField ;
use oihana\arango\enums\Arango ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\GuzzleOption ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\models\interfaces\DocumentsModel ;
use oihana\models\interfaces\ExistModel ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\UploadedFile ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;

use function oihana\api\medias\helpers\mediaTrashCondition ;

/**
 * Tests of {@see MediaAttachmentsController::post()} with a file : it enters the media library, then is linked.
 *
 * The shop 12 exists. The type `shops` has a gallery `photos` (posters, 10 pixels wide at least), a `banner` (posters,
 * 100 pixels wide at least — the images of the tests are 20 pixels wide) and `sheets` (datasheets or invoices).
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaAttachmentsController::class )]
final class MediaAttachmentsControllerSendTest extends MediasControllerTestCase
{
    /**
     * The capabilities of a caller who reads and sends posters and datasheets.
     */
    private const array SENDER = [ 'catalogue.posters' , 'upload.posters' , 'catalogue.datasheets' , 'upload.datasheets' ] ;

    private MediaAttacher $attacher ;

    private MediaLinksModel $links ;

    private MediaProperties $properties ;

    private MediaResource $shops ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $this->catalogues = new Catalogues
        ([
            ...$this->catalogues->values() ,
            new Catalogue( 'docs'  , 'Docs'  , [ 'text/markdown' , 'text/plain' ] , 1048576 ) ,
            new Catalogue( 'films' , 'Films' , [ 'image/*' , 'video/*' ]          , 1048576 , maxPixels : 1000000 , embeds : [ YouTube::NAME ] ) ,
            new Catalogue( 'icons' , 'Icons' , [ 'image/*' ]                      , 1048576 , public : true , maxPixels : 1000000 , autoPublish : true ) ,
        ]) ;

        $this->links = new MediaLinksModel() ;
        $this->shops = new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ;

        $properties = new MediaProperties( new MediaPropertiesModel() , new MediaResources( [ $this->shops ] ) , $this->catalogues ) ;

        $properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' ] , 'max' => 6 , 'minWidth' => 10 ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'banner' , 'catalogues' => [ 'posters' ] , 'minWidth' => 100 ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'clips'  , 'catalogues' => [ 'films' ] , 'mimeTypes' => [ 'video/*' ] ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'films'  , 'catalogues' => [ 'films' ] , 'minWidth' => 100 ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'guides' , 'catalogues' => [ 'docs' ] ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'icon'   , 'catalogues' => [ 'icons' ] , 'max' => 1 ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'notes'  , 'catalogues' => [ 'docs' ] , 'mimeTypes' => [ 'text/plain' ] ] ) ;
        $properties->create( [ 'resource' => 'shops' , 'name' => 'sheets' , 'catalogues' => [ 'datasheets' , 'invoices' ] , 'max' => 6 ] ) ;

        $medias = $this->createStub( GetModel::class ) ;

        $medias->method( 'get' )->willReturnCallback
        (
            function( array $init = [] ) :?object
            {
                $key    = $init[ Arango::VALUE ] ?? null ;
                $record = is_string( $key ) ? $this->records->find( $key ) : null ;

                return $record === null ? null : (object) $record ;
            }
        ) ;

        $this->embedRecorder = new MediaEmbedRecorder
        (
            $this->catalogues ,
            $this->records ,
            reader : new MediaEmbedReader( new Client( [ GuzzleOption::HANDLER => HandlerStack::create( new MockHandler( [ new SiteResponse( HttpStatusCode::OK , [] , '{"title":"Me at the zoo"}' ) ] ) ) ] ) )
        ) ;

        $this->attacher   = new MediaAttacher( $this->links , $medias , $properties , 'medias' ) ;
        $this->properties = $properties ;
    }

    /**
     * Builds the controller of the shops, granting the given capabilities on `/medias` to the user `u42`.
     *
     * @param list<string> $granted
     */
    private function attachments( array $granted ) :MediaAttachmentsController
    {
        $reflection = new ReflectionClass( MediaAttachmentsController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            static fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $object === '/medias' && $prefix === CapabilityAction::PARAM && in_array( $capability , $granted , true )
        ) ;

        $shops = $this->createStub( ExistModel::class ) ;

        $shops->method( 'exist' )->willReturnCallback( static fn( array $init = [] ) :bool => ( $init[ Arango::VALUE ] ?? null ) === '12' ) ;

        $model = $this->createStub( DocumentsModel::class ) ;

        $model->method( 'list' )->willReturnCallback
        (
            function( array $init = [] ) :array
            {
                $binds    = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
                $keys     = (array) ( $binds[ MediaAttachmentsController::BIND_KEYS ] ?? [] ) ;
                $readable = (array) ( $binds[ MediaAttachmentsController::BIND ] ?? [] ) ;
                $trash    = in_array( mediaTrashCondition( true ) , (array) ( $init[ Arango::CONDITIONS ] ?? [] ) , true ) ;

                return array_values
                (
                    array_map
                    (
                        static fn( array $record ) :object => (object) $record ,
                        array_filter
                        (
                            $this->records->records ,
                            static fn( array $record ) :bool => in_array( $record[ Schema::_KEY ] , $keys , true )
                                                             && in_array( $record[ 'catalogue' ] , $readable , true )
                                                             && ( ( $record[ 'trashed' ] ?? null ) !== null ) === $trash
                        )
                    )
                ) ;
            }
        ) ;

        $reflection->getProperty( 'attacher'           )->setValue( $controller , $this->attacher ) ;
        $reflection->getProperty( 'baseUrl'            )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , $this->catalogues ) ;
        $reflection->getProperty( 'container'          )->setValue( $controller , ControllerContainer::create( [ 'models:shops' => $shops ] ) ) ;
        $reflection->getProperty( 'embedRecorder'      )->setValue( $controller , $this->embedRecorder ) ;
        $reflection->getProperty( 'folders'            )->setValue( $controller , new MediaFolders( $this->folderRecords , $this->records ) ) ;
        $reflection->getProperty( 'model'              )->setValue( $controller , $model ) ;
        $reflection->getProperty( 'purger'             )->setValue( $controller , $this->purger() ) ;
        $reflection->getProperty( 'recorder'           )->setValue( $controller , $this->recorder() ) ;
        $reflection->getProperty( 'releaser'           )->setValue( $controller , new MediaReleaser( $this->attacher , $this->properties , $this->records , $this->purger() , $this->catalogues ) ) ;
        $reflection->getProperty( 'resource'           )->setValue( $controller , $this->shops ) ;

        return $this->withAccounts( $controller ) ;
    }

    /**
     * Sends a file through a property of the shop 12.
     *
     * @param array<string, mixed> $form
     * @param list<string>         $granted
     */
    private function send( string $property , ?string $file , array $form = [] , array $granted = self::SENDER , string $id = '12' , ?string $thumbnail = null ) :Response
    {
        $files = array_map
        (
            static fn( string $path ) :UploadedFile => new UploadedFile( $path , basename( $path ) , 'application/octet-stream' , (int) filesize( $path ) ) ,
            array_filter( [ 'file' => $file , 'thumbnail' => $thumbnail ] , is_string( ... ) )
        ) ;

        $request = $this->request( 'POST' , '/shops/' . $id . '/medias/' . $property )
                        ->withParsedBody( $form )
                        ->withUploadedFiles( $files ) ;

        $response = $this->attachments( $granted )->post( $request , $this->response() , [ 'id' => $id , 'property' => $property ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    public function testAFileSentThroughAPropertyEntersTheMediaLibraryThenIsLinked() :void
    {
        $response = $this->send( 'photos' , $this->png() , [ 'name' => 'Front' , 'position' => '0' ] ) ;
        $result   = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertSame( 'photos' , $result[ 'property' ] ?? null ) ;
        $this->assertCount( 1 , $this->records->records ) ;
        $this->assertSame( 'Front' , $this->records->records[ 0 ][ Schema::NAME ] ?? null ) ;
        $this->assertSame( 'posters' , $this->records->records[ 0 ][ 'catalogue' ] ?? null , 'the one catalogue of the property' ) ;
        $key = $this->records->records[ 0 ][ Schema::_KEY ] ?? null ;

        $this->assertIsString( $key ) ;
        $this->assertSame( [ '0:medias/' . $key ] , $this->links->order( 'places/12' , 'photos' ) ) ;
    }

    /**
     * Whoever may change the shop does not publish for all that.
     */
    public function testAFileSentThroughAPropertyIsPublishedAtOnceByWhoMayPublish() :void
    {
        $sender = [ 'catalogue.icons' , 'upload.icons' ] ;

        $this->assertSame( 403 , $this->send( 'icon' , $this->png() , granted : $sender )->getStatusCode() ) ;
        $this->assertSame( [ [] , [] ] , [ $this->records->records , $this->links->order( 'places/12' , 'icon' ) ] , 'neither recorded nor linked' ) ;

        $this->assertSame( 201 , $this->send( 'icon' , $this->png() , granted : [ ...$sender , 'publish.icons' ] )->getStatusCode() ) ;
        $this->assertIsString( $this->records->records[ 0 ][ Schema::DATE_PUBLISHED ] ?? null ) ;
        $this->assertCount( 1 , $this->links->order( 'places/12' , 'icon' ) ) ;
    }

    public function testAFileSentThroughAPropertyBringsItsPicture() :void
    {
        $response = $this->send( 'sheets' , $this->pdf() , [ 'catalogue' => 'datasheets' ] , thumbnail : $this->png() ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertSame( [ 'thumbnail' ] , array_column( (array) ( $this->records->records[ 0 ][ 'companions' ] ?? [] ) , 'role' ) ) ;
        $this->assertStringNotContainsString( 'companions' , (string) $response->getBody() ) ;

        $refused = $this->send( 'sheets' , $this->pdf( 'other' ) , [ 'catalogue' => 'datasheets' ] , thumbnail : $this->pdf( 'not a picture' ) ) ;

        $this->assertSame( [ 422 , 'thumbnail' ] , [ $refused->getStatusCode() , self::json( $refused )[ 'reason' ] ?? null ] ) ;
        $this->assertCount( 1 , $this->records->records ) ;
    }

    public function testAFileTheCatalogueOfThePropertyCannotTakeIsRefused() :void
    {
        $this->assertSame( 422 , $this->send( 'sheets' , $this->pdf() )->getStatusCode() , 'two catalogues : the form names one' ) ;
        $this->assertSame( 422 , $this->send( 'sheets' , $this->pdf() , [ 'catalogue' => 'posters' ] )->getStatusCode() , 'not a catalogue of the property' ) ;
        $this->assertSame( 403 , $this->send( 'sheets' , $this->pdf() , [ 'catalogue' => 'invoices' ] )->getStatusCode() , 'no right to send into it' ) ;
        $this->assertSame( 201 , $this->send( 'sheets' , $this->pdf() , [ 'catalogue' => 'datasheets' ] )->getStatusCode() ) ;
    }

    /**
     * The name of a Markdown tells its type, unless the property takes plain texts only : it is one then, and is not refused.
     */
    public function testTheNameOfATextTellsATypeThePropertyTakes() :void
    {
        $file = $this->work . '/README.md' ;

        foreach ( [ 'guides' => 'text/markdown' , 'notes' => 'text/plain' ] as $property => $mimeType )
        {
            file_put_contents( $file , "# Opening hours\n" ) ;

            $this->records->records = [] ;

            $this->assertSame( 201 , $this->send( $property , $file , granted : [ 'catalogue.docs' , 'upload.docs' ] )->getStatusCode() , $property ) ;
            $this->assertSame( $mimeType , $this->records->records[ 0 ][ Schema::ENCODING_FORMAT ] ?? null , $property ) ;
        }
    }

    public function testAFileThePropertyRefusesLeavesTheMediaLibrary() :void
    {
        $response = $this->send( 'banner' , $this->png() ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
        $this->assertSame( 'notAdmitted' , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertSame( [] , $this->records->records , 'the record written is removed' ) ;
        $this->assertSame( [] , $this->links->edges ) ;
    }

    /**
     * The form of a property takes what the sender tells of the file, and the size told of a video gives it no place.
     */
    public function testWhatIsToldOfAFileSentThroughAProperty() :void
    {
        $this->assertSame( 201 , $this->send( 'sheets' , $this->pdf() , [ 'catalogue' => 'datasheets' , 'numberOfPages' => '12' ] )->getStatusCode() ) ;
        $this->assertSame( 12 , $this->records->records[ 0 ][ Schema::NUMBER_OF_PAGES ] ?? null ) ;
        $this->assertSame( 422 , $this->send( 'sheets' , $this->pdf( 'other' ) , [ 'catalogue' => 'datasheets' , 'numberOfPages' => '0' ] )->getStatusCode() ) ;

        $response = $this->send( 'films' , $this->mp4() , [ 'width' => '1920' , 'height' => '1080' ] , [ 'catalogue.films' , 'upload.films' ] ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
        $this->assertSame( 'notAdmitted' , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertCount( 1 , $this->records->records , 'the video written is removed' ) ;
    }

    public function testAFileAlreadyInTheMediaLibraryStaysWhenThePropertyRefusesIt() :void
    {
        $file = $this->png() ;
        $copy = $file . '.copy.png' ;

        copy( $file , $copy ) ;

        $this->send( 'photos' , $file ) ;

        $this->assertSame( 422 , $this->send( 'banner' , $copy )->getStatusCode() , 'the same bytes, sent again' ) ;
        $this->assertCount( 1 , $this->records->records , 'the rule reuse returned the record of the photos' ) ;
    }

    public function testNothingIsSentToAResourceThatIsNotThereOrAnUnknownProperty() :void
    {
        $this->assertSame( 404 , $this->send( 'photos' , $this->png() , id : '99' )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->send( 'logo' , $this->png() )->getStatusCode() ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    public function testThePositionOfAFileSentIsAWholeNumber() :void
    {
        $this->assertSame( 422 , $this->send( 'photos' , $this->png() , [ 'position' => 'first' ] )->getStatusCode() ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    /**
     * The address of a video goes the way of a file : it enters, then is linked ; refused by the property, it leaves.
     */
    public function testTheAddressOfAVideoIsSentThroughAProperty() :void
    {
        $form    = [ MediaUploadField::EMBED_URL => 'https://youtu.be/jNQXAC9IVRw' ] ;
        $granted = [ 'catalogue.films' , 'upload.films' ] ;

        $this->assertSame( HttpStatusCode::CREATED , $this->send( 'clips' , null , $form , $granted )->getStatusCode() ) ;
        $this->assertSame( 'Me at the zoo' , $this->records->records[ 0 ][ Schema::NAME ] ?? null ) ;
        $this->assertCount( 1 , $this->links->edges ) ;
    }

    public function testTheAddressOfAVideoThePropertyRefusesLeavesTheMediaLibrary() :void
    {
        $response = $this->send( 'films' , null , [ MediaUploadField::EMBED_URL => 'https://youtu.be/jNQXAC9IVRw' ] , [ 'catalogue.films' , 'upload.films' ] ) ;

        $this->assertSame( [ HttpStatusCode::UNPROCESSABLE_ENTITY , MediaRejection::NOT_ADMITTED ] , [ $response->getStatusCode() , self::json( $response )[ Output::REASON ] ?? null ] , 'its images are 100 pixels wide at least' ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    /**
     * Asks a route of the links of the shop 12.
     *
     * @param array<string, mixed> $body
     * @param list<string>         $granted
     */
    private function ask( string $method , string $property , array $body = [] , ?string $link = null , array $granted = self::SENDER ) :Response
    {
        $request  = $this->request( 'POST' , '/shops/12/medias/' . $property )->withParsedBody( $body ) ;
        $response = $this->attachments( $granted )->{ $method }( $request , $this->response() , [ 'id' => '12' , 'property' => $property , 'link' => $link ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Returns the keys of the media in the trash.
     *
     * @return list<string>
     */
    private function trash() :array
    {
        $keys = [] ;

        foreach ( $this->records->records as $record )
        {
            if ( ( $record[ 'trashed' ] ?? null ) !== null && is_string( $record[ Schema::_KEY ] ) )
            {
                $keys[] = $record[ Schema::_KEY ] ;
            }
        }

        return $keys ;
    }

    /**
     * The file sent for the shop goes to the trash with its link ; the one chosen in the media library stays.
     */
    public function testAFileSentForTheResourceLeavesWithItsLinkWhenThePropertySaysSo() :void
    {
        $this->properties->change( 'shops.photos' , [ 'onRemove' => 'trash' ] ) ;

        $sent = self::json( $this->send( 'photos' , $this->png() ) )[ 'result' ] ?? null ;

        $this->assertIsArray( $sent ) ;
        $this->assertTrue( $sent[ 'own' ] ?? null ) ;

        $this->records->records[] = [ ...$this->records->records[ 0 ] , Schema::_KEY => '2' ] ;

        $chosen = self::json( $this->ask( 'post' , 'photos' , [ 'media' => '2' ] ) )[ 'result' ] ?? null ;

        $this->assertIsArray( $chosen ) ;
        $this->assertFalse( $chosen[ 'own' ] ?? null ) ;

        foreach ( [ $sent , $chosen ] as $link )
        {
            $key = $link[ '_key' ] ?? null ;

            $this->assertSame( 204 , $this->ask( 'delete' , 'photos' , link : is_string( $key ) ? $key : '' )->getStatusCode() ) ;
        }

        $this->assertSame( [ '1' ] , $this->trash() ) ;
        $this->assertSame( self::USER , $this->records->records[ 0 ][ 'trashedBy' ] ?? null , 'the user who removed the link' ) ;
    }

    /**
     * The file was in the media library before the shop sent it again : it is not the shop's.
     */
    public function testAFileTheMediaLibraryHeldAlreadyIsNotSentForTheResource() :void
    {
        $this->send( 'photos' , $this->png() ) ;

        $this->links->edges = [] ;

        $again = self::json( $this->send( 'photos' , $this->png() ) )[ 'result' ] ?? null ;

        $this->assertIsArray( $again ) ;
        $this->assertCount( 1 , $this->records->records ) ;
        $this->assertFalse( $again[ 'own' ] ?? null ) ;
    }

    public function testAFileReplacedLeavesWhenThePropertySaysSo() :void
    {
        $this->properties->change( 'shops.icon' , [ 'onRemove' => 'trash' ] ) ;

        foreach ( [ '1' , '2' ] as $key )
        {
            $this->records->records[] =
            [
                Schema::_KEY            => $key ,
                Schema::AUTHOR          => self::USER ,
                Schema::OWNER           => self::USER ,
                Schema::CONTENT_SIZE    => 1024 ,
                Schema::ENCODING_FORMAT => 'image/webp' ,
                'catalogue'             => 'icons' ,
                'trashed'               => null ,
            ] ;
        }

        $granted = [ 'catalogue.icons' ] ;

        $this->assertSame( 200 , $this->ask( 'put' , 'icon' , [ 'media' => '1' , 'own' => true ] , granted : $granted )->getStatusCode() ) ;
        $this->assertSame( [] , $this->trash() ) ;
        $this->assertSame( 200 , $this->ask( 'put' , 'icon' , [ 'media' => '2' ] , granted : $granted )->getStatusCode() ) ;
        $this->assertSame( [ '1' ] , $this->trash() ) ;
        $this->assertSame( self::USER , $this->records->records[ 0 ][ 'trashedBy' ] ?? null ) ;
    }
}
