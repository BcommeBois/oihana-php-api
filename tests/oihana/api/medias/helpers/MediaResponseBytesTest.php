<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Response ;

use function oihana\api\medias\helpers\mediaResponseBytes ;

/**
 * The bytes of the file a response gives : the whole of it, even when a piece is sent.
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaResponseBytes' )]
final class MediaResponseBytesTest extends TestCase
{
    /**
     * @return array<string, array{0: int, 1: array<string, string>, 2: ?int}>
     */
    public static function responses() :array
    {
        return
        [
            'a whole file'               => [ 200 , [ 'Content-Length' => '51370' ]                                       , 51370 ] ,
            'a piece'                    => [ 206 , [ 'Content-Length' => '5' , 'Content-Range' => 'bytes 0-4/51370' ] , 51370 ] ,
            'a piece of an unknown file' => [ 206 , [ 'Content-Length' => '5' , 'Content-Range' => 'bytes 0-4/*' ]     , null  ] ,
            'a piece without its range'  => [ 206 , [ 'Content-Length' => '5' ]                                       , null  ] ,
            'no length'                  => [ 200 , []                                                                , null  ] ,
            'a length that is no number' => [ 200 , [ 'Content-Length' => '-1' ]                                       , null  ] ,
        ] ;
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider( 'responses' )]
    public function testTheBytesOfTheWholeFile( int $status , array $headers , ?int $expected ) :void
    {
        $response = new Response( $status ) ;

        foreach ( $headers as $name => $value )
        {
            $response = $response->withHeader( $name , $value ) ;
        }

        $this->assertSame( $expected , mediaResponseBytes( $response ) ) ;
    }
}
