<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\MediaSecurity ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaSecurity} : what of a catalogue may reach someone without an account.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaSecurity::class )]
final class MediaSecurityTest extends TestCase
{
    /**
     * @return array<string, array{array<mixed>}>
     */
    public static function unreadable() :array
    {
        return
        [
            'an unknown key'         => [ [ 'colour'     => 'red'      ] ] ,
            'a way it does not know' => [ [ 'external'   => [ 'post' ] ] ] ,
            'ways that are no list'  => [ [ 'external'   => 'link'     ] ] ,
            'a way not a text'       => [ [ 'external'   => [ 1 ]      ] ] ,
            'days not a number'      => [ [ 'maxExpires' => '10'       ] ] ,
            'no day'                 => [ [ 'maxExpires' => 0          ] ] ,
        ] ;
    }

    public function testLetsNothingOutByDefault() :void
    {
        $security = MediaSecurity::fromArray( [] ) ;

        $this->assertFalse( $security->allows( 'link' ) ) ;
        $this->assertSame( [ 'external' => [] , 'maxExpires' => null ] , $security->toArray() ) ;
    }

    public function testReadsItsKeys() :void
    {
        $security = MediaSecurity::fromArray( [ 'external' => [ 'link' ] , 'maxExpires' => 10 ] ) ;

        $this->assertTrue( $security->allows( 'link' ) ) ;
        $this->assertSame( [ 'external' => [ 'link' ] , 'maxExpires' => 10 ] , $security->toArray() ) ;
    }

    /**
     * @param array<mixed> $definition
     */
    #[DataProvider( 'unreadable' )]
    public function testWhatCannotBeReadIsRefused( array $definition ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        MediaSecurity::fromArray( $definition ) ;
    }
}
