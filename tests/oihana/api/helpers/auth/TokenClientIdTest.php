<?php

namespace tests\oihana\api\helpers\auth ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\auth\tokenClientId ;

/**
 * The application a token was given to.
 *
 * @package tests\oihana\api\helpers\auth
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\auth\tokenClientId' )]
final class TokenClientIdTest extends TestCase
{
    #[DataProvider( 'claims' )]
    public function testTheApplicationIsReadInTheClaims( ?object $claims , ?string $expected ) :void
    {
        $this->assertSame( $expected , tokenClientId( $claims ) ) ;
    }

    /**
     * @return array<string, array{0:object|null,1:string|null}>
     */
    public static function claims() :array
    {
        return
        [
            'its client'                  => [ (object) [ 'client_id' => '300' ]                   , '300' ] ,
            'its authorized party'        => [ (object) [ 'azp' => '301' ]                         , '301' ] ,
            'the client first'            => [ (object) [ 'azp' => '301' , 'client_id' => '300' ]  , '300' ] ,
            'an empty client'             => [ (object) [ 'azp' => '301' , 'client_id' => '' ]     , '301' ] ,
            'a client that is not a text' => [ (object) [ 'azp' => '301' , 'client_id' => 300 ]    , '301' ] ,
            'nothing readable'            => [ (object) [ 'azp' => [ '301' ] , 'client_id' => '' ] , null  ] ,
            'neither'                     => [ (object) [ 'sub' => '42' ]                          , null  ] ,
            'no token'                    => [ null                                                , null  ] ,
        ] ;
    }
}
