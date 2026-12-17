<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

/**
 * The register of the types of resource that receive media ({@see MediaResource}).
 *
 * Declared in the code of the application, read once ; a declaration it cannot read is refused whole :
 *
 * ```php
 * $resources = MediaResources::fromArray
 * ([
 *     'products' =>
 *     [
 *         MediaResource::COLLECTION => 'products' ,
 *         MediaResource::MODEL      => 'models:products' ,
 *         MediaResource::PATH       => '/products' ,
 *     ] ,
 * ]) ;
 *
 * $resources->has( 'products' ) ; // true
 * $resources->keys() ;            // [ 'products' ]
 * ```
 *
 * No type declared is a valid register : no resource then receives a media.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaResources
{
    /**
     * Creates the register.
     *
     * @param list<MediaResource> $resources The types, in the order of their declaration.
     *
     * @throws InvalidArgumentException If two types share a key.
     */
    public function __construct( array $resources = [] )
    {
        $byKey = [] ;

        foreach ( $resources as $resource )
        {
            if ( isset( $byKey[ $resource->key ] ) )
            {
                throw new InvalidArgumentException( sprintf( 'The type of resource "%s" is declared twice.' , $resource->key ) ) ;
            }

            $byKey[ $resource->key ] = $resource ;
        }

        $this->resources = $byKey ;
    }

    /**
     * The types, by key.
     *
     * @var array<string, MediaResource>
     */
    private array $resources ;

    /**
     * Creates the register from the declarations of the types, by key.
     *
     * @param array<mixed> $definitions The declarations : a table of {@see MediaResource::fromArray()} by key.
     *
     * @return MediaResources
     *
     * @throws InvalidArgumentException If a declaration cannot be read.
     */
    public static function fromArray( array $definitions ) :MediaResources
    {
        $resources = [] ;

        foreach ( $definitions as $key => $definition )
        {
            if ( !is_string( $key ) || !is_array( $definition ) )
            {
                throw new InvalidArgumentException( 'The types of resource that receive media must be tables, by key.' ) ;
            }

            $resources[] = MediaResource::fromArray( $key , $definition ) ;
        }

        return new MediaResources( $resources ) ;
    }

    /**
     * Returns the type of a key, or null when none is declared under it.
     *
     * @param string $key The key of the type.
     *
     * @return MediaResource|null
     */
    public function get( string $key ) :?MediaResource
    {
        return $this->resources[ $key ] ?? null ;
    }

    /**
     * Tells whether a type is declared under a key.
     *
     * @param string $key The key of the type.
     *
     * @return bool
     */
    public function has( string $key ) :bool
    {
        return isset( $this->resources[ $key ] ) ;
    }

    /**
     * Returns the keys of the types, in the order of their declaration.
     *
     * @return list<string>
     */
    public function keys() :array
    {
        return array_keys( $this->resources ) ;
    }

    /**
     * Returns the types, in the order of their declaration.
     *
     * @return list<MediaResource>
     */
    public function values() :array
    {
        return array_values( $this->resources ) ;
    }
}
