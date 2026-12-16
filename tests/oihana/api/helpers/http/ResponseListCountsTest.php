<?php

namespace tests\oihana\api\helpers\http ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Response ;

use function oihana\api\helpers\http\responseListCounts ;

/**
 * The `count` and the `total` of a list, read in its envelope without decoding the body.
 */
#[CoversFunction( 'oihana\api\helpers\http\responseListCounts' )]
final class ResponseListCountsTest extends TestCase
{
    public function testTheCountAndTheTotalOfAListAreRead() :void
    {
        $body = '{"status":200,"url":"https://example.test/products","count":500,"total":12000,"result":[{"_key":"1"}]}' ;

        $this->assertSame( [ 'count' => 500 , 'total' => 12000 ] , responseListCounts( $this->response( $body ) , 1024 ) ) ;
    }

    public function testAPrettyPrintedEnvelopeIsRead() :void
    {
        $body = "{\n    \"status\": 200,\n    \"count\": 3,\n    \"total\": 3,\n    \"result\": []\n}" ;

        $this->assertSame( [ 'count' => 3 , 'total' => 3 ] , responseListCounts( $this->response( $body ) , 1024 ) ) ;
    }

    public function testADocumentGivesNothing() :void
    {
        $this->assertSame( [] , responseListCounts( $this->response( '{"status":200,"result":{"_key":"1","name":"Pine"}}' ) , 1024 ) ) ;
    }

    public function testACountInsideTheResultIsNeverTakenForTheEnvelope() :void
    {
        $body = '{"status":200,"url":"https://example.test/products/1","result":{"_key":"1","count":7,"total":9}}' ;

        $this->assertSame( [] , responseListCounts( $this->response( $body ) , 1024 ) ) ;
    }

    public function testAFieldNotFoundIsLeftOut() :void
    {
        $this->assertSame( [ 'count' => 2 ] , responseListCounts( $this->response( '{"status":200,"count":2,"result":[]}' ) , 1024 ) ) ;
    }

    public function testOnlyTheHeadIsRead() :void
    {
        $body = '{"status":200,"url":"' . str_repeat( 'a' , 2000 ) . '","count":500,"result":[]}' ;

        $this->assertSame( [] , responseListCounts( $this->response( $body ) , 1024 ) ) ;
    }

    public function testAnEmptyBodyGivesNothing() :void
    {
        $this->assertSame( [] , responseListCounts( new Response() , 1024 ) ) ;
    }

    public function testNoLengthGivesNothing() :void
    {
        $this->assertSame( [] , responseListCounts( $this->response( '{"count":1,"result":[]}' ) , 0 ) ) ;
    }

    private function response( string $body ) :Response
    {
        $response = new Response() ;
        $response->getBody()->write( $body ) ;

        return $response ;
    }
}
