<?php

namespace tests\oihana\api\controllers ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Log\LogLevel ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;
use Slim\Views\Twig ;

use Twig\Loader\ArrayLoader ;

use oihana\api\controllers\LogsController ;
use oihana\enums\http\HttpStatusCode ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;
use oihana\logging\enums\LoggerParam ;
use oihana\logging\MonoLogManager ;

use tests\oihana\api\middlewares\RecordingLogger ;

/**
 * The log files of the API : listed, counted, read, cleared and deleted, in a folder of their own.
 *
 * @package tests\oihana\api\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( LogsController::class )]
final class LogsControllerTest extends TestCase
{
    private const string FILE = 'api-2026-12-01.log' ;

    private string $dir ;

    protected function setUp() :void
    {
        $this->dir = sys_get_temp_dir() . '/oihana-logs-controller-' . bin2hex( random_bytes( 4 ) ) ;
        mkdir( $this->dir . '/log' , 0777 , true ) ;

        file_put_contents
        (
            $this->dir . '/log/' . self::FILE ,
            "[2026-12-01T10:00:00.000000+00:00] api.INFO: started [] []\n" .
            "[2026-12-01T10:00:01.000000+00:00] api.ERROR: stopped [] []\n"
        ) ;
    }

    protected function tearDown() :void
    {
        foreach ( glob( $this->dir . '/log/*' ) ?: [] as $file )
        {
            chmod( $file , 0644 ) ;
            unlink( $file ) ;
        }

        if ( is_dir( $this->dir . '/log' ) )
        {
            rmdir( $this->dir . '/log' ) ;
        }

        rmdir( $this->dir ) ;
    }

    public function testTheFilesAreCounted() :void
    {
        $this->assertSame( 1 , $this->answered( $this->controller()->count( $this->request() , new Response() ) ) ) ;
    }

    /**
     * The failure goes up to the error handler, which hides a 5xx from the client : the
     * controller never answers the message, and so never the path of the folder.
     */
    public function testAFolderThatCannotBeReadGoesUpToTheErrorHandler() :void
    {
        unlink( $this->dir . '/log/' . self::FILE ) ;
        rmdir( $this->dir . '/log' ) ;

        $this->expectException( DirectoryException::class ) ;

        $this->controller()->count( $this->request() , new Response() ) ;
    }

    public function testTheFilesAreListedInTheirTemplate() :void
    {
        $response = $this->controller()->list( $this->request() , new Response() ) ;

        $this->assertSame( '1 ' . self::FILE . ' /logs' , $this->body( $response ) ) ;
    }

    public function testTheLinesOfAFileAreShownInTheirTemplate() :void
    {
        $response = $this->controller()->get( $this->request( '/logs/' . self::FILE ) , new Response() , [ LogsController::ID => self::FILE ] ) ;

        $this->assertSame( '2 /logs /logs/' . self::FILE , $this->body( $response ) ) ;
    }

    public function testAnUnknownFileIsNotFound() :void
    {
        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->statusOf( $this->controller()->get( $this->request() , new Response() , [ LogsController::ID => 'missing.log' ] ) ) ) ;
    }

    public function testTheLinesOfAFileAreCounted() :void
    {
        $this->assertSame( 2 , $this->answered( $this->controller()->lines( $this->request() , new Response() , [ LogsController::ID => self::FILE ] ) ) ) ;
    }

    public function testTheLinesOfAnUnknownFileAreNotFound() :void
    {
        $response = $this->controller()->lines( $this->request() , new Response() , [ LogsController::ID => 'missing.log' ] ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->statusOf( $response ) ) ;
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertStringNotContainsString( $this->dir , (string) $response->getBody() ) ;
    }

    public function testTheLinesOfTheFolderItselfAreNotFound() :void
    {
        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->statusOf( $this->controller()->lines( $this->request() , new Response() ) ) ) ;
    }

    public function testAFileThatCannotBeReadGoesUpToTheErrorHandler() :void
    {
        chmod( $this->dir . '/log/' . self::FILE , 0000 ) ;

        $this->expectException( FileException::class ) ;

        $this->controller()->lines( $this->request() , new Response() , [ LogsController::ID => self::FILE ] ) ;
    }

    public function testAFileIsClearedAndKept() :void
    {
        $this->assertTrue( $this->answered( $this->controller()->put( $this->request() , new Response() , [ LogsController::ID => self::FILE ] ) ) ) ;
        $this->assertSame( '' , file_get_contents( $this->dir . '/log/' . self::FILE ) ) ;
    }

    public function testAnUnknownFileCannotBeCleared() :void
    {
        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->statusOf( $this->controller()->put( $this->request() , new Response() , [ LogsController::ID => 'missing.log' ] ) ) ) ;
    }

    public function testTheFolderItselfCannotBeCleared() :void
    {
        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->statusOf( $this->controller()->put( $this->request() , new Response() ) ) ) ;
    }

    /**
     * A file that exists is never « not found » : it could not be cleared, which is the
     * server's failure. The path goes to the log, never to the client.
     */
    public function testAFileThatCannotBeWrittenIsAServerErrorWithoutItsPath() :void
    {
        chmod( $this->dir . '/log/' . self::FILE , 0444 ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->controller() ;
        $controller->setLogger( $logger ) ;

        $response = $controller->put( $this->request() , new Response() , [ LogsController::ID => self::FILE ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->statusOf( $response ) ) ;
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertStringContainsString( 'The log file cannot be cleared.' , (string) $response->getBody() ) ;
        $this->assertStringNotContainsString( $this->dir , (string) $response->getBody() ) ;

        $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertStringContainsString( $this->dir . '/log/' . self::FILE , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testAFileIsDeleted() :void
    {
        $this->assertTrue( $this->answered( $this->controller()->delete( $this->request() , new Response() , [ LogsController::ID => self::FILE ] ) ) ) ;
        $this->assertFileDoesNotExist( $this->dir . '/log/' . self::FILE ) ;
    }

    public function testAnUnknownFileCannotBeDeleted() :void
    {
        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->statusOf( $this->controller()->delete( $this->request() , new Response() , [ LogsController::ID => 'missing.log' ] ) ) ) ;
    }

    private function body( ?ResponseInterface $response ) :string
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

        return (string) $response->getBody() ;
    }

    private function controller() :LogsController
    {
        $twig = new Twig( new ArrayLoader
        ([
            'logs/get.twig'  => '{{ count }} {{ basePath }} {{ currentPath }}' ,
            'logs/list.twig' => '{{ count }} {{ files|join(",") }} {{ currentPath }}' ,
        ])) ;

        return new LogsController
        (
            ControllerContainer::create() ,
            new MonoLogManager( [ LoggerParam::DIRECTORY => $this->dir , LoggerParam::PATH => 'log' ] , 'api' ) ,
            [ LogsController::TWIG => $twig ]
        ) ;
    }

    private function request( string $path = '/logs' ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.com' . $path ) ;
    }

    private function answered( ?ResponseInterface $response ) :mixed
    {
        $body = json_decode( $this->body( $response ) , true ) ;

        $this->assertIsArray( $body ) ;

        return $body[ 'result' ] ?? null ;
    }

    private function statusOf( ?ResponseInterface $response ) :int
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        return $response->getStatusCode() ;
    }
}
