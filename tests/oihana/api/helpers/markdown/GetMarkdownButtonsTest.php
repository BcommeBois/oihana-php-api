<?php

namespace tests\oihana\api\helpers\markdown ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\markdown\getMarkdownButtons ;

/**
 * The buttons of the application a text in Markdown shows.
 *
 * @package tests\oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\markdown\getMarkdownButtons' )]
final class GetMarkdownButtonsTest extends TestCase
{
    public function testEachButtonIsGivenOnceInTheOrderOfTheText() :void
    {
        $markdown = <<<'MARKDOWN'
        Press [Make a quote](#button-basket.quote), then [Add](#button-basket.add) and [](#button-basket.quote).

        > [Add \[2\]](#button-quote-lines.add_2)
        > [404](#button-404)
        MARKDOWN ;

        $this->assertSame( [ 'basket.quote' , 'basket.add' , 'quote-lines.add_2' , '404' ] , getMarkdownButtons( $markdown ) ) ;
    }

    public function testWhatIsNotAButtonIsLeftOut() :void
    {
        $texts =
        [
            '' ,
            '[Add](#button-)' ,
            '[Add](#button-basket add)' ,
            '[Add](#button-basket.add "Add")' ,
            '[Add](/quotes#button-basket.add)' ,
            '[Add](https://www.example.com#button-basket.add)' ,
            '[Basket](#icon-100042)' ,
            '[Step](#buttons)' ,
            '#button-basket.add' ,
        ] ;

        foreach( $texts as $markdown )
        {
            $this->assertSame( [] , getMarkdownButtons( $markdown ) , $markdown ) ;
        }
    }
}
