<?php

namespace tests\oihana\api\auth\casbin\mocks ;

use Memcached ;

/**
 * A Memcached that lives in an array : what the unit tests need of `get`,
 * `set`, `add`, `increment` and `getResultCode`, with the result codes of the
 * real one.
 */
class InMemoryMemcached extends Memcached
{
    /** @var array<string, mixed> */
    public array $store = [] ;

    public int $reads  = 0 ;
    public int $writes = 0 ;

    protected int $code = Memcached::RES_SUCCESS ;

    public function get( string $key , ?callable $cache_cb = null , int $get_flags = 0 ) :mixed
    {
        $this->reads++ ;

        if ( !array_key_exists( $key , $this->store ) )
        {
            $this->code = Memcached::RES_NOTFOUND ;
            return false ;
        }

        $this->code = Memcached::RES_SUCCESS ;
        return $this->store[ $key ] ;
    }

    public function set( string $key , mixed $value , int $expiration = 0 ) :bool
    {
        $this->writes++ ;
        $this->store[ $key ] = $value ;
        $this->code = Memcached::RES_SUCCESS ;
        return true ;
    }

    public function add( string $key , mixed $value , int $expiration = 0 ) :bool
    {
        if ( array_key_exists( $key , $this->store ) )
        {
            $this->code = Memcached::RES_NOTSTORED ;
            return false ;
        }

        return $this->set( $key , $value , $expiration ) ;
    }

    public function increment( string $key , int $offset = 1 , int $initial_value = 0 , int $expiry = 0 ) :int|false
    {
        if ( !isset( $this->store[ $key ] ) || !is_numeric( $this->store[ $key ] ) )
        {
            $this->code = Memcached::RES_NOTFOUND ;
            return false ;
        }

        $this->store[ $key ] = (int) $this->store[ $key ] + $offset ;
        $this->code = Memcached::RES_SUCCESS ;
        return $this->store[ $key ] ;
    }

    public function getResultCode() :int
    {
        return $this->code ;
    }
}
