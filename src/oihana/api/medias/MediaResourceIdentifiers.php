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
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * What names the same resource in every instance : the key of a resource changes from one database to another, the field its
 * type tells ({@see MediaResource::IDENTIFIER}) does not.
 *
 * ```php
 * $identifiers->of( $shows , [ '812' , '813' ] ) ; // [ '812' => 'S-204' , '813' => 'S-205' ]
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
     * The bind variable of the keys of the resources.
     */
    public const string BIND_KEYS = 'mediaResourceIdentifiersKeys' ;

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

        if ( $field === null || $keys === [] || !$this->container->has( $resource->model ) )
        {
            return [] ;
        }

        $model = $this->container->get( $resource->model ) ;

        if ( !$model instanceof ListModel )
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
}
