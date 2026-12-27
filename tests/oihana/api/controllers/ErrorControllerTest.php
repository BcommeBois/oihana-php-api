<?php

namespace tests\oihana\api\controllers;

use Exception;
use PDOException;
use ReflectionProperty;
use Stringable;

use oihana\api\controllers\ErrorController;
use oihana\api\enums\ApiReason;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\http\RefusalAssertionTrait;

/**
 * The last-resort error handler.
 *
 * Its status is always an error status, whatever code the exception carries — an ODBC failure carries a
 * SQLSTATE such as `HY000`, which is no HTTP status at all.
 *
 * And a 5xx never hands the raw message of its exception to the client unless the error details are on :
 * that text comes from a failure nobody planned, and goes to the log instead.
 */
#[CoversClass( ErrorController::class )]
class ErrorControllerTest extends TestCase
{
    use RefusalAssertionTrait ;

    private const string MESSAGE = 'SQLSTATE[HY000] the source is unreachable' ;

    /**
     * @return array<string, array{ 0: int|string , 1: int }>
     */
    public static function codes() :array
    {
        return
        [
            'a SQLSTATE, as an ODBC failure carries' => [ 'HY000' , HttpStatusCode::INTERNAL_SERVER_ERROR ] ,
            'a code that is no HTTP status'          => [ 1       , HttpStatusCode::INTERNAL_SERVER_ERROR ] ,
            'a success status'                       => [ 200     , HttpStatusCode::INTERNAL_SERVER_ERROR ] ,
            'no code at all'                         => [ 0       , HttpStatusCode::INTERNAL_SERVER_ERROR ] ,
            'an error status'                        => [ 404     , HttpStatusCode::NOT_FOUND             ] ,
        ] ;
    }

    #[DataProvider( 'codes' )]
    public function testAServerErrorAnswersAnErrorStatus( int|string $code , int $expected ) :void
    {
        $this->assertSame( $expected , $this->answer( $code )->getStatusCode() ) ;
    }

    #[DataProvider( 'codes' )]
    public function testOnlyAClientErrorShowsItsMessageWithoutErrorDetails( int|string $code , int $expected ) :void
    {
        $body = (string) $this->answer( $code )->getBody() ;

        if( $expected >= HttpStatusCode::INTERNAL_SERVER_ERROR )
        {
            $this->assertStringNotContainsString( 'the source is unreachable' , $body , 'a 5xx hides the message of its exception' ) ;
        }
        else
        {
            $this->assertStringContainsString( 'the source is unreachable' , $body , 'a 4xx keeps the message of its exception' ) ;
        }
    }

    #[DataProvider( 'codes' )]
    public function testEveryErrorShowsItsMessageWithErrorDetails( int|string $code , int $expected ) :void
    {
        $this->assertStringContainsString( 'the source is unreachable' , (string) $this->answer( $code , displayErrorDetails : true )->getBody() ) ;
    }

    public function testAHiddenMessageGoesToTheLog() :void
    {
        $logger = $this->logger() ;

        $this->answer( 'HY000' , logger : $logger ) ;

        $this->assertNotEmpty( $logger->lines ) ;
        $this->assertStringContainsString( PDOException::class , $logger->lines[ 0 ] , 'the class of the exception is logged' ) ;
        $this->assertStringContainsString( 'the source is unreachable' , $logger->lines[ 0 ] , 'the message of the exception is logged' ) ;
        $this->assertStringContainsString( __FILE__ , $logger->lines[ 0 ] , 'the file of the exception is logged' ) ;
    }

    public function testNothingIsLoggedWhenLoggingIsOff() :void
    {
        $logger = $this->logger() ;

        $this->answer( 'HY000' , logger : $logger , loggable : false ) ;

        $this->assertSame( [] , $logger->lines ) ;
    }

    public function testAnUnknownRouteAnswersNotFound() :void
    {
        $response = $this->controller()->notFound( new ServerRequestFactory()->createServerRequest( 'GET' , '/nowhere' ) , new Response() ) ;
        $body     = json_decode( (string) $response->getBody() , true ) ;

        $this->assertRefusal( $response , HttpStatusCode::NOT_FOUND , ApiReason::ROUTE_NOT_FOUND ) ;
        $this->assertIsArray( $body ) ;
        $this->assertSame( 'Route not found' , $body[ Output::DETAILS ] ?? null ) ;
    }

    public function testAMethodNotAllowedNamesTheAllowedOnes() :void
    {
        $response = $this->controller()->methodNotAllowed( new ServerRequestFactory()->createServerRequest( 'DELETE' , '/things' ) , new Response() , [ 'GET' , 'POST' ] ) ;
        $body     = json_decode( (string) $response->getBody() , true ) ;

        $this->assertSame( HttpStatusCode::METHOD_NOT_ALLOWED , $response->getStatusCode() ) ;
        $this->assertIsArray( $body ) ;
        $this->assertSame( [ 'GET' , 'POST' ] , $body[ Output::ALLOWED ] ?? null ) ;
        $this->assertSame( 'Method not allowed' , $body[ Output::DETAILS ] ?? null ) ;
    }

    /**
     * Answers an exception carrying the message of {@see self::MESSAGE} and the given code.
     */
    private function answer
    (
        int|string      $code ,
        bool            $displayErrorDetails = false ,
        ?AbstractLogger $logger              = null ,
        bool            $loggable            = true
    )
    : ResponseInterface
    {
        $exception = new PDOException( self::MESSAGE ) ;
        new ReflectionProperty( Exception::class , 'code' )->setValue( $exception , $code ) ;

        $controller = $this->controller() ;
        $controller->loggable = $loggable ;
        new ReflectionProperty( $controller , 'logger' )->setValue( $controller , $logger ?? $this->logger() ) ;

        return $controller->serverError
        (
            new ServerRequestFactory()->createServerRequest( 'GET' , '/things' ) ,
            new Response() ,
            $exception ,
            $displayErrorDetails
        ) ;
    }

    /**
     * The handler without its DI container : nothing it answers depends on it.
     */
    private function controller() :ErrorController
    {
        return new class extends ErrorController
        {
            public function __construct() {}
        } ;
    }

    /**
     * A logger that keeps what it is told.
     */
    private function logger() :AbstractLogger
    {
        return new class extends AbstractLogger
        {
            /** @var string[] */
            public array $lines = [] ;

            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                $this->lines[] = (string) $message ;
            }
        } ;
    }
}
