<?php

namespace tests\oihana\api\helpers\routing ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\routing\splitMethodPattern ;

/**
 * A pattern gives its method and its path ; one written wrong gives a path no request has.
 */
#[CoversFunction( 'oihana\\api\\helpers\\routing\\splitMethodPattern' )]
final class SplitMethodPatternTest extends TestCase
{
    /**
     * @return array<string, array{string, array{string|null, string}}>
     */
    public static function patterns() :array
    {
        return
        [
            'no method'           => [ '/login'          , [ null  , '/login'          ] ] ,
            'a method'            => [ 'GET /shops/:id'  , [ 'GET' , '/shops/:id'      ] ] ,
            'in small letters'    => [ 'get   /shops'    , [ 'GET' , '/shops'          ] ] ,
            'the root'            => [ 'GET /'           , [ 'GET' , '/'               ] ] ,
            'no slash'            => [ 'GET shops'       , [ null  , 'GET shops'       ] ] ,
            'a method alone'      => [ 'GET'             , [ null  , 'GET'             ] ] ,
            'two methods'         => [ 'GET,PATCH /shop' , [ null  , 'GET,PATCH /shop' ] ] ,
            'nothing'             => [ ''                , [ null  , ''                ] ] ,
        ] ;
    }

    /**
     * @param array{string|null, string} $expected
     */
    #[DataProvider( 'patterns' )]
    public function testSplits( string $pattern , array $expected ) :void
    {
        $this->assertSame( $expected , splitMethodPattern( $pattern ) ) ;
    }
}
