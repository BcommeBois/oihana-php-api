<?php

namespace tests\oihana\api\middlewares ;

use Closure ;
use RequestParseBodyException ;

use oihana\api\enums\ApiReason ;
use oihana\api\middlewares\MaxBodySize ;
use oihana\api\middlewares\MultipartBodyParsing ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\MediaType ;
use oihana\enums\IniOptions ;
use oihana\enums\Output ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Message\UploadedFileInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use ReflectionClass ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Factory\StreamFactory ;
use Slim\Psr7\Response ;

use function oihana\middleware\helpers\idempotency\idempotencyFingerprint ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * Tests for the MultipartBodyParsing middleware.
 *
 * A PHPUnit run has no real request body : `request_parse_body()` is replaced by a parser that
 * returns what PHP would have parsed — or throws what PHP would have thrown. The parent
 * constructor is bypassed through reflection, as for the other middlewares.
 */
#[CoversClass( MultipartBodyParsing::class )]
class MultipartBodyParsingTest extends TestCase
{
    public function testTheConstructorReadsItsSettingsAndParsesWithPhp() :void
    {
        $middleware = new MultipartBodyParsing( ControllerContainer::create() , [ MultipartBodyParsing::ENABLED => false , MultipartBodyParsing::MAX_BYTES => 1024 , MultipartBodyParsing::ROUTES => [ '/medias' => 4096 ] ] ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertFalse( $read( 'enabled' ) ) ;
        $this->assertSame( 1024 , $read( 'maxBytes' ) ) ;
        $this->assertSame( [ '/medias' => 4096 ] , $read( 'routes' ) ) ;
        $this->assertInstanceOf( Closure::class , $read( 'parser' ) ) ;
    }

    public function testMistypedSettingsFallBackOnTheDefaults() :void
    {
        $middleware = new MultipartBodyParsing( ControllerContainer::create() , [ MultipartBodyParsing::ENABLED => 1 , MultipartBodyParsing::MAX_BYTES => -5 , MultipartBodyParsing::ROUTES => '/medias' ] ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertTrue( $read( 'enabled' ) ) ;
        $this->assertSame( MaxBodySize::DEFAULT_MAX_BYTES , $read( 'maxBytes' ) ) ;
        $this->assertSame( [] , $read( 'routes' ) ) ;
    }

    /**
     * The options each call of the parser received.
     *
     * @var list<array<string, string>>
     */
    private array $parserCalls = [] ;

    /**
     * The request the handler received, null when the chain was cut.
     */
    private ?ServerRequestInterface $received = null ;

    /**
     * The temporary files of the test, deleted after each test.
     *
     * @var list<string>
     */
    private array $temporaryFiles = [] ;

    public function testAPostPassesUntouched() :void
    {
        $request  = $this->createRequest( 'POST' ) ;
        $response = $this->createMiddleware()->process( $request , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [] , $this->parserCalls ) ;
        $this->assertSame( $request , $this->received ) ;
    }

    /**
     * A read carries no body worth reading, and reading it — before the authentication — would
     * let anyone have files written to the disk.
     */
    public function testAReadPassesUntouched() :void
    {
        foreach( [ 'GET' , 'HEAD' , 'OPTIONS' ] as $method )
        {
            $request = $this->createRequest( $method ) ;

            $this->createMiddleware()->process( $request , $this->createHandler() ) ;

            $this->assertSame( $request , $this->received , "$method must pass untouched" ) ;
        }

        $this->assertSame( [] , $this->parserCalls ) ;
    }

    public function testAMethodWrittenInLowerCaseIsRead() :void
    {
        $this->createMiddleware( fields: [ 'title' => 'Front' ] )->process( $this->createRequest( 'put' ) , $this->createHandler() ) ;

        $this->assertCount( 1 , $this->parserCalls ) ;
        $this->assertSame( [ 'title' => 'Front' ] , $this->received?->getParsedBody() ) ;
    }

    public function testTheKillSwitchLetsEverythingThrough() :void
    {
        $request = $this->createRequest( 'PUT' ) ;

        $this->createMiddleware( enabled: false , fields: [ 'title' => 'Front' ] )->process( $request , $this->createHandler() ) ;

        $this->assertSame( [] , $this->parserCalls ) ;
        $this->assertSame( $request , $this->received ) ;
    }

    public function testABodyThatIsNotMultipartPassesUntouched() :void
    {
        $request = $this->createRequest( 'PUT' , MediaType::JSON ) ;

        $this->createMiddleware()->process( $request , $this->createHandler() ) ;

        $this->assertSame( [] , $this->parserCalls ) ;
        $this->assertSame( $request , $this->received ) ;
    }

    public function testTheFieldsAndTheFilesOfAPutReachTheController() :void
    {
        $photo = $this->createTemporaryFile( 'front' ) ;

        $this->createMiddleware( fields: [ 'title' => 'Front' ] , files: [ 'photo' => $this->fileEntry( 'front.jpg' , $photo ) ] )
             ->process( $this->createRequest( 'PUT' ) , $this->createHandler() ) ;

        $this->assertNotNull( $this->received ) ;
        $this->assertSame( [ 'title' => 'Front' ] , $this->received->getParsedBody() ) ;

        $uploaded = $this->received->getUploadedFiles()[ 'photo' ] ?? null ;

        $this->assertInstanceOf( UploadedFileInterface::class , $uploaded ) ;
        $this->assertSame( 'front.jpg' , $uploaded->getClientFilename() ) ;
        $this->assertSame( 'front'     , (string) $uploaded->getStream() ) ;
    }

    public function testAPatchIsReadWhateverTheCaseAndTheParametersOfItsType() :void
    {
        $this->createMiddleware( fields: [ 'title' => 'Front' ] )
             ->process( $this->createRequest( 'PATCH' , 'Multipart/Form-Data ; boundary=----a1b2' ) , $this->createHandler() ) ;

        $this->assertCount( 1 , $this->parserCalls ) ;
        $this->assertSame( [ 'title' => 'Front' ] , $this->received?->getParsedBody() ) ;
    }

    public function testADeleteIsRead() :void
    {
        $this->createMiddleware( fields: [ 'reason' => 'Duplicate' ] )
             ->process( $this->createRequest( 'DELETE' ) , $this->createHandler() ) ;

        $this->assertSame( [ 'reason' => 'Duplicate' ] , $this->received?->getParsedBody() ) ;
    }

    /**
     * The ceiling holds even for a body without `Content-Length`, which MaxBodySize lets
     * through.
     */
    public function testTheCeilingIsGivenToPhp() :void
    {
        $this->createMiddleware( maxBytes: 4096 )->process( $this->createRequest( 'PUT' ) , $this->createHandler() ) ;

        $this->assertSame( [ [ IniOptions::POST_MAX_SIZE => '4096' ] ] , $this->parserCalls ) ;
    }

    public function testThePathOfARouteGivesItsCeilingToPhp() :void
    {
        $middleware = $this->createMiddleware( maxBytes: 4096 , routes: [ [ MaxBodySize::PATH => '/uploads' , MaxBodySize::MAX_BYTES => 65536 ] ] ) ;

        $middleware->process( $this->createRequest( 'PUT' , path: '/uploads/a1b2' ) , $this->createHandler() ) ;

        $this->assertSame( [ [ IniOptions::POST_MAX_SIZE => '65536' ] ] , $this->parserCalls ) ;
    }

    public function testAPathNoRouteCoversKeepsTheGeneralCeiling() :void
    {
        $middleware = $this->createMiddleware( maxBytes: 4096 , routes: [ [ MaxBodySize::PATH => '/uploads' , MaxBodySize::MAX_BYTES => 65536 ] ] ) ;

        $middleware->process( $this->createRequest( 'PUT' , path: '/uploadsX/a1b2' ) , $this->createHandler() ) ;

        $this->assertSame( [ [ IniOptions::POST_MAX_SIZE => '4096' ] ] , $this->parserCalls ) ;
    }

    public function testABodyPhpCannotReadIsRefused() :void
    {
        $middleware = $this->createMiddleware( failure: new RequestParseBodyException( 'Missing boundary in multipart/form-data POST data' ) ) ;
        $response   = $middleware->process( $this->createRequest( 'PUT' ) , $this->createHandler() ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;
        $this->assertIsArray( $body ) ;
        $this->assertSame( ApiReason::MULTIPART_BODY_INVALID , $body[ Output::REASON ] ?? null ) ;
        $this->assertNull( $this->received ) ;
    }

    /**
     * The parsed body is never left `null` : a `null` one would send the fingerprint of the
     * replay back to the raw body — empty once PHP has read it.
     */
    public function testAnUnexpectedResultGivesAnEmptyBodyAndNoFile() :void
    {
        $middleware = $this->createMiddleware() ;

        new ReflectionClass( MultipartBodyParsing::class )->getProperty( 'parser' )->setValue( $middleware , static fn( array $options ) :array => [ 'broken' ] ) ;

        $middleware->process( $this->createRequest( 'PUT' ) , $this->createHandler() ) ;

        $this->assertSame( [] , $this->received?->getParsedBody() ) ;
        $this->assertSame( [] , $this->received?->getUploadedFiles() ) ;
    }

    /**
     * 🚨 The reason this middleware exists : the same form, sent twice, carries two different
     * boundaries. Read, both sends give the same fingerprint, and the replay of the
     * `Idempotency-Key` gets the first answer instead of `422 idempotency_key_reused`.
     */
    public function testTheSameFormSentTwiceGivesTheSameFingerprint() :void
    {
        $photo  = $this->createTemporaryFile( 'front' ) ;
        $fields = [ 'title' => 'Front' ] ;
        $files  = [ 'photo' => $this->fileEntry( 'front.jpg' , $photo ) ] ;

        $this->createMiddleware( fields: $fields , files: $files )->process( $this->createRequest( 'PUT' , body: '--a1b2 …' ) , $this->createHandler() ) ;
        $first = idempotencyFingerprint( $this->received ?? $this->createRequest( 'PUT' ) ) ;

        $this->createMiddleware( fields: $fields , files: $files )->process( $this->createRequest( 'PUT' , body: '--c3d4 …' ) , $this->createHandler() ) ;
        $second = idempotencyFingerprint( $this->received ?? $this->createRequest( 'PUT' ) ) ;

        $this->assertSame( $first , $second ) ;
    }

    public function testAnotherFileGivesAnotherFingerprint() :void
    {
        $fields = [ 'title' => 'Front' ] ;

        $this->createMiddleware( fields: $fields , files: [ 'photo' => $this->fileEntry( 'front.jpg' , $this->createTemporaryFile( 'front' ) ) ] )
             ->process( $this->createRequest( 'PUT' ) , $this->createHandler() ) ;
        $first = idempotencyFingerprint( $this->received ?? $this->createRequest( 'PUT' ) ) ;

        $this->createMiddleware( fields: $fields , files: [ 'photo' => $this->fileEntry( 'front.jpg' , $this->createTemporaryFile( 'back' ) ) ] )
             ->process( $this->createRequest( 'PUT' ) , $this->createHandler() ) ;
        $second = idempotencyFingerprint( $this->received ?? $this->createRequest( 'PUT' ) ) ;

        $this->assertNotSame( $first , $second ) ;
    }

    protected function tearDown() :void
    {
        foreach( $this->temporaryFiles as $file )
        {
            if( is_file( $file ) )
            {
                unlink( $file ) ;
            }
        }
    }

    /**
     * Creates the middleware with a parser returning the given fields and files, or throwing
     * the given failure.
     *
     * @param array<array-key, mixed> $fields
     * @param array<array-key, mixed> $files
     * @param array<mixed>            $routes
     */
    private function createMiddleware
    (
        bool                        $enabled  = true ,
        int                         $maxBytes = 2097152 ,
        array                       $fields   = [] ,
        array                       $files    = [] ,
        ?RequestParseBodyException  $failure  = null ,
        array                       $routes   = [] ,
    )
    :MultipartBodyParsing
    {
        $this->received = null ;

        $ref        = new ReflectionClass( MultipartBodyParsing::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $calls = &$this->parserCalls ;

        $ref->getProperty( 'enabled'  )->setValue( $middleware , $enabled  ) ;
        $ref->getProperty( 'maxBytes' )->setValue( $middleware , $maxBytes ) ;
        $ref->getProperty( 'routes'   )->setValue( $middleware , $routes   ) ;
        $ref->getProperty( 'parser'   )->setValue( $middleware , static function( array $options ) use ( &$calls , $fields , $files , $failure ) :array
        {
            $calls[] = $options ;

            if( $failure !== null )
            {
                throw $failure ;
            }

            return [ $fields , $files ] ;
        }) ;

        return $middleware ;
    }

    /**
     * A handler that keeps the request it receives and answers 200.
     */
    private function createHandler() :RequestHandlerInterface
    {
        return new class( $this->received ) implements RequestHandlerInterface
        {
            public function __construct( private ?ServerRequestInterface &$received ) {}

            public function handle( ServerRequestInterface $request ) :ResponseInterface
            {
                $this->received = $request ;
                return new Response( HttpStatusCode::OK ) ;
            }
        } ;
    }

    private function createRequest
    (
        string $method      = 'PUT' ,
        string $contentType = MediaType::MULTIPART_FORM_DATA . '; boundary=----a1b2' ,
        string $body        = '' ,
        string $path        = '/appointments/a1b2' ,
    )
    :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( $method , $path )
                                         ->withHeader( HttpHeader::CONTENT_TYPE , $contentType )
                                         ->withBody( new StreamFactory()->createStream( $body ) ) ;
    }

    private function createTemporaryFile( string $content ) :string
    {
        $path = tempnam( sys_get_temp_dir() , 'mbp' ) ;

        $this->assertIsString( $path ) ;

        file_put_contents( $path , $content ) ;

        return $this->temporaryFiles[] = $path ;
    }

    /**
     * One file as PHP parses it.
     *
     * @return array<string, int|string>
     */
    private function fileEntry( string $name , string $path ) :array
    {
        return [ 'name' => $name , 'type' => 'image/jpeg' , 'tmp_name' => $path , 'error' => UPLOAD_ERR_OK , 'size' => (int) filesize( $path ) ] ;
    }
}
