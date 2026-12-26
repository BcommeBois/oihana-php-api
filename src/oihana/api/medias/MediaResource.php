<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\enums\Char ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaResourceType ;

use function oihana\api\medias\helpers\mediaIsLabel ;

/**
 * A type of resource that receives media : the products, the customers, the accounts…
 *
 * A type is declared in the code of the application, never in its data : it names its collection, the service of its
 * model — which says whether a resource exists, under its own conditions —, the path of its routes, and the field that
 * holds the name of a resource (`name` unless told), to say where a media is used. What changes
 * often — the properties of a type that hold media, `image`, `photos`, `notice` — lives in the data
 * ({@see MediaProperty}).
 *
 * It may also tell its label, and the properties its resources show : a property the data makes and the code never shows
 * holds media nobody sees.
 *
 * And it may tell the field that names the same resource in every instance, `identifier` : the key of a resource changes
 * from one database to another, a code given by another software does not. A media carried to another instance finds its
 * resources with it. A type that tells none keeps its links here.
 *
 * A type whose resources are read without an account says so, `open` : there is no right to ask for before their name is told.
 *
 * ```php
 * $products = MediaResource::fromArray( 'products' ,
 * [
 *     MediaResource::COLLECTION     => 'products' ,
 *     MediaResource::MODEL          => 'models:products' ,
 *     MediaResource::PATH           => '/products' ,
 *     MediaResource::NAME           => 'name' ,                                      // optional
 *     MediaResource::ALTERNATE_NAME => [ 'en' => 'Products' , 'fr' => 'Produits' ] , // optional
 *     MediaResource::FIELDS         => [ 'image' => false , 'photos' => true ] ,     // optional : true for a list
 *     MediaResource::IDENTIFIER     => 'sku' ,                                       // optional
 *     MediaResource::OPEN           => false ,                                       // optional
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
     * @param string                            $key           The identifier of the type : lowercase letters, digits and
     *                                                         underscores, starting with a letter.
     * @param string                            $collection    The collection of its resources.
     * @param string                            $model         The service of its model, in the container.
     * @param string                            $path          The path of its routes : `/products`.
     * @param string                            $name          The field of a resource that holds its name : `name`.
     * @param string|array<string, string>|null $alternateName The label of the type : a text, or a text by language ; null
     *                                                         when it tells none.
     * @param array<string, bool>|null          $fields        The properties its resources show, by name : true for a list
     *                                                         of media, false for a single one ; null when it does not tell.
     * @param string|null                       $identifier    The field that names the same resource in every instance, and one
     *                                                         resource only ; null when there is none.
     * @param bool                              $open          Whether its resources are read without an account : their name
     *                                                         is then told to whoever reads a media they use.
     *
     * @throws InvalidArgumentException If a value cannot be read.
     */
    public function __construct
    (
        public string            $key ,
        public string            $collection ,
        public string            $model ,
        public string            $path ,
        public string            $name          = self::DEFAULT_NAME ,
        public string|array|null $alternateName = null ,
        public ?array            $fields        = null ,
        public ?string           $identifier    = null ,
        public bool              $open          = false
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

        if ( $identifier !== null && preg_match( self::NAME_PATTERN , $identifier ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The type of resource "%s" names the field that identifies a resource with what is no field : "%s".' , $key , $identifier ) ) ;
        }

        if ( $alternateName !== null && ( $alternateName === Char::EMPTY || !mediaIsLabel( $alternateName ) ) )
        {
            throw new InvalidArgumentException( sprintf( 'The label of the type of resource "%s" must be a text, or a text by language.' , $key ) ) ;
        }

        foreach ( array_keys( $fields ?? [] ) as $field )
        {
            if ( preg_match( MediaProperty::NAME_PATTERN , $field ) !== 1 )
            {
                throw new InvalidArgumentException( sprintf( 'The type of resource "%s" shows a property whose name cannot be read : it must match %s, "%s" given.' , $key , MediaProperty::NAME_PATTERN , $field ) ) ;
            }
        }
    }

    /**
     * The label of a type : a text, or a text by language — optional.
     */
    public const string ALTERNATE_NAME = 'alternateName' ;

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
     * The properties the resources of a type show, by name : true for a list of media, false for a single one — optional.
     */
    public const string FIELDS = 'fields' ;

    /**
     * The field that names the same resource in every instance — optional.
     */
    public const string IDENTIFIER = 'identifier' ;

    /**
     * The service of the model of the resources of a type.
     */
    public const string MODEL = 'model' ;

    /**
     * The field of a resource that holds its name — optional.
     */
    public const string NAME = 'name' ;

    /**
     * The pattern of the field of the name, and of the one that identifies : a letter or an underscore, then letters, digits
     * and underscores.
     */
    public const string NAME_PATTERN = '/^[a-zA-Z_][a-zA-Z0-9_]*$/' ;

    /**
     * Whether the resources of a type are read without an account — optional, false unless told.
     */
    public const string OPEN = 'open' ;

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
     * The keys a declaration may leave out.
     */
    private const array OPTIONAL =
    [
        self::ALTERNATE_NAME ,
        self::FIELDS         ,
        self::IDENTIFIER     ,
        self::NAME           ,
        self::OPEN           ,
    ] ;

    /**
     * Creates a type of resource from its declaration.
     *
     * Every key is required but {@see self::ALTERNATE_NAME}, {@see self::FIELDS}, {@see self::IDENTIFIER},
     * {@see self::NAME} and {@see self::OPEN}, and a key the type does not know is refused — a misspelled declaration would
     * otherwise be dropped in silence.
     *
     * @param string       $key        The identifier of the type.
     * @param array<mixed> $definition The declaration, with {@see self::COLLECTION}, {@see self::MODEL}, {@see self::PATH},
     *                                 {@see self::NAME} when the name of a resource is not held by `name`, and, when the type
     *                                 tells them, {@see self::ALTERNATE_NAME}, {@see self::FIELDS},
     *                                 {@see self::IDENTIFIER} and {@see self::OPEN}.
     *
     * @return MediaResource
     *
     * @throws InvalidArgumentException If the declaration cannot be read.
     */
    public static function fromArray( string $key , array $definition ) :MediaResource
    {
        $unknown = array_diff( array_map( strval( ... ) , array_keys( $definition ) ) , [ ...self::KEYS , ...self::OPTIONAL ] ) ;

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

        $identifier = $definition[ self::IDENTIFIER ] ?? null ;

        if ( $identifier !== null && !is_string( $identifier ) )
        {
            throw new InvalidArgumentException( sprintf( 'The type of resource "%s" must give its "%s", when it gives it, as a string.' , $key , self::IDENTIFIER ) ) ;
        }

        $label = $definition[ self::ALTERNATE_NAME ] ?? null ;

        if ( $label !== null && !is_string( $label ) && !is_array( $label ) )
        {
            throw new InvalidArgumentException( sprintf( 'The type of resource "%s" must give its "%s", when it gives it, as a text, or a text by language.' , $key , self::ALTERNATE_NAME ) ) ;
        }

        $fields = $definition[ self::FIELDS ] ?? null ;

        if ( $fields !== null && ( !is_array( $fields ) || array_any( $fields , static fn( mixed $list ) :bool => !is_bool( $list ) ) ) )
        {
            throw new InvalidArgumentException( sprintf( 'The type of resource "%s" must give its "%s", when it gives them, as a table : true for a list of media, false for a single one, by name.' , $key , self::FIELDS ) ) ;
        }

        $open = $definition[ self::OPEN ] ?? false ;

        if ( !is_bool( $open ) )
        {
            throw new InvalidArgumentException( sprintf( 'The type of resource "%s" must give its "%s", when it gives it, as true or false.' , $key , self::OPEN ) ) ;
        }

        /**
         * @var string|array<string, string>|null $label
         * @var array<string, bool>|null          $fields
         */
        return new MediaResource( $key , $values[ self::COLLECTION ] , $values[ self::MODEL ] , $values[ self::PATH ] , $name , $label , $fields , $identifier , $open ) ;
    }

    /**
     * Tells whether the resources of the type show a property.
     *
     * @param string $property The name of the property.
     *
     * @return bool|null Null when the type does not tell the properties it shows.
     */
    public function shows( string $property ) :?bool
    {
        return $this->fields === null ? null : array_key_exists( $property , $this->fields ) ;
    }

    /**
     * Returns the type as a reader reads it : its key, its label, its path and the properties it shows. Its collection and
     * its model stay in the code.
     *
     * @return MediaResourceType
     */
    public function type() :MediaResourceType
    {
        return new MediaResourceType
        ([
            Schema::_KEY              => $this->key ,
            Schema::ALTERNATE_NAME    => $this->alternateName ,
            MediaResourceType::FIELDS => $this->fields ,
            MediaResourceType::PATH   => $this->path ,
        ]) ;
    }
}
