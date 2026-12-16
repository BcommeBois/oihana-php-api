<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\middlewares\AcceptMimeTypes ;

use oihana\enums\http\HttpHeader ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

/**
 * Tests for the AcceptMimeTypes middleware.
 *
 * Each case drives a request through the middleware and reads back the
 * `format` attribute the (capturing) handler received — that attribute is
 * the middleware's whole contract.
 */
#[CoversClass( AcceptMimeTypes::class )]
class AcceptMimeTypesTest extends TestCase
{
    /**
     * Runs the middleware and returns the `format` attribute seen by the
     * downstream handler.
     */
    private function resolveFormat( ?string $accept = null , ?string $formatParam = null ) :mixed
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://example.test/resource' ) ;

        if( $accept !== null )
        {
            $request = $request->withHeader( HttpHeader::ACCEPT , $accept ) ;
        }

        if( $formatParam !== null )
        {
            $request = $request->withQueryParams( [ AcceptMimeTypes::FORMAT => $formatParam ] ) ;
        }

        $handler = new class implements RequestHandlerInterface
        {
            public mixed $format = '__unset__' ;

            public function handle( ServerRequestInterface $request ) :ResponseInterface
            {
                $this->format = $request->getAttribute( AcceptMimeTypes::FORMAT ) ;

                return new Response( 200 ) ;
            }
        } ;

        new AcceptMimeTypes()->process( $request , $handler ) ;

        return $handler->format ;
    }

    public function testJsonAcceptResolvesToJson() :void
    {
        $this->assertSame( AcceptMimeTypes::JSON , $this->resolveFormat( 'application/json' ) ) ;
    }

    public function testCsvAcceptResolvesToCsv() :void
    {
        $this->assertSame( AcceptMimeTypes::CSV , $this->resolveFormat( 'text/csv' ) ) ;
    }

    public function testXmlAcceptResolvesToXml() :void
    {
        $this->assertSame( AcceptMimeTypes::XML , $this->resolveFormat( 'application/xml' ) ) ;
    }

    public function testQualityValuesAreHonoured() :void
    {
        // CSV defaults to q=1.0, JSON is explicitly lowered — CSV wins.
        $this->assertSame( AcceptMimeTypes::CSV , $this->resolveFormat( 'application/json;q=0.9, text/csv' ) ) ;
    }

    public function testSurroundingWhitespaceIsTolerated() :void
    {
        $this->assertSame( AcceptMimeTypes::JSON , $this->resolveFormat( '  application/json  ' ) ) ;
    }

    public function testWildcardFallsBackToPreferredFormat() :void
    {
        // `*​/*` matches the first available media type (JSON, the API default).
        $this->assertSame( AcceptMimeTypes::JSON , $this->resolveFormat( '*/*' ) ) ;
    }

    public function testUnsupportedAcceptResolvesToNull() :void
    {
        $this->assertNull( $this->resolveFormat( 'text/html' ) ) ;
    }

    public function testNoAcceptHeaderResolvesToNull() :void
    {
        $this->assertNull( $this->resolveFormat() ) ;
    }

    public function testFormatQueryParameterOverridesAcceptHeader() :void
    {
        $this->assertSame( AcceptMimeTypes::XML , $this->resolveFormat( 'application/json' , AcceptMimeTypes::XML ) ) ;
    }

    public function testFormatQueryParameterWinsWithoutAcceptHeader() :void
    {
        $this->assertSame( AcceptMimeTypes::CSV , $this->resolveFormat( null , AcceptMimeTypes::CSV ) ) ;
    }

    public function testUnknownFormatQueryParameterIsIgnored() :void
    {
        // A token the API cannot produce never reaches the attribute : the negotiated one stands.
        $this->assertSame( AcceptMimeTypes::JSON , $this->resolveFormat( 'application/json' , 'yaml' ) ) ;
        $this->assertNull( $this->resolveFormat( null , 'yaml' ) ) ;
    }
}
