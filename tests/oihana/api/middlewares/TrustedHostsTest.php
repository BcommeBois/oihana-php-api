<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\middlewares\TrustedHosts ;

use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use ReflectionClass ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * Tests for the TrustedHosts middleware.
 *
 * Uses reflection to bypass the DI-heavy parent constructor and set the
 * configuration directly, so every test runs a deterministic, isolated
 * allowlist. The matching logic itself (port stripping, wildcards, IPv6) is
 * covered by the `oihana/php-middleware` helper tests — here we only assert
 * the middleware behaviour : short-circuit with 400, pass-through, kill switch.
 */
#[CoversClass( TrustedHosts::class )]
#[AllowMockObjectsWithoutExpectations]
class TrustedHostsTest extends TestCase
{
    public function testTheConstructorReadsItsSettings() :void
    {
        $middleware = new TrustedHosts( ControllerContainer::create() , [ TrustedHosts::ENABLED => false , TrustedHosts::ALLOWED_HOSTS => [ 'api.example.com' , 1 ] ] ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertFalse( $read( 'enabled' ) ) ;
        $this->assertSame( [ 'api.example.com' ] , $read( 'allowedHosts' ) ) ;
    }

    public function testMistypedSettingsFallBackOnTheDefaults() :void
    {
        $middleware = new TrustedHosts( ControllerContainer::create() , [ TrustedHosts::ENABLED => 'no' , TrustedHosts::ALLOWED_HOSTS => 'api.example.com' ] ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertTrue( $read( 'enabled' ) ) ;
        $this->assertSame( [] , $read( 'allowedHosts' ) ) ;
    }

    /**
     * Creates a TrustedHosts middleware with the given configuration,
     * bypassing the parent constructor.
     *
     * @param list<string> $allowedHosts
     *
     * @throws \ReflectionException
     */
    private function createMiddleware( bool $enabled = true , array $allowedHosts = [ 'example.com' ] ) :TrustedHosts
    {
        $ref        = new ReflectionClass( TrustedHosts::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'enabled'      )->setValue( $middleware , $enabled      ) ;
        $ref->getProperty( 'allowedHosts' )->setValue( $middleware , $allowedHosts ) ;

        return $middleware ;
    }

    /**
     * Creates a handler that always answers 200. Used to confirm the
     * request was forwarded (vs short-circuited with 400).
     */
    private function createHandler() :RequestHandlerInterface
    {
        $handler = $this->createMock( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( HttpStatusCode::OK ) ) ;

        return $handler ;
    }

    private function requestWithHost( ?string $value ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://example.com/login' ) ;

        // ServerRequestFactory stamps a Host from the URI — drop it first so a
        // null $value means "no Host header at all".
        $request = $request->withoutHeader( HttpHeader::HOST ) ;

        return $value === null ? $request : $request->withHeader( HttpHeader::HOST , $value ) ;
    }

    public function testTrustedHostPassesThrough() :void
    {
        $response = $this->createMiddleware( allowedHosts: [ 'example.com' ] )
                         ->process( $this->requestWithHost( 'example.com' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testTrustedHostWithPortPassesThrough() :void
    {
        $response = $this->createMiddleware( allowedHosts: [ 'localhost' ] )
                         ->process( $this->requestWithHost( 'localhost:8000' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testWildcardSubdomainPassesThrough() :void
    {
        $response = $this->createMiddleware( allowedHosts: [ '*.example.com' ] )
                         ->process( $this->requestWithHost( 'api.example.com' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testUntrustedHostIsRejected() :void
    {
        $response = $this->createMiddleware( allowedHosts: [ 'example.com' ] )
                         ->process( $this->requestWithHost( 'attacker.com' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;
    }

    public function testMissingHostIsRejected() :void
    {
        $response = $this->createMiddleware( allowedHosts: [ 'example.com' ] )
                         ->process( $this->requestWithHost( null ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;
    }

    public function testEmptyAllowlistPassesThrough() :void
    {
        $response = $this->createMiddleware( allowedHosts: [] )
                         ->process( $this->requestWithHost( 'attacker.com' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testKillSwitchBypassesTheCheck() :void
    {
        $response = $this->createMiddleware( enabled: false , allowedHosts: [ 'example.com' ] )
                         ->process( $this->requestWithHost( 'attacker.com' ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }
}
