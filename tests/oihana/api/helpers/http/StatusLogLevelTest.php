<?php

namespace tests\oihana\api\helpers\http ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Log\LogLevel ;

use function oihana\api\helpers\http\statusLogLevel ;

/**
 * The level of a log line, from the HTTP status of the response it tells of.
 */
#[CoversFunction( 'oihana\api\helpers\http\statusLogLevel' )]
final class StatusLogLevelTest extends TestCase
{
    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public static function levels() :array
    {
        return
        [
            'ok'                    => [ 200 , LogLevel::INFO    ] ,
            'no content'            => [ 204 , LogLevel::INFO    ] ,
            'redirect'              => [ 301 , LogLevel::INFO    ] ,
            'last of the 3xx'       => [ 399 , LogLevel::INFO    ] ,
            'bad request'           => [ 400 , LogLevel::WARNING ] ,
            'forbidden'             => [ 403 , LogLevel::WARNING ] ,
            'too many requests'     => [ 429 , LogLevel::WARNING ] ,
            'last of the 4xx'       => [ 499 , LogLevel::WARNING ] ,
            'internal server error' => [ 500 , LogLevel::ERROR   ] ,
            'service unavailable'   => [ 503 , LogLevel::ERROR   ] ,
        ] ;
    }

    #[DataProvider( 'levels' )]
    public function testTheLevelFollowsTheStatus( int $status , string $level ) :void
    {
        $this->assertSame( $level , statusLogLevel( $status ) ) ;
    }
}
