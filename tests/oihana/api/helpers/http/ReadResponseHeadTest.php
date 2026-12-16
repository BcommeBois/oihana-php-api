<?php

namespace tests\oihana\api\helpers\http ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\StreamInterface ;

use RuntimeException ;

use Slim\Psr7\Response ;

use function oihana\api\helpers\http\readResponseHead ;

/**
 * The first bytes of the body of a response, read without taking them from the client.
 */
#[CoversFunction( 'oihana\api\helpers\http\readResponseHead' )]
final class ReadResponseHeadTest extends TestCase
{
    public function testTheHeadIsReadFromTheStartOfTheBody() :void
    {
        $response = new Response() ;
        $response->getBody()->write( '{"status":200,"count":3}' ) ;

        $this->assertSame( '{"status"' , readResponseHead( $response , 9 ) ) ;
    }

    public function testTheBodyIsLeftWhereItWas() :void
    {
        $response = new Response() ;
        $response->getBody()->write( 'abcdef' ) ;
        $response->getBody()->seek( 2 ) ;

        readResponseHead( $response , 4 ) ;

        $this->assertSame( 2 , $response->getBody()->tell() ) ;
        $this->assertSame( 'abcdef' , (string) $response->getBody() ) ;
    }

    public function testAShortBodyIsReadWhole() :void
    {
        $response = new Response() ;
        $response->getBody()->write( 'ok' ) ;

        $this->assertSame( 'ok' , readResponseHead( $response , 1024 ) ) ;
    }

    public function testAnEmptyBodyGivesAnEmptyString() :void
    {
        $this->assertSame( '' , readResponseHead( new Response() , 1024 ) ) ;
    }

    public function testALengthThatIsNotPositiveReadsNothing() :void
    {
        $response = new Response() ;
        $response->getBody()->write( 'ok' ) ;

        $this->assertNull( readResponseHead( $response , 0 ) ) ;
    }

    public function testABodyThatCannotBeSoughtIsNeverRead() :void
    {
        $body = $this->createMock( StreamInterface::class ) ;
        $body->method( 'isSeekable' )->willReturn( false ) ;
        $body->method( 'isReadable' )->willReturn( true ) ;
        $body->expects( $this->never() )->method( 'read' ) ;

        $this->assertNull( readResponseHead( new Response()->withBody( $body ) , 1024 ) ) ;
    }

    public function testABodyThatCannotBeReadIsNeverRead() :void
    {
        $body = $this->createMock( StreamInterface::class ) ;
        $body->method( 'isSeekable' )->willReturn( true ) ;
        $body->method( 'isReadable' )->willReturn( false ) ;
        $body->expects( $this->never() )->method( 'read' ) ;

        $this->assertNull( readResponseHead( new Response()->withBody( $body ) , 1024 ) ) ;
    }

    public function testAFailingBodyGivesNothing() :void
    {
        $body = $this->createStub( StreamInterface::class ) ;
        $body->method( 'isSeekable' )->willReturn( true ) ;
        $body->method( 'isReadable' )->willReturn( true ) ;
        $body->method( 'read' )->willThrowException( new RuntimeException( 'broken' ) ) ;

        $this->assertNull( readResponseHead( new Response()->withBody( $body ) , 1024 ) ) ;
    }
}
