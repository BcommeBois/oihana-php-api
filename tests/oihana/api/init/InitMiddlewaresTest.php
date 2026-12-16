<?php

namespace tests\oihana\api\init;

use Exception;
use RuntimeException;

use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Views\Twig;

use tests\oihana\api\middlewares\RecordingLogger;

use function oihana\api\init\initMiddlewares;

/**
 * 🚨 A middleware that cannot be built stops the application. The stack is
 * added innermost first, so a factory throwing halfway would leave every outer
 * layer out — routing, CORS, security headers, the error middleware — and the
 * API would go on answering, half protected. The exception must come out.
 */
class InitMiddlewaresTest extends TestCase
{
    public function testAnInvalidAppStopsTheApplication() :void
    {
        $this->expectException( Exception::class );
        $this->expectExceptionMessage( 'invalid App instance' );

        initMiddlewares( new Container( [ App::class => 'not an app' ] ) );
    }

    public function testAMiddlewareThatCannotBeBuiltStopsTheApplication() :void
    {
        $container = new Container
        ([
            App::class  => fn( Container $container ) :App => AppFactory::createFromContainer( $container ) ,
            // The Twig view is built while the stack is registered : the first factory
            // that refuses, as the CSRF guard did without a session.
            Twig::class => fn() => throw new RuntimeException( 'the view refuses to be born' ) ,
        ]);

        $this->expectException( RuntimeException::class );
        $this->expectExceptionMessage( 'the view refuses to be born' );

        initMiddlewares( $container );
    }

    public function testTheFailureIsWrittenToTheLoggerBeforeTheApplicationStops() :void
    {
        $logger = new RecordingLogger() ;

        try
        {
            initMiddlewares( new Container( [ App::class => 'not an app' , LoggerInterface::class => $logger ] ) ) ;
            $this->fail( 'an invalid App stops the application' ) ;
        }
        catch( Exception )
        {
            $this->assertCount( 1 , $logger->lines ) ;
            $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ) ;
            $this->assertStringStartsWith( 'initMiddlewares failed, the application stops : ' , $logger->lines[ 0 ][ 'message' ] ) ;
        }
    }
}
