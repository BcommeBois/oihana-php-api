<?php

namespace tests\oihana\api\helpers\markdown ;

use oihana\api\enums\MarkdownPattern ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\markdown\replaceMarkdownImages ;

/**
 * The images of a text in Markdown, given other addresses.
 *
 * @package tests\oihana\api\helpers\markdown
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\markdown\replaceMarkdownImages' )]
final class ReplaceMarkdownImagesTest extends TestCase
{
    public function testTheImagesTakeTheirNewAddressAndTheRestStays() :void
    {
        $text  = "## A step\n\n![One (1), $1](/medias/1) then ![Two](/medias/2) ![Again](/medias/1)\n" ;
        $files = "## A step\n\n![One (1), $1](images/one.png) then ![Two](images/two.png) ![Again](images/one.png)\n" ;

        $this->assertSame( $files , replaceMarkdownImages( $text  , MarkdownPattern::MEDIA , [ '1' => 'images/one.png' , '2' => 'images/two.png' ] ) ) ;
        $this->assertSame( $text  , replaceMarkdownImages( $files , MarkdownPattern::FILE  , [ 'one.png' => '/medias/1' , 'two.png' => '/medias/2' ] ) ) ;
    }

    public function testWhatHasNoNewAddressKeepsItsOwn() :void
    {
        foreach( [ '![One](/medias/1)' , '[One](/medias/2)' , '![](/medias/2)' , '![Two](images/two.png)' , '' ] as $text )
        {
            $this->assertSame( $text , replaceMarkdownImages( $text , MarkdownPattern::MEDIA , [ '2' => 'images/two.png' ] ) , $text ) ;
        }
    }

    public function testAFileOutOfTheImagesIsNotAnImage() :void
    {
        foreach( [ '../a.png' , 'images/../a.png' , 'images/.hidden' , 'images/a/b.png' , 'images/a b.png' , '/images/a.png' , 'images/' ] as $address )
        {
            $this->assertSame( 0 , preg_match( MarkdownPattern::FILE , '![One](' . $address . ')' ) , $address ) ;
        }
    }

    public function testTheAddressOfAnotherSiteIsNotTheOneOfAMedia() :void
    {
        foreach( [ '![One](/medias/1)' , '[One](/medias/1)' , '/medias/1' , 'See /medias/1.' ] as $text )
        {
            $this->assertSame( 1 , preg_match( MarkdownPattern::MEDIA_ADDRESS , $text ) , $text ) ;
        }

        foreach( [ '[One](https://example.org/medias/1)' , '[One](https://example.org/a/medias/1)' , '/medias/a' ] as $text )
        {
            $this->assertSame( 0 , preg_match( MarkdownPattern::MEDIA_ADDRESS , $text ) , $text ) ;
        }
    }
}
