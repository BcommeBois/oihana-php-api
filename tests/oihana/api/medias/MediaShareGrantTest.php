<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaShareGrant ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see MediaShareGrant} : what one share gives to its recipient, and what he may give in turn.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareGrant::class )]
final class MediaShareGrantTest extends TestCase
{
    /**
     * @return array<string, array{0: MediaShareGrant, 1: bool, 2: bool, 3: bool, 4: bool}>
     */
    public static function grants() :array
    {
        return
        [
            'view'                       => [ new MediaShareGrant( 'view' )                          , false , false , false , false ] ,
            'contribute'                 => [ new MediaShareGrant( 'contribute' )                    , true  , false , false , false ] ,
            'contribute, all files'      => [ new MediaShareGrant( 'contribute' , allFiles : true )  , true  , true  , false , false ] ,
            'contribute, shares in turn' => [ new MediaShareGrant( 'contribute' , canShare : true )  , true  , false , false , true  ] ,
            'manage'                     => [ new MediaShareGrant( 'manage' )                        , true  , true  , true  , true  ] ,
            'view, options ignored'      => [ new MediaShareGrant( 'view' , true , true )            , false , false , false , false ] ,
            'an unknown role'            => [ new MediaShareGrant( 'owner' , true , true )           , false , false , false , false ] ,
        ] ;
    }

    #[DataProvider( 'grants' )]
    public function testARoleAndItsOptionsSayWhatIsGiven( MediaShareGrant $grant , bool $contributes , bool $editsAll , bool $manages , bool $shares ) :void
    {
        $this->assertSame( $contributes , $grant->contributes() ) ;
        $this->assertSame( $editsAll    , $grant->editsAll() ) ;
        $this->assertSame( $manages     , $grant->manages() ) ;
        $this->assertSame( $shares ? $grant : null , $grant->offer() ) ;
    }

    public function testAGrantGivesNoMoreThanItHolds() :void
    {
        $grant = new MediaShareGrant( 'contribute' , canShare : true ) ;

        $this->assertTrue( $grant->gives( 'view' ) ) ;
        $this->assertTrue( $grant->gives( 'contribute' , canShare : true ) ) ;
        $this->assertFalse( $grant->gives( 'contribute' , allFiles : true ) ) ;
        $this->assertFalse( $grant->gives( 'manage' ) ) ;
        $this->assertFalse( $grant->gives( 'owner' ) , 'an unknown role' ) ;
        $this->assertTrue( new MediaShareGrant( 'manage' )->gives( 'contribute' , true , true ) , 'manage holds every option' ) ;
    }
}
