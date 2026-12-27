<?php

namespace tests\oihana\api\medias\http ;

use Generator ;
use RuntimeException ;

use oihana\api\medias\http\GeneratorStream ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * Tests of {@see GeneratorStream} : a body made while it is sent.
 *
 * @package tests\oihana\api\medias\http
 * @author  Marc Alcaraz
 */
#[CoversClass( GeneratorStream::class )]
final class GeneratorStreamTest extends TestCase
{
    /**
     * The pieces given, each noted when it is made.
     *
     * @param list<string> $made
     *
     * @return Generator<int, string>
     */
    private static function pieces( array &$made , string ...$pieces ) :Generator
    {
        foreach ( $pieces as $piece )
        {
            $made[] = $piece ;

            yield $piece ;
        }
    }

    public function testTheBytesAreReadInOrder() :void
    {
        $made   = [] ;
        $stream = new GeneratorStream( self::pieces( $made , 'abcde' , '' , 'fg' ) ) ;
        $read   = [] ;

        while ( !$stream->eof() )
        {
            $read[] = $stream->read( 3 ) ;
        }

        $this->assertSame( [ 'abc' , 'de' , 'fg' ] , $read , 'an empty piece is not the end' ) ;
        $this->assertSame( 7 , $stream->tell() ) ;
        $this->assertSame( '' , $stream->read( 3 ) ) ;
        $this->assertTrue( $stream->eof() ) ;
    }

    public function testAPieceIsMadeWhenItIsAskedFor() :void
    {
        $made   = [] ;
        $stream = new GeneratorStream( self::pieces( $made , 'abc' , 'def' ) ) ;

        $this->assertSame( [] , $made ) ;

        $stream->read( 3 ) ;

        $this->assertSame( [ 'abc' ] , $made , 'the next one is not made before it is needed' ) ;
        $this->assertSame( 'def' , (string) $stream , 'what is left' ) ;
    }

    public function testAGeneratorAlreadyStartedGoesOn() :void
    {
        $made   = [] ;
        $pieces = self::pieces( $made , 'abc' , 'def' ) ;

        $pieces->valid() ;

        $this->assertSame( 'abcdef' , new GeneratorStream( $pieces )->getContents() ) ;
    }

    public function testItSaysWhatItCannotDo() :void
    {
        $stream = new GeneratorStream( null ) ;

        $this->assertTrue ( $stream->isReadable() ) ;
        $this->assertFalse( $stream->isSeekable() ) ;
        $this->assertFalse( $stream->isWritable() ) ;
        $this->assertNull ( $stream->getSize() ) ;
        $this->assertSame ( [] , $stream->getMetadata() ) ;
        $this->assertNull ( $stream->getMetadata( 'uri' ) ) ;

        foreach ( [ static fn() => $stream->rewind() , static fn() => $stream->seek( 1 ) , static fn() => $stream->write( 'a' ) ] as $call )
        {
            try
            {
                $call() ;
                $this->fail( 'It is neither sought nor written.' ) ;
            }
            catch ( RuntimeException $exception )
            {
                $this->assertStringStartsWith( 'A stream made while it is read' , $exception->getMessage() ) ;
            }
        }
    }

    public function testClosedItHasNothingLeft() :void
    {
        $made   = [] ;
        $stream = new GeneratorStream( self::pieces( $made , 'abc' ) ) ;

        $stream->read( 1 ) ;

        $this->assertNull( $stream->detach() ) ;
        $this->assertTrue( $stream->eof() ) ;
        $this->assertSame( '' , $stream->getContents() ) ;
    }
}
