<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

/**
 * A type of resource that receives media : the products, the customers, the accounts…
 *
 * A type is declared in the code of the application, never in its data : it names its collection, the service of its
 * model — which says whether a resource exists, under its own conditions —, the path of its routes, and the field that
 * holds the name of a resource (`name` unless told), to say where a media is used. What changes
 * often — the properties of a type that hold media, `image`, `photos`, `notice` — lives in the data
 * ({@see MediaProperty}).
 *
 * ```php
 * $products = MediaResource::fromArray( 'products' ,
 * [
 *     MediaResource::COLLECTION => 'products' ,
 *     MediaResource::MODEL      => 'models:products' ,
 *     MediaResource::PATH       => '/products' ,
 *     MediaResource::NAME       => 'name' ,       // optional
 * ]) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaResource
{
    /**
     * Creates a type of resource.
     *
     * @param string $key        The identifier of the type : lowercase letters, digits and underscores, starting with a letter.
     * @param string $collection The collection of its resources.
     * @param string $model      The service of its model, in the container.
     * @param string $path       The path of its routes : `/products`.
     * @param string $name       The field of a resource that holds its name : `name`.
     *
     * @throws InvalidArgumentException If a value cannot be read.
     */
    public function __construct
    (
        public string $key ,
        public string $collection ,
        public string $model ,
        public string $path ,
        public string $name = self::DEFAULT_NAME
    )
    {
        if ( preg_match( Catalogue::KEY_PATTERN , $key ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The key of a type of resource must match %s, "%s" given.' , Catalogue::KEY_PATTERN , $key ) ) ;
        }

        if ( preg_match( self::COLLECTION_PATTERN , $collection ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The type of resource "%s" names a collection it cannot read : "%s".' , $key , $collection ) ) ;
        }

        if ( trim( $model ) === '' )
        {
            throw new InvalidArgumentException( sprintf( 'The type of resource "%s" must name the service of its model.' , $key ) ) ;
        }

        if ( preg_match( self::PATH_PATTERN , $path ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The path of the type of resource "%s" must start with a slash and not end with one, "%s" given.' , $key , $path ) ) ;
        }

        if ( preg_match( self::NAME_PATTERN , $name ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The type of resource "%s" names the field of its name with what is no field : "%s".' , $key , $name ) ) ;
        }
    }

    /**
     * The collection of the resources of a type.
     */
    public const string COLLECTION = 'collection' ;

    /**
     * The pattern of the name of a collection : a letter, then letters, digits, underscores and hyphens.
     */
    public const string COLLECTION_PATTERN = '/^[a-zA-Z][a-zA-Z0-9_-]*$/' ;

    /**
     * The field that holds the name of a resource, unless the type says another.
     */
    public const string DEFAULT_NAME = 'name' ;

    /**
     * The service of the model of the resources of a type.
     */
    public const string MODEL = 'model' ;

    /**
     * The field of a resource that holds its name — optional.
     */
    public const string NAME = 'name' ;

    /**
     * The pattern of the field of the name : a letter or an underscore, then letters, digits and underscores.
     */
    public const string NAME_PATTERN = '/^[a-zA-Z_][a-zA-Z0-9_]*$/' ;

    /**
     * The path of the routes of a type.
     */
    public const string PATH = 'path' ;

    /**
     * The pattern of a path : a slash, then segments separated by slashes, with no slash at the end.
     */
    public const string PATH_PATTERN = '/^(\/[a-zA-Z0-9._-]+)+$/' ;

    /**
     * The keys a declaration may hold.
     */
    private const array KEYS =
    [
        self::COLLECTION ,
        self::MODEL      ,
        self::PATH       ,
    ] ;

    /**
     * Creates a type of resource from its declaration.
     *
     * Every key is required but {@see self::NAME}, and a key the type does not know is refused — a misspelled
     * declaration would otherwise be dropped in silence.
     *
     * @param string       $key        The identifier of the type.
     * @param array<mixed> $definition The declaration, with {@see self::COLLECTION}, {@see self::MODEL}, {@see self::PATH},
     *                                 and {@see self::NAME} when the name of a resource is not held by `name`.
     *
     * @return MediaResource
     *
     * @throws InvalidArgumentException If the declaration cannot be read.
     */
    public static function fromArray( string $key , array $definition ) :MediaResource
    {
        $unknown = array_diff( array_map( strval( ... ) , array_keys( $definition ) ) , [ ...self::KEYS , self::NAME ] ) ;

        if ( $unknown !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'The type of resource "%s" has keys it does not know : %s.' , $key , implode( ', ' , $unknown ) ) ) ;
        }

        $values = [] ;

        foreach ( self::KEYS as $name )
        {
            $value = $definition[ $name ] ?? null ;

            if ( !is_string( $value ) )
            {
                throw new InvalidArgumentException( sprintf( 'The type of resource "%s" must give its "%s", as a string.' , $key , $name ) ) ;
            }

            $values[ $name ] = $value ;
        }

        $name = $definition[ self::NAME ] ?? self::DEFAULT_NAME ;

        if ( !is_string( $name ) )
        {
            throw new InvalidArgumentException( sprintf( 'The type of resource "%s" must give its "%s", when it gives it, as a string.' , $key , self::NAME ) ) ;
        }

        return new MediaResource( $key , $values[ self::COLLECTION ] , $values[ self::MODEL ] , $values[ self::PATH ] , $name ) ;
    }
}
