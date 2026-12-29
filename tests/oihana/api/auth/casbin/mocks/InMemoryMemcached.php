<?php

namespace tests\oihana\api\auth\casbin\mocks ;

use Memcached ;

/**
 * A Memcached that lives in an array : what the unit tests need of `get`,
 * `set`, `add`, `delete`, `increment`, `getMulti` and `getResultCode`, with the
 * result codes of the real one.
 */
class InMemoryMemcached extends Memcached
{
    /**
     * Whether the server answers nothing : every call then fails.
     */
    public bool $down = false ;

    /**
     * The seconds each key was given.
     *
     * @var array<string, int>
     */
    public array $expirations = [] ;

    /** @var array<string, mixed> */
    public array $store = [] ;

    public int $reads  = 0 ;
    public int $writes = 0 ;

    protected int $code = Memcached::RES_SUCCESS ;

    public function get( string $key , ?callable $cache_cb = null , int $get_flags = 0 ) :mixed
    {
        if ( $this->down )
        {
            return $this->unreachable() ;
        }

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
        if ( $this->down )
        {
            return $this->unreachable() ;
        }

        $this->writes++ ;
        $this->store[ $key ] = $value ;
        $this->expirations[ $key ] = $expiration ;
        $this->code = Memcached::RES_SUCCESS ;
        return true ;
    }

    public function add( string $key , mixed $value , int $expiration = 0 ) :bool
    {
        if ( !$this->down && array_key_exists( $key , $this->store ) )
        {
            $this->code = Memcached::RES_NOTSTORED ;
            return false ;
        }

        return $this->set( $key , $value , $expiration ) ;
    }

    public function increment( string $key , int $offset = 1 , int $initial_value = 0 , int $expiry = 0 ) :int|false
    {
        if ( $this->down )
        {
            return $this->unreachable() ;
        }

        if ( !isset( $this->store[ $key ] ) || !is_numeric( $this->store[ $key ] ) )
        {
            $this->code = Memcached::RES_NOTFOUND ;
            return false ;
        }

        $this->store[ $key ] = (int) $this->store[ $key ] + $offset ;
        $this->code = Memcached::RES_SUCCESS ;
        return $this->store[ $key ] ;
    }

    public function delete( string $key , int $time = 0 ) :bool
    {
        if ( $this->down )
        {
            return $this->unreachable() ;
        }

        $found      = array_key_exists( $key , $this->store ) ;
        $this->code = $found ? Memcached::RES_SUCCESS : Memcached::RES_NOTFOUND ;

        unset( $this->store[ $key ] ) ;

        return $found ;
    }

    public function getMulti( array $keys , int $get_flags = 0 ) :array|false
    {
        if ( $this->down )
        {
            return $this->unreachable() ;
        }

        return array_intersect_key( $this->store , array_flip( $keys ) ) ;
    }

    public function getResultCode() :int
    {
        return $this->code ;
    }

    /**
     * What every call answers when the server is down.
     *
     * @return false
     */
    private function unreachable() :false
    {
        $this->code = Memcached::RES_HOST_LOOKUP_FAILURE ;

        return false ;
    }
}
