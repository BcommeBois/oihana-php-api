<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaConfig ;

/**
 * A catalogue of the media library : the rules a set of media shares, and the line that decides who reads them.
 *
 * Every media belongs to one catalogue, and only one. A catalogue is declared in the configuration and read once,
 * when the application starts ; a declaration it cannot read is refused, it is never guessed :
 *
 * ```php
 * $posters = Catalogue::fromArray
 * ([
 *     MediaConfig::KEY        => 'posters' ,
 *     MediaConfig::NAME       => 'Posters' ,
 *     MediaConfig::MIME_TYPES => [ 'image/*' ] ,
 *     MediaConfig::MAX_BYTES  => 10485760 ,
 *     MediaConfig::PUBLIC     => true ,
 * ]) ;
 * ```
 *
 * `public` is one of the three conditions of a read without a token : the media must also be published, by an
 * account allowed to publish.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class Catalogue
{
    /**
     * Creates a catalogue.
     *
     * @param string       $key       The identifier : lowercase letters, digits and underscores, starting with a letter.
     * @param string       $name      The label.
     * @param list<string> $mimeTypes The types of file it takes (`image/webp`, or `image/*` for every image).
     * @param int          $maxBytes  The largest file it takes, in bytes.
     * @param bool         $public    Whether its media may be read without a token, once published.
     *
     * @throws InvalidArgumentException If a value cannot be read.
     */
    public function __construct
    (
        public string $key ,
        public string $name ,
        public array  $mimeTypes ,
        public int    $maxBytes ,
        public bool   $public = false
    )
    {
        if ( preg_match( self::KEY_PATTERN , $key ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The key of a catalogue must match %s, "%s" given.' , self::KEY_PATTERN , $key ) ) ;
        }

        if ( trim( $name ) === '' )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" has an empty name.' , $key ) ) ;
        }

        if ( $mimeTypes === [] )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" must take at least one type of file.' , $key ) ) ;
        }

        foreach ( $mimeTypes as $mimeType )
        {
            if ( preg_match( self::MIME_TYPE_PATTERN , $mimeType ) !== 1 )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue "%s" takes a type of file it cannot read : "%s".' , $key , $mimeType ) ) ;
            }
        }

        if ( $maxBytes <= 0 )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" must take files of at least one byte, %d given.' , $key , $maxBytes ) ) ;
        }
    }

    /**
     * The pattern of the key of a catalogue.
     */
    public const string KEY_PATTERN = '/^[a-z][a-z0-9_]*$/' ;

    /**
     * The keys a block of the configuration may hold.
     */
    private const array KEYS =
    [
        MediaConfig::KEY        ,
        MediaConfig::MAX_BYTES  ,
        MediaConfig::MIME_TYPES ,
        MediaConfig::NAME       ,
        MediaConfig::PUBLIC     ,
    ] ;

    /**
     * The pattern of a type of file : `type/subtype`, or `type/*`.
     */
    public const string MIME_TYPE_PATTERN = '/^[a-z]+\/(\*|[a-z0-9][a-z0-9.+-]*)$/' ;

    /**
     * Creates a catalogue from one block of the configuration.
     *
     * The name falls back on the key, `public` on `false` ; every other key is required, and a key the catalogue
     * does not know is refused — a misspelled rule would otherwise be dropped in silence.
     *
     * @param array<mixed> $definition The block, with the keys of {@see MediaConfig}.
     *
     * @return Catalogue
     *
     * @throws InvalidArgumentException If the block cannot be read.
     */
    public static function fromArray( array $definition ) :Catalogue
    {
        $key = $definition[ MediaConfig::KEY ] ?? null ;

        if ( !is_string( $key ) )
        {
            throw new InvalidArgumentException( 'A catalogue must have a key, as a string.' ) ;
        }

        $unknown = array_diff( array_map( strval( ... ) , array_keys( $definition ) ) , self::KEYS ) ;

        if ( $unknown !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" has keys it does not know : %s.' , $key , implode( ', ' , $unknown ) ) ) ;
        }

        $name      = $definition[ MediaConfig::NAME       ] ?? $key ;
        $mimeTypes = $definition[ MediaConfig::MIME_TYPES ] ?? null ;
        $maxBytes  = $definition[ MediaConfig::MAX_BYTES  ] ?? null ;
        $public    = $definition[ MediaConfig::PUBLIC     ] ?? false ;

        if ( !is_string( $name ) )
        {
            throw new InvalidArgumentException( sprintf( 'The name of the catalogue "%s" must be a string.' , $key ) ) ;
        }

        if ( !is_array( $mimeTypes ) || array_filter( $mimeTypes , is_string( ... ) ) !== $mimeTypes || !array_is_list( $mimeTypes ) )
        {
            throw new InvalidArgumentException( sprintf( 'The types of file of the catalogue "%s" must be a list of strings.' , $key ) ) ;
        }

        if ( !is_int( $maxBytes ) )
        {
            throw new InvalidArgumentException( sprintf( 'The largest file of the catalogue "%s" must be a number of bytes.' , $key ) ) ;
        }

        if ( !is_bool( $public ) )
        {
            throw new InvalidArgumentException( sprintf( 'The "public" rule of the catalogue "%s" must be true or false.' , $key ) ) ;
        }

        return new Catalogue( $key , $name , $mimeTypes , $maxBytes , $public ) ;
    }
}
