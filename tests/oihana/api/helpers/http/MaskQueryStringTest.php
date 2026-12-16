<?php

namespace tests\oihana\api\helpers\http ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\http\maskQueryString ;

/**
 * A query string made ready for a log : its secret parameters masked, then cut.
 */
#[CoversFunction( 'oihana\api\helpers\http\maskQueryString' )]
final class MaskQueryStringTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function maskedQueries() :array
    {
        return
        [
            'nothing to mask'          => [ 'skin=full&limit=10'                 , 'skin=full&limit=10'                 ] ,
            'a secret'                 => [ 'skin=full&access_token=abc&limit=1' , 'skin=full&access_token=***&limit=1' ] ,
            'any case'                 => [ 'Access_Token=abc'                   , 'Access_Token=***'                   ] ,
            'an encoded name'          => [ 'access%5Ftoken=abc'                 , 'access%5Ftoken=***'                 ] ,
            'a list'                   => [ 'token[]=a&token[]=b'                , 'token[]=***&token[]=***'            ] ,
            'an encoded list'          => [ 'token%5B%5D=a'                      , 'token%5B%5D=***'                    ] ,
            'a secret without a value' => [ 'token'                              , 'token=***'                          ] ,
            'an empty value'           => [ 'token='                             , 'token=***'                          ] ,
            'a name that only starts'  => [ 'tokens=a&mytoken=b'                 , 'tokens=a&mytoken=b'                 ] ,
            'a value named like one'   => [ 'filter=token'                       , 'filter=token'                       ] ,
            'an empty string'          => [ ''                                   , ''                                   ] ,
        ] ;
    }

    #[DataProvider( 'maskedQueries' )]
    public function testTheSecretParametersAreMasked( string $query , string $expected ) :void
    {
        $this->assertSame( $expected , maskQueryString( $query , [ 'access_token' , 'token' ] , 0 , '***' , '…' ) ) ;
    }

    public function testTheNamesToMaskAreMatchedWithoutRegardToCase() :void
    {
        $this->assertSame( 'password=***' , maskQueryString( 'password=x' , [ 'PASSWORD' ] , 0 , '***' , '…' ) ) ;
    }

    public function testALongStringIsCutAndMarked() :void
    {
        $this->assertSame( 'filter=aaaaa…' , maskQueryString( 'filter=' . str_repeat( 'a' , 20 ) , [] , 12 , '***' , '…' ) ) ;
    }

    public function testAStringOfTheLengthIsKeptWhole() :void
    {
        $this->assertSame( 'limit=10' , maskQueryString( 'limit=10' , [] , 8 , '***' , '…' ) ) ;
    }

    public function testTheLengthIsCountedInCharacters() :void
    {
        $this->assertSame( 'q=éé…' , maskQueryString( 'q=ééé' , [] , 4 , '***' , '…' ) ) ;
    }

    public function testTheMaskIsAppliedBeforeTheCut() :void
    {
        $this->assertSame( 'token=***' , maskQueryString( 'token=' . str_repeat( 's' , 50 ) , [ 'token' ] , 20 , '***' , '…' ) ) ;
    }

    public function testNoLengthKeepsItWhole() :void
    {
        $query = 'filter=' . str_repeat( 'a' , 2000 ) ;

        $this->assertSame( $query , maskQueryString( $query , [] , 0 , '***' , '…' ) ) ;
    }
}
