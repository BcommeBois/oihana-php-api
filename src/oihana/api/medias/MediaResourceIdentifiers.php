<?php

namespace oihana\api\medias ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\ContainerInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * What names the same resource in every instance : the key of a resource changes from one database to another, the field its
 * type tells ({@see MediaResource::IDENTIFIER}) does not.
 *
 * ```php
 * $identifiers->of( $shows , [ '812' , '813' ] ) ; // [ '812' => 'S-204' , '813' => 'S-205' ]
 * $identifiers->keyOf( $shows , 'S-204' ) ;          // '812' here, '9077' in another instance
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaResourceIdentifiers
{
    /**
     * Creates the reader of the identifiers.
     *
     * @param ContainerInterface $container The container that holds the models the types of resource name.
     */
    public function __construct( private ContainerInterface $container )
    {
    }

    /**
     * The bind variable of an identifier.
     */
    public const string BIND_IDENTIFIER = 'mediaResourceIdentifiersIdentifier' ;

    /**
     * The bind variable of the keys of the resources.
     */
    public const string BIND_KEYS = 'mediaResourceIdentifiersKeys' ;

    /**
     * Returns the key of the resource of a type an identifier names.
     *
     * @param MediaResource $resource   The type of the resource.
     * @param int|string    $identifier The identifier, a number or a text as the resource writes it : `505` is not `'505'`.
     *
     * @return string|null Null when none has it, when several do — nothing tells which one is meant —, or when the type tells
     *                     no field.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function keyOf( MediaResource $resource , int|string $identifier ) :?string
    {
        $model = $this->modelOf( $resource ) ;

        if ( $resource->identifier === null || $model === null )
        {
            return null ;
        }

        $binds = [] ;

        $documents = $model->list
        ([
            Arango::CONDITIONS   => [ equal( key( $resource->identifier , AQL::DOC ) , aqlBind( $identifier , $binds , self::BIND_IDENTIFIER ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => 2 ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
        ]) ;

        $document = count( $documents ) === 1 ? $documents[ 0 ] : null ;
        $key      = is_object( $document ) ? ( $document->{ Schema::_KEY } ?? null ) : null ;

        return is_string( $key ) ? $key : null ;
    }

    /**
     * Returns the identifiers of several resources of a type, in one reading.
     *
     * @param MediaResource $resource The type of the resources.
     * @param list<string>  $keys     Their keys.
     *
     * @return array<array-key, int|string> The identifier of each, by key. A resource that is gone, or whose field holds no
     *                                      number and no text, is left out ; so are all those of a type that tells no field.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function of( MediaResource $resource , array $keys ) :array
    {
        $field = $resource->identifier ;
        $model = $keys === [] ? null : $this->modelOf( $resource ) ;

        if ( $field === null || $model === null )
        {
            return [] ;
        }

        $binds       = [] ;
        $identifiers = [] ;

        $documents = $model->list
        ([
            Arango::CONDITIONS   => [ in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $keys , $binds , self::BIND_KEYS ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT , $field => Filter::DEFAULT ] ,
        ]) ;

        foreach ( $documents as $document )
        {
            $key        = is_object( $document ) ? ( $document->{ Schema::_KEY } ?? null ) : null ;
            $identifier = is_object( $document ) ? ( $document->{ $field       } ?? null ) : null ;

            if ( is_string( $key ) && ( is_int( $identifier ) || ( is_string( $identifier ) && $identifier !== Char::EMPTY ) ) )
            {
                $identifiers[ $key ] = $identifier ;
            }
        }

        return $identifiers ;
    }

    /**
     * Returns the model of a type of resource ; null when the container holds none that reads a list.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function modelOf( MediaResource $resource ) :?ListModel
    {
        $model = $this->container->has( $resource->model ) ? $this->container->get( $resource->model ) : null ;

        return $model instanceof ListModel ? $model : null ;
    }
}
