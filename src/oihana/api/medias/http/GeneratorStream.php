<?php

namespace oihana\api\medias\http ;

use Generator ;
use RuntimeException ;

use oihana\enums\Char ;

use Psr\Http\Message\StreamInterface ;

/**
 * The body of a response made while it is sent : the pieces of a generator, read once, from the first to the last.
 *
 * It is never sought nor read again, and its size is not known : a middleware that reads the whole body of an answer must
 * leave it alone, as one that leaves alone a response that holds a `Cache-Control`.
 *
 * ```php
 * return $response->withBody( new GeneratorStream( $zip->chunks() ) ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias\http
 */
final class GeneratorStream implements StreamInterface
{
    /**
     * Creates the stream.
     *
     * @param Generator<mixed,string>|null $pieces The pieces ; one already started goes on from where it is.
     */
    public function __construct( private ?Generator $pieces )
    {
    }

    /**
     * What is left of the piece being read.
     */
    private string $buffer = Char::EMPTY ;

    /**
     * How many bytes were read.
     */
    private int $position = 0 ;

    /**
     * Whether the current piece of the generator was taken : the next one is made only when it is asked for.
     */
    private bool $taken = false ;

    /**
     * Reads what is left, as a text.
     *
     * @return string
     */
    public function __toString() :string
    {
        return $this->getContents() ;
    }

    /**
     * @inheritDoc
     */
    public function close() :void
    {
        $this->buffer = Char::EMPTY ;
        $this->pieces = null ;
    }

    /**
     * Closes the stream : it has no resource to give.
     *
     * @return null
     */
    public function detach()
    {
        $this->close() ;

        return null ;
    }

    /**
     * @inheritDoc
     */
    public function eof() :bool
    {
        while ( $this->buffer === Char::EMPTY && $this->pieces !== null )
        {
            if ( $this->taken )
            {
                $this->pieces->next() ;
            }

            $this->taken = $this->pieces->valid() ;

            if ( !$this->taken )
            {
                break ;
            }

            $this->buffer = $this->pieces->current() ;
        }

        return $this->buffer === Char::EMPTY ;
    }

    /**
     * @inheritDoc
     */
    public function getContents() :string
    {
        $contents = Char::EMPTY ;

        while ( !$this->eof() )
        {
            $contents .= $this->read( strlen( $this->buffer ) ) ;
        }

        return $contents ;
    }

    /**
     * @inheritDoc
     */
    public function getMetadata( ?string $key = null ) :mixed
    {
        return $key === null ? [] : null ;
    }

    /**
     * @inheritDoc
     */
    public function getSize() :?int
    {
        return null ;
    }

    /**
     * @inheritDoc
     */
    public function isReadable() :bool
    {
        return true ;
    }

    /**
     * @inheritDoc
     */
    public function isSeekable() :bool
    {
        return false ;
    }

    /**
     * @inheritDoc
     */
    public function isWritable() :bool
    {
        return false ;
    }

    /**
     * Reads the bytes that follow : those of one piece at most, so fewer than asked at its end.
     *
     * @param int $length The most bytes read.
     *
     * @return string Empty at the end only.
     */
    public function read( int $length ) :string
    {
        if ( $length < 1 || $this->eof() )
        {
            return Char::EMPTY ;
        }

        $read         = substr( $this->buffer , 0 , $length ) ;
        $this->buffer = substr( $this->buffer , strlen( $read ) ) ;

        $this->position += strlen( $read ) ;

        return $read ;
    }

    /**
     * @inheritDoc
     */
    public function rewind() :void
    {
        $this->seek( 0 ) ;
    }

    /**
     * @inheritDoc
     */
    public function seek( int $offset , int $whence = SEEK_SET ) :void
    {
        throw new RuntimeException( 'A stream made while it is read is not sought.' ) ;
    }

    /**
     * @inheritDoc
     */
    public function tell() :int
    {
        return $this->position ;
    }

    /**
     * @inheritDoc
     */
    public function write( string $string ) :int
    {
        throw new RuntimeException( 'A stream made while it is read is not written.' ) ;
    }
}
