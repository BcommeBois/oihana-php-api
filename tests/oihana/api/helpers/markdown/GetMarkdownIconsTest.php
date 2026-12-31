<?php

namespace tests\oihana\api\helpers\markdown ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\markdown\getMarkdownIcons ;

/**
 * The icons a text in Markdown shows among its words.
 *
 * @package tests\oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\markdown\getMarkdownIcons' )]
final class GetMarkdownIconsTest extends TestCase
{
    public function testEachIconIsGivenOnceInTheOrderOfTheText() :void
    {
        $markdown = <<<'MARKDOWN'
        Press [Basket](#icon-2), then [Basket \[2\]](#icon-1) and [](#icon-2).

        > [Delivery](#note-success-3)
        > [Delivery](#note-7C3AED-4)
        > [Delivery](#note-123456-5)
        MARKDOWN ;

        $this->assertSame( [ '2' , '1' , '3' , '4' , '5' ] , getMarkdownIcons( $markdown ) ) ;
    }

    public function testWhatIsNotAnIconIsLeftOut() :void
    {
        $texts =
        [
            '' ,
            '> [Delivery](#note-info)' ,
            '> [Delivery](#note-123456)' , // a color
            '> [!NOTE] Delivery' ,
            '[Negotiate](#button-1)' ,
            '[Step](#step-1)' ,
            '[Basket](#icon-basket.svg)' ,
            '[Basket](#icon-1a)' ,
            '[Basket](/quotes#icon-1)' ,
            '![Basket](/medias/1)' ,
            '#icon-1' ,
        ] ;

        foreach( $texts as $markdown )
        {
            $this->assertSame( [] , getMarkdownIcons( $markdown ) , $markdown ) ;
        }
    }
}
