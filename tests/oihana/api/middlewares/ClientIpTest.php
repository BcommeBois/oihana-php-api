<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\middlewares\ClientIp ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use ReflectionClass ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * Tests for the ClientIp middleware.
 *
 * Uses reflection to bypass the DI-heavy parent constructor and set the
 * trusted-proxy configuration directly, so every test runs a deterministic,
 * isolated trust model. A capturing handler reads back the resolved IP the
 * middleware stamped on the request.
 */
#[CoversClass( ClientIp::class )]
#[AllowMockObjectsWithoutExpectations]
class ClientIpTest extends TestCase
{
    public function testTheConstructorReadsItsSettings() :void
    {
        $middleware = new ClientIp( ControllerContainer::create() , [ ClientIp::TRUSTED_PROXIES => [ '10.0.0.1' , 42 ] , ClientIp::ALLOW_PRIVATE => false , ClientIp::USE_FORWARDED => true ] ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertSame( [ '10.0.0.1' ] , $read( 'trustedProxies' ) ) ;
        $this->assertFalse( $read( 'allowPrivate' ) ) ;
        $this->assertTrue( $read( 'useForwarded' ) ) ;
    }

    public function testAMistypedListOfProxiesTrustsNone() :void
    {
        $middleware = new ClientIp( ControllerContainer::create() , [ ClientIp::TRUSTED_PROXIES => '10.0.0.1' ] ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertSame( [] , $read( 'trustedProxies' ) ) ;
        $this->assertTrue( $read( 'allowPrivate' ) ) ;
        $this->assertFalse( $read( 'useForwarded' ) ) ;
    }

    /**
     * Creates a ClientIp middleware with the given trust config, bypassing
     * the parent constructor.
     *
     * @param list<string> $trustedProxies
     *
     * @throws \ReflectionException
     */
    private function createMiddleware( array $trustedProxies = [] , bool $allowPrivate = true , bool $useForwarded = false ) :ClientIp
    {
        $ref        = new ReflectionClass( ClientIp::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'allowPrivate'   )->setValue( $middleware , $allowPrivate   ) ;
        $ref->getProperty( 'trustedProxies' )->setValue( $middleware , $trustedProxies ) ;
        $ref->getProperty( 'useForwarded'   )->setValue( $middleware , $useForwarded   ) ;

        return $middleware ;
    }

    /**
     * Builds a request with the given REMOTE_ADDR and optional
     * X-Forwarded-For header.
     */
    private function request( string $remoteAddr , ?string $forwardedFor = null ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()
            ->createServerRequest( 'GET' , 'https://example.test/' , [ 'REMOTE_ADDR' => $remoteAddr ] ) ;

        return $forwardedFor === null ? $request : $request->withHeader( 'X-Forwarded-For' , $forwardedFor ) ;
    }

    /**
     * Runs the middleware and returns the IP it stamped on the request.
     */
    private function resolve( ClientIp $middleware , ServerRequestInterface $request ) :mixed
    {
        $handler = new class implements RequestHandlerInterface
        {
            public mixed $stamped = '__unset__' ;

            public function handle( ServerRequestInterface $request ) :ResponseInterface
            {
                $this->stamped = ClientIp::from( $request ) ;

                return new Response( 200 ) ;
            }
        } ;

        $middleware->process( $request , $handler ) ;

        return $handler->stamped ;
    }

    public function testLegacyModeTrustsForwardedHeader() :void
    {
        // Empty trusted list → header trusted as-is (spoofable, legacy).
        $middleware = $this->createMiddleware() ;
        $request    = $this->request( '10.0.0.1' , '203.0.113.7' ) ;

        $this->assertSame( '203.0.113.7' , $this->resolve( $middleware , $request ) ) ;
    }

    public function testTrustedProxyWalksTheForwardedChain() :void
    {
        // Direct hop 10.0.0.1 is trusted → the chain is walked, the real
        // client (203.0.113.7) is returned.
        $middleware = $this->createMiddleware( [ '10.0.0.0/8' ] ) ;
        $request    = $this->request( '10.0.0.1' , '203.0.113.7, 10.0.0.1' ) ;

        $this->assertSame( '203.0.113.7' , $this->resolve( $middleware , $request ) ) ;
    }

    public function testSpoofIgnoredWhenDirectHopIsNotTrusted() :void
    {
        // REMOTE_ADDR is a public address NOT in the trusted list → every
        // forwarded header is ignored, REMOTE_ADDR wins. A spoofed XFF
        // cannot override it.
        $middleware = $this->createMiddleware( [ '10.0.0.0/8' ] ) ;
        $request    = $this->request( '198.51.100.9' , '1.2.3.4' ) ;

        $this->assertSame( '198.51.100.9' , $this->resolve( $middleware , $request ) ) ;
    }

    public function testNoForwardedHeaderFallsBackToRemoteAddr() :void
    {
        $middleware = $this->createMiddleware( [ '10.0.0.0/8' ] ) ;
        $request    = $this->request( '198.51.100.9' ) ;

        $this->assertSame( '198.51.100.9' , $this->resolve( $middleware , $request ) ) ;
    }

    public function testFromReturnsNullWhenAttributeAbsent() :void
    {
        // No middleware run → attribute never stamped.
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://example.test/' ) ;

        $this->assertNull( ClientIp::from( $request ) ) ;
    }

    public function testFromReturnsNullForNullRequest() :void
    {
        $this->assertNull( ClientIp::from( null ) ) ;
    }

    public function testFromReturnsNullForEmptyStringAttribute() :void
    {
        $request = new ServerRequestFactory()
            ->createServerRequest( 'GET' , 'https://example.test/' )
            ->withAttribute( ClientIp::ATTRIBUTE , '' ) ;

        $this->assertNull( ClientIp::from( $request ) ) ;
    }
}
