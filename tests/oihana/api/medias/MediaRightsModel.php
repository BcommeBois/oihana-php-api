<?php

namespace tests\oihana\api\medias ;

use oihana\arango\enums\Arango ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;

use org\schema\constants\Schema ;

/**
 * A model of the rights in memory — the permissions, the roles, the policies — : a document found by any of its fields,
 * a document written under a key it is given.
 */
final class MediaRightsModel implements GetModel , InsertModel
{
    /**
     * Creates the model.
     *
     * @param list<array<string, mixed>> $documents The documents, each with its key.
     */
    public function __construct( public array $documents = [] )
    {
    }

    /**
     * Whether a document holds the value in the field asked.
     *
     * @param array<mixed> $init
     */
    public function exist( array $init = [] ) :bool
    {
        return $this->get( $init ) !== null ;
    }

    /**
     * Returns the first document whose field (`key`, `_key` by default) holds the value.
     *
     * @param array<mixed> $init
     */
    public function get( array $init = [] ) :mixed
    {
        $field = $init[ Arango::KEY ] ?? Schema::_KEY ;
        $value = $init[ Arango::VALUE ] ?? null ;

        foreach ( $this->documents as $document )
        {
            if ( is_string( $field ) && ( $document[ $field ] ?? null ) === $value )
            {
                return (object) $document ;
            }
        }

        return null ;
    }

    /**
     * Writes a document under the key `p` + its rank.
     *
     * @param array<mixed> $init
     */
    public function insert( array $init = [] ) :mixed
    {
        $document = [ Schema::_KEY => 'p' . ( count( $this->documents ) + 1 ) ] ;

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $document[ (string) $name ] = $value ;
        }

        $this->documents[] = $document ;

        return (object) $document ;
    }
}
