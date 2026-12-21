<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaFileName ;

/**
 * Tests of {@see mediaFileName()} : a name a header and a path can hold, with its extension.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaFileName' )]
final class MediaFileNameTest extends TestCase
{
    public function testANameHasTheExtensionOfItsType() :void
    {
        $this->assertSame( 'Deck.png' , mediaFileName( 'image/png'       , 'Deck'     , '100042' ) ) ;
        $this->assertSame( 'Deck.PNG' , mediaFileName( 'image/png'       , 'Deck.PNG' , '100042' ) ) ;
        $this->assertSame( 'Deck'     , mediaFileName( 'unknown/unknown' , 'Deck'     , '100042' ) ) ;
    }

    public function testANameIsCleanedAndNeverEmpty() :void
    {
        $this->assertSame( 'a b.png'    , mediaFileName( 'image/png' , "a\n/\\\"b" , '100042' ) ) ;
        $this->assertSame( '100042.png' , mediaFileName( 'image/png' , ' / '      , '100042' ) ) ;
    }
}
