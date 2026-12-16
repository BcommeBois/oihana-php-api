<?php

namespace tests\oihana\api\helpers\http ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Response ;

use function oihana\api\helpers\http\responseReason ;

/**
 * The machine code of a refusal, read in the body of the response.
 */
#[CoversFunction( 'oihana\api\helpers\http\responseReason' )]
final class ResponseReasonTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public static function bodiesWithoutAReason() :array
    {
        return
        [
            'no body'             => [ ''                                   ] ,
            'not JSON'            => [ '<html>Forbidden</html>'             ] ,
            'no reason'           => [ '{"status":403,"details":"No"}'     ] ,
            'an empty reason'     => [ '{"status":403,"reason":""}'         ] ,
            'a reason not a text' => [ '{"status":403,"reason":42}'         ] ,
            'a list'              => [ '["limit_out_of_range"]'             ] ,
        ] ;
    }

    public function testTheReasonIsRead() :void
    {
        $this->assertSame( 'limit_out_of_range' , responseReason( $this->response( '{"status":400,"reason":"limit_out_of_range"}' ) , 8192 ) ) ;
    }

    #[DataProvider( 'bodiesWithoutAReason' )]
    public function testABodyWithoutAReasonGivesNone( string $body ) :void
    {
        $this->assertNull( responseReason( $this->response( $body ) , 8192 ) ) ;
    }

    public function testABodyCutByTheLengthGivesNone() :void
    {
        $this->assertNull( responseReason( $this->response( '{"status":400,"reason":"limit_out_of_range"}' ) , 20 ) ) ;
    }

    public function testABodyThatCannotBeReadGivesNone() :void
    {
        $this->assertNull( responseReason( $this->response( '{"status":400,"reason":"limit_out_of_range"}' ) , 0 ) ) ;
    }

    private function response( string $body ) :Response
    {
        $response = new Response( 400 ) ;
        $response->getBody()->write( $body ) ;

        return $response ;
    }
}
