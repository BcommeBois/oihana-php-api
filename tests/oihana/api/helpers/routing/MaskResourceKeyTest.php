<?php

namespace tests\oihana\api\helpers\routing ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\routing\maskResourceKey ;

/**
 * A path that no longer says which account, or which other resource, it was about.
 *
 * @package tests\oihana\api\helpers\routing
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\routing\maskResourceKey' )]
final class MaskResourceKeyTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}> The path, then what is left of it.
     */
    public static function paths() :array
    {
        return
        [
            'the resource itself'             => [ '/users/42'                 , '/users/*'                ] ,
            'what the resource holds'         => [ '/users/42/roles/7'         , '/users/*/roles/7'        ] ,
            'further in the path'             => [ '/me/favorites/users/42'    , '/me/favorites/users/*'   ] ,
            'more than once'                  => [ '/users/42/users/7'         , '/users/*/users/*'        ] ,
            'a key that is a word'            => [ '/users/lea/roles'          , '/users/*/roles'          ] ,
            'a key named as the resource'     => [ '/users/users/roles/7'      , '/users/*/roles/7'        ] ,
            'a doubled slash'                 => [ '/users//42'                , '/users//*'               ] ,
            'the list'                        => [ '/users'                    , '/users'                  ] ,
            'the list, with a trailing slash' => [ '/users/'                   , '/users/'                 ] ,
            'another resource'                => [ '/orders/42'                , '/orders/42'              ] ,
            'a name that only starts so'      => [ '/users-groups/42'          , '/users-groups/42'        ] ,
            'an empty path'                   => [ ''                          , ''                        ] ,
        ] ;
    }

    /**
     * @param string $path     The path.
     * @param string $expected What is left of it.
     *
     * @return void
     */
    #[DataProvider( 'paths' )]
    public function testTheKeyThatFollowsTheResourceIsHidden( string $path , string $expected ) :void
    {
        $this->assertSame( $expected , maskResourceKey( $path , 'users' ) ) ;
    }

    public function testTheMaskCanBeChosen() :void
    {
        $this->assertSame( '/users/{id}/roles/7' , maskResourceKey( '/users/42/roles/7' , 'users' , '{id}' ) ) ;
    }
}
