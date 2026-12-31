<?php

namespace tests\oihana\api\helpers\markdown ;

use oihana\api\enums\MarkdownPattern ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\markdown\replaceMarkdownIcons ;

/**
 * The icons of a text in Markdown, named otherwise.
 *
 * @package tests\oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\markdown\replaceMarkdownIcons' )]
final class ReplaceMarkdownIconsTest extends TestCase
{
    public function testTheIconsTakeTheirNewNameAndTheRestStays() :void
    {
        $text  = "Press [Basket $1](#icon-1).\n\n> [Delivery](#note-success-2)\n> [Bis](#note-123456-1) ![One](/medias/1)\n" ;
        $files = "Press [Basket $1](#icon-basket.svg).\n\n> [Delivery](#note-success-my-truck-2.svg)\n> [Bis](#note-123456-basket.svg) ![One](/medias/1)\n" ;

        $this->assertSame( $files , replaceMarkdownIcons( $text  , MarkdownPattern::ICON      , [ '1' => 'basket.svg' , '2' => 'my-truck-2.svg' ] ) ) ;
        $this->assertSame( $text  , replaceMarkdownIcons( $files , MarkdownPattern::ICON_FILE , [ 'basket.svg' => '1' , 'my-truck-2.svg' => '2' ] ) ) ;
    }

    public function testWhatHasNoNewNameKeepsItsOwn() :void
    {
        foreach( [ '[One](#icon-1)' , '[Two](#note-222222)' , '[Two](#button-2)' , '![Two](/medias/2)' , '[Two](#icon-two.svg)' , '' ] as $text )
        {
            $this->assertSame( $text , replaceMarkdownIcons( $text , MarkdownPattern::ICON , [ '2' => 'two.svg' , '222222' => 'color.svg' ] ) , $text ) ;
        }
    }

    public function testAFileOutOfTheIconsIsNotAnIcon() :void
    {
        foreach( [ '../a.svg' , 'icons/a.svg' , '.hidden.svg' , 'a b.svg' , 'basket' , '' ] as $name )
        {
            $this->assertSame( 0 , preg_match( MarkdownPattern::ICON_FILE , '[One](#icon-' . $name . ')' ) , $name ) ;
        }
    }
}
