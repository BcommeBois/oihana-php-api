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

    public function testAMarkdownKeepsItsExtensionAndGetsTheShortOne() :void
    {
        $this->assertSame( 'README.md'       , mediaFileName( 'text/markdown' , 'README'          , '100042' ) ) ;
        $this->assertSame( 'README.markdown' , mediaFileName( 'text/markdown' , 'README.markdown' , '100042' ) ) ;
    }

    public function testAPlainTextKeepsTheExtensionOfAnotherText() :void
    {
        foreach ( [ 'a.csv' , 'a.json' , 'a.LOG' , 'a.markdown' , 'a.md' , 'a.tsv' , 'a.txt' , 'a.yaml' , 'a.yml' ] as $name )
        {
            $this->assertSame( $name , mediaFileName( 'text/plain' , $name , '100042' ) ) ;
        }

        $this->assertSame( 'notes.txt'     , mediaFileName( 'text/plain' , 'notes'     , '100042' ) ) ;
        $this->assertSame( 'page.html.txt' , mediaFileName( 'text/plain' , 'page.html' , '100042' ) , 'a page is not opened as one' ) ;
        $this->assertSame( 'index.js.txt'  , mediaFileName( 'text/plain' , 'index.js'  , '100042' ) , 'nor is a script' ) ;
        $this->assertSame( 'cities.md.csv' , mediaFileName( 'text/csv'   , 'cities.md' , '100042' ) , 'the plain texts only' ) ;
    }

    public function testASoundAndAFilmInAnMp4KeepTheNameTheyCameUnder() :void
    {
        $this->assertSame( 'note.m4a'      , mediaFileName( 'audio/mp4'  , 'note'      , '100042' ) ) ;
        $this->assertSame( 'note.M4A'      , mediaFileName( 'audio/mp4'  , 'note.M4A'  , '100042' ) ) ;
        $this->assertSame( 'note.mp4'      , mediaFileName( 'audio/mp4'  , 'note.mp4'  , '100042' ) , 'as a browser records it' ) ;
        $this->assertSame( 'film.mp4'      , mediaFileName( 'video/mp4'  , 'film'      , '100042' ) ) ;
        $this->assertSame( 'film.m4v'      , mediaFileName( 'video/mp4'  , 'film.m4v'  , '100042' ) ) ;
        $this->assertSame( 'film.m4a.mp4'  , mediaFileName( 'video/mp4'  , 'film.m4a'  , '100042' ) , 'a film is not named as a sound' ) ;
        $this->assertSame( 'note.webm'     , mediaFileName( 'audio/webm' , 'note'      , '100042' ) ) ;
        $this->assertSame( 'note.webm'     , mediaFileName( 'audio/webm' , 'note.webm' , '100042' ) ) ;
    }
}
