<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaConfig ;

/**
 * The register of the catalogues of the media library.
 *
 * It reads the `[medias]` section of the configuration once, and refuses it whole when one catalogue cannot be
 * read, or when two share a key :
 *
 * ```php
 * $catalogues = Catalogues::fromConfig( $config[ 'medias' ] ?? null ) ;
 *
 * $catalogues->has( 'posters' ) ; // true
 * $catalogues->keys() ;           // [ 'posters' , 'datasheets' ]
 * ```
 *
 * No catalogue declared is a valid register : every list of media is then empty.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class Catalogues
{
    /**
     * Creates the register.
     *
     * @param list<Catalogue> $catalogues The catalogues, in the order of the configuration.
     *
     * @throws InvalidArgumentException If two catalogues share a key.
     */
    public function __construct( array $catalogues = [] )
    {
        $byKey = [] ;

        foreach ( $catalogues as $catalogue )
        {
            if ( isset( $byKey[ $catalogue->key ] ) )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue "%s" is declared twice.' , $catalogue->key ) ) ;
            }

            $byKey[ $catalogue->key ] = $catalogue ;
        }

        $this->catalogues = $byKey ;
    }

    /**
     * The catalogues, by key.
     *
     * @var array<string, Catalogue>
     */
    private array $catalogues ;

    /**
     * Creates the register from the `[medias]` section of the configuration.
     *
     * @param mixed $section The section ; null, or a section without catalogues, gives an empty register.
     *
     * @return Catalogues
     *
     * @throws InvalidArgumentException If the section, or one of its catalogues, cannot be read.
     */
    public static function fromConfig( mixed $section ) :Catalogues
    {
        if ( $section === null )
        {
            return new Catalogues() ;
        }

        if ( !is_array( $section ) )
        {
            throw new InvalidArgumentException( 'The configuration of the media library must be a table.' ) ;
        }

        $definitions = $section[ MediaConfig::CATALOGUES ] ?? [] ;

        if ( !is_array( $definitions ) || !array_is_list( $definitions ) )
        {
            throw new InvalidArgumentException( 'The catalogues of the media library must be a list of tables.' ) ;
        }

        $catalogues = [] ;

        foreach ( $definitions as $index => $definition )
        {
            if ( !is_array( $definition ) )
            {
                throw new InvalidArgumentException( sprintf( 'The catalogue n° %d of the media library must be a table.' , $index + 1 ) ) ;
            }

            $catalogues[] = Catalogue::fromArray( $definition ) ;
        }

        return new Catalogues( $catalogues ) ;
    }

    /**
     * Returns the catalogue of a key, or null when none is declared under it.
     *
     * @param string $key The key of the catalogue.
     *
     * @return Catalogue|null
     */
    public function get( string $key ) :?Catalogue
    {
        return $this->catalogues[ $key ] ?? null ;
    }

    /**
     * Tells whether a catalogue is declared under a key.
     *
     * @param string $key The key of the catalogue.
     *
     * @return bool
     */
    public function has( string $key ) :bool
    {
        return isset( $this->catalogues[ $key ] ) ;
    }

    /**
     * Returns the keys of the catalogues, in the order of the configuration.
     *
     * @return list<string>
     */
    public function keys() :array
    {
        return array_keys( $this->catalogues ) ;
    }

    /**
     * Returns the catalogues, in the order of the configuration.
     *
     * @return list<Catalogue>
     */
    public function values() :array
    {
        return array_values( $this->catalogues ) ;
    }
}
