<?php

namespace tests\oihana\api\helpers\markdown ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\markdown\getMarkdownMedias ;

/**
 * The media a text in Markdown shows.
 *
 * @package tests\oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\markdown\getMarkdownMedias' )]
final class GetMarkdownMediasTest extends TestCase
{
    public function testEachMediaIsGivenOnceInTheOrderOfTheText() :void
    {
        $markdown = "![Two](/medias/2)\n\n1. ![One](/medias/1)\n2. ![Two again](/medias/2) ![Panier numéro 3](/medias/100042)" ;

        $this->assertSame( [ '2' , '1' , '100042' ] , getMarkdownMedias( $markdown ) ) ;
    }

    public function testWhatIsNotAnImageOfTheMediaLibraryIsLeftOut() :void
    {
        foreach( [ '' , 'See [it](/medias/1)' , '![](/medias/1)' , '![x](https://example.org/medias/1)' , '![x](/medias/a)' , '/medias/1' ] as $markdown )
        {
            $this->assertSame( [] , getMarkdownMedias( $markdown ) , $markdown ) ;
        }
    }
}
