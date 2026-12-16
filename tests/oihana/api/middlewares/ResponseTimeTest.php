<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\init\BootTimer ;
use oihana\api\middlewares\ResponseTime ;

use oihana\enums\http\HttpHeader ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Server\RequestHandlerInterface ;

use ReflectionClass ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

/**
 * Tests for the ResponseTime middleware.
 *
 * Uses reflection to bypass the DI-heavy parent constructor and set the
 * configuration directly, so each test runs a deterministic, isolated
 * setup.
 */
#[CoversClass( ResponseTime::class )]
#[AllowMockObjectsWithoutExpectations]
class ResponseTimeTest extends TestCase
{
    /**
     * @throws \ReflectionException
     */
    private function createMiddleware
    (
        bool   $enabled         = true ,
        int    $precision       = 2 ,
        bool   $useServerTiming = false ,
        string $metric          = ResponseTime::DEFAULT_METRIC ,
    )
    :ResponseTime
    {
        $ref        = new ReflectionClass( ResponseTime::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'enabled'         )->setValue( $middleware , $enabled         ) ;
        $ref->getProperty( 'precision'       )->setValue( $middleware , $precision       ) ;
        $ref->getProperty( 'useServerTiming' )->setValue( $middleware , $useServerTiming ) ;
        $ref->getProperty( 'metric'          )->setValue( $middleware , $metric          ) ;

        return $middleware ;
    }

    private function createHandler() :RequestHandlerInterface
    {
        $handler = $this->createMock( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( 200 ) ) ;

        return $handler ;
    }

    /**
     * @param array<string, mixed> $serverParams
     */
    private function dispatch( ResponseTime $middleware , array $serverParams = [] ) :\Psr\Http\Message\ResponseInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://example.test/' , $serverParams ) ;

        return $middleware->process( $request , $this->createHandler() ) ;
    }

    public function testDefaultStampsXResponseTime() :void
    {
        $response = $this->dispatch( $this->createMiddleware() ) ;

        $this->assertTrue ( $response->hasHeader( HttpHeader::X_RESPONSE_TIME ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::SERVER_TIMING   ) ) ;
        $this->assertMatchesRegularExpression
        (
            '/^\d+\.\d{2}ms$/' ,
            $response->getHeaderLine( HttpHeader::X_RESPONSE_TIME )
        ) ;
    }

    public function testDisabledStampsNothing() :void
    {
        $response = $this->dispatch( $this->createMiddleware( enabled: false ) ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::X_RESPONSE_TIME ) ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::SERVER_TIMING   ) ) ;
        $this->assertSame ( 200 , $response->getStatusCode() ) ;
    }

    public function testServerTimingFormat() :void
    {
        $response = $this->dispatch( $this->createMiddleware( useServerTiming: true ) ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::X_RESPONSE_TIME ) ) ;
        $this->assertMatchesRegularExpression
        (
            '/^total;dur=\d+\.\d{2}$/' ,
            $response->getHeaderLine( HttpHeader::SERVER_TIMING )
        ) ;
    }

    /**
     * 🔑 The `boot` metric tells a slow framework start from a slow route : it is
     * the time between the SAPI stamping the request and the first middleware
     * seeing it, and it comes first in the header.
     */
    public function testServerTimingTellsTheBootFromTheApp() :void
    {
        $response = $this->dispatch( $this->createMiddleware( useServerTiming: true ) , [ 'REQUEST_TIME_FLOAT' => microtime( true ) - 0.1 ] ) ;

        $this->assertMatchesRegularExpression
        (
            '/^boot;dur=(\d+\.\d{2}), total;dur=\d+\.\d{2}$/' ,
            $response->getHeaderLine( HttpHeader::SERVER_TIMING )
        ) ;

        preg_match( '/^boot;dur=(\d+\.\d{2})/' , $response->getHeaderLine( HttpHeader::SERVER_TIMING ) , $matches ) ;
        $this->assertGreaterThanOrEqual( 100.0 , (float) $matches[ 1 ] , 'the boot covers the tenth of a second spent before the middleware' ) ;
    }

    /**
     * 🔑 The milestones `main.php` lays follow the boot total, one metric per step,
     * in the order they were laid, before `total`.
     */
    public function testTheBootMilestonesFollowTheBootTotal() :void
    {
        BootTimer::reset() ;
        BootTimer::lap( 'autoload' ) ;
        BootTimer::lap( 'definitions' ) ;

        try
        {
            $response = $this->dispatch( $this->createMiddleware( useServerTiming: true ) , [ 'REQUEST_TIME_FLOAT' => microtime( true ) - 0.1 ] ) ;

            $this->assertMatchesRegularExpression
            (
                '/^boot;dur=\d+\.\d{2}, boot\.autoload;dur=\d+\.\d{2}, boot\.definitions;dur=\d+\.\d{2}, total;dur=\d+\.\d{2}$/' ,
                $response->getHeaderLine( HttpHeader::SERVER_TIMING )
            ) ;
        }
        finally
        {
            BootTimer::reset() ;
        }
    }

    /**
     * A request the SAPI did not stamp gets no boot metric rather than a made-up one.
     */
    public function testNoRequestTimeNoBootMetric() :void
    {
        $response = $this->dispatch( $this->createMiddleware( useServerTiming: true ) ) ;

        $this->assertStringNotContainsString( 'boot' , $response->getHeaderLine( HttpHeader::SERVER_TIMING ) ) ;
    }

    /**
     * `X-Response-Time` keeps its single value : the boot only exists in the
     * `Server-Timing` format, which can carry several metrics.
     */
    public function testXResponseTimeCarriesNoBoot() :void
    {
        $response = $this->dispatch( $this->createMiddleware() , [ 'REQUEST_TIME_FLOAT' => microtime( true ) - 0.1 ] ) ;

        $this->assertFalse( $response->hasHeader( HttpHeader::SERVER_TIMING ) ) ;
        $this->assertMatchesRegularExpression( '/^\d+\.\d{2}ms$/' , $response->getHeaderLine( HttpHeader::X_RESPONSE_TIME ) ) ;
    }

    public function testCustomServerTimingMetric() :void
    {
        $response = $this->dispatch( $this->createMiddleware( useServerTiming: true , metric: 'app' ) ) ;

        $this->assertMatchesRegularExpression
        (
            '/^app;dur=\d+\.\d{2}$/' ,
            $response->getHeaderLine( HttpHeader::SERVER_TIMING )
        ) ;
    }

    public function testPrecisionZeroHasNoDecimals() :void
    {
        $response = $this->dispatch( $this->createMiddleware( precision: 0 ) ) ;

        $this->assertMatchesRegularExpression
        (
            '/^\d+ms$/' ,
            $response->getHeaderLine( HttpHeader::X_RESPONSE_TIME )
        ) ;
    }
}
