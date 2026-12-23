<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\controllers\MediaSharePublicController ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaTrashCondition ;

/**
 * An in-memory model of the media, or of the folders, that a visitor reads : a query keeps what its bind variables name,
 * what its conditions leave, and only the fields it asks for.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
final class MediaPublicModel implements CountModel , GetModel , ListModel
{
    /**
     * @param array<array-key, array<string, mixed>> $documents The documents, by key.
     */
    public function __construct( public array $documents = [] )
    {
    }

    /**
     * The condition that leaves out what lies in a closed folder.
     */
    private const string OPEN = 'doc.closedIn == null' ;

    /**
     * What each list was asked, in order.
     *
     * @var list<array<string, mixed>>
     */
    private array $asked = [] ;

    /**
     * What every list was asked, in order, since the last {@see forget()}.
     *
     * @return list<array<string, mixed>>
     */
    public function asked() :array
    {
        return $this->asked ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function count( array $init = [] ) :int
    {
        return count( $this->found( $init ) ) ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function exist( array $init = [] ) :bool
    {
        return $this->get( $init ) !== null ;
    }

    /**
     * What the first list was asked, since the last {@see forget()}.
     *
     * @return array<string, mixed>
     */
    public function firstAsked() :array
    {
        return $this->asked[ 0 ] ?? [] ;
    }

    /**
     * Forgets what the lists were asked.
     */
    public function forget() :void
    {
        $this->asked = [] ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function get( array $init = [] ) :?object
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        return is_string( $key ) && isset( $this->documents[ $key ] ) ? self::read( $key , $this->documents[ $key ] , $init ) : null ;
    }

    /**
     * @param array<string, mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $this->asked[] = $init ;

        return $this->found( $init ) ;
    }

    /**
     * @param array<string, mixed> $init
     *
     * @return list<object>
     */
    private function found( array $init ) :array
    {
        $binds      = (array) ( $init[ Arango::BINDS      ] ?? [] ) ;
        $conditions = (array) ( $init[ Arango::CONDITIONS ] ?? [] ) ;
        $search     = $init[ Arango::SEARCH ] ?? null ;
        $limit      = $init[ Arango::LIMIT  ] ?? null ;
        $offset     = $init[ Arango::OFFSET ] ?? 0 ;
        $found      = [] ;

        foreach ( $this->documents as $key => $document )
        {
            $kept = match ( true )
            {
                isset( $binds[ MediaSharePublicController::BIND_FOLDER ] ) && ( $document[ Schema::IS_PART_OF ] ?? null ) !== $binds[ MediaSharePublicController::BIND_FOLDER ]                          => false ,
                isset( $binds[ MediaSharePublicController::BIND_NATURE ] ) && ( $document[ MediaProp::NATURE  ] ?? null ) !== $binds[ MediaSharePublicController::BIND_NATURE ]                          => false ,
                isset( $binds[ MediaSharePublicController::BIND_UNDER  ] ) && !in_array( $binds[ MediaSharePublicController::BIND_UNDER ] , (array) ( $document[ MediaProp::ANCESTORS ] ?? [] ) , true ) => false ,
                isset( $binds[ MediaSharePublicController::BIND_PATH   ] ) && !in_array( (string) $key , (array) $binds[ MediaSharePublicController::BIND_PATH ] , true )                                => false ,
                isset( $binds[ MediaSharePublicController::BIND_CLOSED_IN ] ) && ( $document[ MediaProp::CLOSED_IN ] ?? null ) !== $binds[ MediaSharePublicController::BIND_CLOSED_IN ]                      => false ,
                in_array( self::OPEN , $conditions , true ) && ( $document[ MediaProp::CLOSED_IN ] ?? null ) !== null                                                                                    => false ,
                in_array( mediaTrashCondition() , $conditions , true ) && ( $document[ MediaProp::TRASHED ] ?? null ) !== null                                                                           => false ,
                is_string( $search ) && is_string( $document[ Schema::NAME ] ?? null ) && !str_contains( $document[ Schema::NAME ] , $search )                                                           => false ,
                default                                                                                                                                                                                  => true ,
            } ;

            if ( $kept )
            {
                $found[] = self::read( (string) $key , $document , $init ) ;
            }
        }

        usort( $found , static fn( object $a , object $b ) :int => ( $a->name ?? null ) <=> ( $b->name ?? null ) ) ;

        return is_int( $limit ) && is_int( $offset ) ? array_slice( $found , $offset , $limit ) : $found ;
    }

    /**
     * A document with the fields a query asks for, all of them when it names none.
     *
     * @param array<string, mixed> $document
     * @param array<string, mixed> $init
     */
    private static function read( string $key , array $document , array $init ) :object
    {
        $fields = $init[ Arango::QUERY_FIELDS ] ?? null ;

        return (object) [ Schema::_KEY => $key , ...( is_array( $fields ) ? array_intersect_key( $document , $fields ) : $document ) ] ;
    }
}
