<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\enums\http\RequestAttribute ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Factory\ServerRequestFactory ;

use function oihana\api\medias\helpers\mediaClientIp ;

/**
 * The IP address of who calls : the one the application resolved, never the one a header claims.
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaClientIp' )]
final class MediaClientIpTest extends TestCase
{
    /**
     * @return array<string, array{mixed, ?string}>
     */
    public static function attributes() :array
    {
        return
        [
            'an address'       => [ '192.0.2.8' , '192.0.2.8' ] ,
            'an empty address' => [ ''          , null        ] ,
            'no address'       => [ null        , null        ] ,
            'no text'          => [ 42          , null        ] ,
        ] ;
    }

    #[DataProvider( 'attributes' )]
    public function testTheAddressTheApplicationResolved( mixed $attribute , ?string $expected ) :void
    {
        $request = new ServerRequestFactory()
            ->createServerRequest( 'GET' , '/medias/1' )
            ->withAttribute( RequestAttribute::CLIENT_IP , $attribute ) ;

        $this->assertSame( $expected , mediaClientIp( $request ) ) ;
    }

    public function testAHeaderIsNeverRead() :void
    {
        $request = new ServerRequestFactory()
            ->createServerRequest( 'GET' , '/medias/1' , [ 'REMOTE_ADDR' => '198.51.100.4' ] )
            ->withHeader( 'X-Forwarded-For' , '203.0.113.9' ) ;

        $this->assertNull( mediaClientIp( $request ) ) ;
    }

    public function testWithoutARequest() :void
    {
        $this->assertNull( mediaClientIp( null ) ) ;
    }
}
