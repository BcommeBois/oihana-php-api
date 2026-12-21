<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaArchiveName ;

/**
 * Tests of {@see mediaArchiveName()} : a name every system can write on its disk.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaArchiveName' )]
final class MediaArchiveNameTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names() :iterable
    {
        yield 'kept as it is'         => [ 'Été à « Durand » (2).pdf' , 'Été à « Durand » (2).pdf' ] ;
        yield 'what Windows refuses'  => [ 'Oak: north?.pdf'          , 'Oak  north .pdf'          ] ;
        yield 'a path'                => [ '../../plan.pdf'           , '.. .. plan.pdf'           ] ;
        yield 'a line feed'           => [ "a\nb.pdf"                 , 'a b.pdf'                  ] ;
        yield 'a dot at its end'      => [ 'Durand et Cie.'           , 'Durand et Cie'            ] ;
        yield 'dots only'             => [ '..'                       , '100042'                   ] ;
        yield 'nothing'               => [ ''                         , '100042'                   ] ;
        yield 'kept by Windows'       => [ 'Con'                      , '_Con'                     ] ;
        yield 'and with an extension' => [ 'nul.txt'                  , '_nul.txt'                 ] ;
        yield 'but not what follows'  => [ 'Console.txt'              , 'Console.txt'              ] ;
        yield 'not UTF-8'             => [ "\xE9t.pdf"                , 't.pdf'                    ] ;
    }

    #[DataProvider( 'names' )]
    public function testANameIsWrittenOnEveryDisk( string $name , string $written ) :void
    {
        $this->assertSame( $written , mediaArchiveName( $name , '100042' ) ) ;
    }

    public function testALongNameKeepsItsExtension() :void
    {
        $name = mediaArchiveName( str_repeat( 'é' , 300 ) . '.pdf' , '100042' ) ;

        $this->assertSame( 120 , mb_strlen( $name ) ) ;
        $this->assertStringEndsWith( 'é.pdf' , $name ) ;
    }
}
