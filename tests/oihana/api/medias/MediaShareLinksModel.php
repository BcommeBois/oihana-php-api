<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\MediaShareLinks ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

/**
 * An in-memory model of the share links, for the tests of {@see MediaShareLinks} : a query keeps what its bind variables
 * name.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
final class MediaShareLinksModel implements DeleteModel , GetModel , InsertModel , ListModel , UpdateModel
{
    /**
     * The links, by key.
     *
     * @var array<array-key, array<string, mixed>>
     */
    public array $links = [] ;

    /**
     * Whether each update touched the date of change.
     *
     * @var list<bool>
     */
    public array $touches = [] ;

    /**
     * The key of the next link.
     */
    private int $next = 9001 ;

    /**
     * @param array<string, mixed> $init
     *
     * @return list<object>
     */
    public function delete( array $init = [] ) :array
    {
        $removed = [] ;

        foreach ( (array) ( $init[ Arango::VALUE ] ?? [] ) as $key )
        {
            if ( is_string( $key ) && isset( $this->links[ $key ] ) )
            {
                $removed[] = (object) $this->links[ $key ] ;
                unset( $this->links[ $key ] ) ;
            }
        }

        return $removed ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function exist( array $init = [] ) :bool
    {
        return $this->get( $init ) !== null ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function get( array $init = [] ) :?object
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        return is_string( $key ) && isset( $this->links[ $key ] ) ? (object) $this->links[ $key ] : null ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function insert( array $init = [] ) :object
    {
        $key  = (string) $this->next++ ;
        $link = [ Schema::_KEY => $key , Schema::CREATED => '2027-01-12T08:00:00.' . $key . 'Z' ] ;

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $link[ (string) $name ] = $value ;
        }

        $this->links[ $key ] = $link ;

        return (object) $link ;
    }

    /**
     * @param array<string, mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $binds  = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $limit  = $init[ Arango::LIMIT ] ?? null ;
        $before = $binds[ MediaShareLinks::BIND_BEFORE ] ?? null ;
        $found  = [] ;

        foreach ( $this->links as $link )
        {
            $kept = match ( true )
            {
                isset( $binds[ MediaShareLinks::BIND_AUTHOR ] ) && ( $link[ Schema::AUTHOR ] ?? null ) !== $binds[ MediaShareLinks::BIND_AUTHOR ]                                    => false ,
                isset( $binds[ MediaShareLinks::BIND_OBJECT ] ) && !in_array( $link[ MediaShareLinkField::OBJECT ] ?? null , (array) $binds[ MediaShareLinks::BIND_OBJECT ] , true ) => false ,
                isset( $binds[ MediaShareLinks::BIND_TYPE   ] ) && ( $link[ MediaShareLinkField::TYPE ] ?? null ) !== $binds[ MediaShareLinks::BIND_TYPE ]                           => false ,
                $before !== null && ( $link[ MediaShareLinkField::EXPIRES ] ?? null ) >= $before                                                                                     => false ,
                default                                                                                                                                                              => true ,
            } ;

            if ( $kept )
            {
                $found[] = (object) $link ;
            }
        }

        return is_int( $limit ) ? array_slice( $found , 0 , $limit ) : $found ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function update( array $init = [] ) :?object
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        if ( !is_string( $key ) || !isset( $this->links[ $key ] ) )
        {
            return null ;
        }

        $this->touches[] = ( $init[ Arango::TOUCH ] ?? true ) === true ;

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $this->links[ $key ][ (string) $name ] = $value ;
        }

        return (object) $this->links[ $key ] ;
    }
}
