<?php

namespace tests\oihana\api\mail\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\mail\helpers\maskEmailsIn ;

#[CoversFunction( 'oihana\api\mail\helpers\maskEmailsIn' )]
class MaskEmailsInTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function texts() :array
    {
        return
        [
            'no address'             => [ 'Connection timed out'                   , 'Connection timed out'                 ] ,
            'an empty text'          => [ ''                                       , ''                                     ] ,
            'an address in brackets' => [ '550 5.1.1 <alice@example.com>: unknown' , '550 5.1.1 <a•••@example.com>: unknown' ] ,
            'an address in quotes'   => [ 'Refused: "alice+test@example.com".'     , 'Refused: "a•••@example.com".'          ] ,
            'an address ends it'     => [ 'No mailbox for alice@example.com.'      , 'No mailbox for a•••@example.com.'      ] ,
            'several addresses'      => [ 'alice@example.com,bob@example.org'      , 'a•••@example.com,b•••@example.org'     ] ,
            'an accented address'    => [ 'élise@example.com refused'              , 'é•••@example.com refused'              ] ,
            'an at sign alone'       => [ 'code @ 12:30'                           , 'code @ 12:30'                          ] ,
            'bytes out of UTF-8'     => [ "\xE9lise@example.com refused"           , '••• refused'                           ] ,
        ] ;
    }

    #[DataProvider( 'texts' )]
    public function testEveryAddressIsPartlyHidden( string $text , string $expected ) :void
    {
        $this->assertSame( $expected , maskEmailsIn( $text ) ) ;
    }
}
