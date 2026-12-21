<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaCopyName ;

/**
 * Tests of {@see mediaCopyName()} : the name of the record without the extension of its original.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaCopyName' )]
final class MediaCopyNameTest extends TestCase
{
    public function testLeavesOutTheExtensionOfTheOriginalOnly() :void
    {
        $this->assertSame( 'deck'      , mediaCopyName( 'deck.JPG'  , 'image/jpeg' ) ) ;
        $this->assertSame( 'deck'      , mediaCopyName( 'deck.jpeg' , 'image/jpeg' ) ) ;
        $this->assertSame( 'deck'      , mediaCopyName( 'deck'      , 'image/jpeg' ) ) ;
        $this->assertSame( 'deck.png'  , mediaCopyName( 'deck.png'  , 'image/jpeg' ) , 'not its own' ) ;
        $this->assertSame( 'plan.v2'   , mediaCopyName( 'plan.v2'   , 'image/png'  ) ) ;
    }
}
