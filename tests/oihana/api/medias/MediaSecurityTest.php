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
            'a mail, yes or no'      => [ [ 'notifyManagers' => 'yes'  ] ] ,
            'a password, yes or no'  => [ [ 'passwordRequired' => 1    ] ] ,
            'a download, yes or no'  => [ [ 'canDownload' => 'no'      ] ] ,
            'closed, yes or no'      => [ [ 'closedFolders' => []      ] ] ,
            'files, yes or no'       => [ [ 'deposit' => 1             ] ] ,
        ] ;
    }

    public function testLetsNothingOutByDefault() :void
    {
        $security = MediaSecurity::fromArray( [] ) ;

        $this->assertFalse( $security->allows( 'link' ) ) ;
        $this->assertSame( [ 'external' => [] , 'maxExpires' => null , 'notifyManagers' => false , 'passwordRequired' => false , 'canDownload' => true , 'closedFolders' => true , 'deposit' => false ] , $security->toArray() ) ;
    }

    public function testTellsTheRulesOfTheLinks() :void
    {
        $this->assertSame( [ 'passwordRequired' => false , 'canDownload' => true ] , new MediaSecurity()->linkRules() ) ;
        $this->assertSame( [ 'passwordRequired' => true , 'canDownload' => false ] , new MediaSecurity( [ 'link' ] , passwordRequired : true , canDownload : false )->linkRules() ) ;
    }

    public function testReadsItsKeys() :void
    {
        $security = MediaSecurity::fromArray
        ([
            'external'         => [ 'code' , 'closed' ] ,
            'maxExpires'       => 10 ,
            'notifyManagers'   => true ,
            'passwordRequired' => true ,
            'canDownload'      => false ,
            'closedFolders'    => false ,
            'deposit'          => true ,
        ]) ;

        $this->assertTrue( $security->allows( 'closed' ) ) ;
        $this->assertFalse( $security->allows( 'link' ) ) ;
        $this->assertSame
        (
            [ 'external' => [ 'code' , 'closed' ] , 'maxExpires' => 10 , 'notifyManagers' => true , 'passwordRequired' => true , 'canDownload' => false , 'closedFolders' => false , 'deposit' => true ] ,
            $security->toArray()
        ) ;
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
