<?php

namespace tests\oihana\api\medias ;

use oihana\arango\db\options\UpdateOptions ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateManyModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaProperty ;

use RuntimeException ;

/**
 * The model of the properties — or of the catalogues, or of the storages —, in memory : its documents by key, and the
 * count of its writings. Its `updateMany()` writes all the documents or none, as the base does.
 */
final class MediaPropertiesModel implements DeleteModel , GetModel , InsertModel , ListModel , UpdateManyModel , UpdateModel
{
    /**
     * Creates the model.
     *
     * @param class-string|null $schema The class of the documents, as `AQL::SCHEMA` gives it to a model ; null : plain
     *                                  objects.
     */
    public function __construct( public ?string $schema = MediaProperty::class )
    {
    }

    use ReadsDocuments ;

    /**
     * The documents, by key.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $documents = [] ;

    /**
     * How many times the model wrote.
     */
    public int $writes = 0 ;

    /**
     * Removes the document of a key.
     *
     * @param array<mixed> $init
     */
    public function delete( array $init = [] ) :?object
    {
        $key      = $init[ Arango::VALUE ] ?? null ;
        $document = is_string( $key ) ? ( $this->documents[ $key ] ?? null ) : null ;

        if ( $document === null )
        {
            return null ;
        }

        unset( $this->documents[ $key ] ) ;

        return $this->document( $document ) ;
    }

    /**
     * Whether the document of a key is there.
     *
     * @param array<mixed> $init
     */
    public function exist( array $init = [] ) :bool
    {
        return $this->get( $init ) !== null ;
    }

    /**
     * Returns the document of a key.
     *
     * @param array<mixed> $init
     */
    public function get( array $init = [] ) :?object
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        return is_string( $key ) && isset( $this->documents[ $key ] ) ? $this->document( $this->documents[ $key ] ) : null ;
    }

    /**
     * Writes a document, with its key.
     *
     * @param array<mixed> $init
     */
    public function insert( array $init = [] ) :mixed
    {
        $document = [] ;

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $document[ (string) $name ] = $value ;
        }

        $key = $document[ Schema::_KEY ] ?? null ;

        if ( !is_string( $key ) )
        {
            return null ;
        }

        $this->documents[ $key ] = $document ;
        $this->writes++ ;

        return $this->document( $document ) ;
    }

    /**
     * Returns every document, in the order they were written.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        return array_values( array_map( fn( array $document ) :object => $this->document( $document ) , $this->documents ) ) ;
    }

    /**
     * Changes the fields of the document of a key. As in the base, an object is merged with the one that is there, unless
     * `mergeObjects` is false ; a list replaces it.
     *
     * @param array<mixed> $init
     */
    public function update( array $init = [] ) :mixed
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        if ( !is_string( $key ) || !isset( $this->documents[ $key ] ) )
        {
            return null ;
        }

        $merges = ( ( (array) ( $init[ Arango::OPTIONS ] ?? [] ) )[ UpdateOptions::MERGE_OBJECTS ] ?? true ) === true ;

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $before = $this->documents[ $key ][ (string) $name ] ?? null ;

            $this->documents[ $key ][ (string) $name ] = $merges && self::isTable( $before ) && self::isTable( $value ) ? array_replace_recursive( $before , $value ) : $value ;
        }

        $this->writes++ ;

        return $this->document( $this->documents[ $key ] ) ;
    }

    /**
     * Whether a value is an object of the base : an array with names, which an empty one has not.
     *
     * @phpstan-assert-if-true array<string, mixed> $value
     */
    private static function isTable( mixed $value ) :bool
    {
        return is_array( $value ) && !array_is_list( $value ) ;
    }

    /**
     * Changes the fields of several documents, by key : all of them, or none when a key names no document.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     *
     * @throws RuntimeException When a key names no document — nothing is written.
     */
    public function updateMany( array $init = [] ) :array
    {
        $documents = (array) ( $init[ Arango::DOCUMENTS ] ?? [] ) ;

        foreach ( array_keys( $documents ) as $key )
        {
            if ( !isset( $this->documents[ (string) $key ] ) )
            {
                throw new RuntimeException( sprintf( 'document not found : %s' , $key ) ) ;
            }
        }

        $written = [] ;

        foreach ( $documents as $key => $fields )
        {
            foreach ( (array) $fields as $name => $value )
            {
                $this->documents[ (string) $key ][ (string) $name ] = $value ;
            }

            $written[] = $this->document( $this->documents[ (string) $key ] ) ;
        }

        $this->writes++ ;

        return $written ;
    }
}
