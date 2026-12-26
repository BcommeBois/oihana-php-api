<?php

namespace tests\oihana\api\commands\auth ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;
use oihana\exceptions\http\Error409 ;

use org\schema\constants\Schema ;

/**
 * The collections the commands of the seeds read and write, kept in memory.
 *
 * @package tests\oihana\api\commands\auth
 * @author  Marc Alcaraz
 */
final class AuthSeedStore
{
    /**
     * The documents, by collection then by key.
     *
     * @var array<string, array<string, array<string, mixed>>>
     */
    public array $documents = [] ;

    /**
     * The edges, by collection, as `<from> → <to>`.
     *
     * @var array<string, list<string>>
     */
    public array $edges = [] ;

    /**
     * The keys updated, by collection, in the order of the writings.
     *
     * @var array<string, list<string>>
     */
    public array $updated = [] ;

    /**
     * The model of a collection.
     *
     * @param string $collection The name of the collection.
     */
    public function documents( string $collection ) :Documents
    {
        return new class( $this , $collection ) extends Documents
        {
            public function __construct( private readonly AuthSeedStore $store , private readonly string $name ) {}

            public function get( array $init = [] ) :?object
            {
                foreach( $this->store->documents[ $this->name ] ?? [] as $document )
                {
                    if( ( $document[ $init[ Arango::KEY ] ] ?? null ) === $init[ Arango::VALUE ] )
                    {
                        return (object) $document ;
                    }
                }

                return null ;
            }

            public function insert( array $init = [] ) :?object
            {
                $key      = $this->name . ( count( $this->store->documents[ $this->name ] ?? [] ) + 1 ) ;
                $document = [ Schema::_KEY => $key , ...$init[ Arango::DOC ] ] ;

                $this->store->documents[ $this->name ][ $key ] = $document ;

                return (object) $document ;
            }

            public function list( array $init = [] ) :array
            {
                $page = array_slice( $this->store->documents[ $this->name ] ?? [] , $init[ Arango::OFFSET ] ?? 0 , $init[ Arango::LIMIT ] ?? null ) ;

                return array_values( array_map( fn( array $document ) :object => (object) $document , $page ) ) ;
            }

            public function update( array $init = [] ) :?object
            {
                $key = $init[ Arango::VALUE ] ;

                $this->store->documents[ $this->name ][ $key ] = [ ...$this->store->documents[ $this->name ][ $key ] , ...$init[ Arango::DOC ] ] ;
                $this->store->updated  [ $this->name ][]       = $key ;

                return (object) $this->store->documents[ $this->name ][ $key ] ;
            }
        } ;
    }

    /**
     * The model of a collection of edges.
     *
     * @param string $collection The name of the collection.
     */
    public function edges( string $collection ) :Edges
    {
        return new class( $this , $collection ) extends Edges
        {
            public function __construct( private readonly AuthSeedStore $store , private readonly string $name ) {}

            public function insertEdge( string $from , string $to , array $doc = [] , array $init = [] ) :?object
            {
                $edge = $from . ' → ' . $to ;

                if( in_array( $edge , $this->store->edges[ $this->name ] ?? [] , true ) )
                {
                    throw new Error409( 'An edge already exists.' ) ;
                }

                $this->store->edges[ $this->name ][] = $edge ;

                return (object) [] ;
            }
        } ;
    }
}
