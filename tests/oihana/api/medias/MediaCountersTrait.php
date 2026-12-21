<?php

namespace tests\oihana\api\medias ;

use Memcached ;

/**
 * A Memcached client whose values are in memory.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
trait MediaCountersTrait
{
    /**
     * Whether the client does not answer.
     */
    protected bool $cacheDown = false ;

    /**
     * The values, by key.
     *
     * @var array<string, mixed>
     */
    protected array $counters = [] ;

    /**
     * How long each value lives, by key, in seconds.
     *
     * @var array<string, int>
     */
    protected array $lives = [] ;

    /**
     * Returns the client.
     */
    protected function memcached() :Memcached
    {
        $memcached = $this->createStub( Memcached::class ) ;

        $step = function( string $key , int $by ) :int|false
        {
            $value = $this->cacheDown ? null : ( $this->counters[ $key ] ?? null ) ;

            return is_int( $value ) ? $this->counters[ $key ] = $value + $by : false ;
        } ;

        $keep = function( string $key , mixed $value , int $life ) :bool
        {
            if ( $this->cacheDown )
            {
                return false ;
            }

            $this->counters[ $key ] = $value ;
            $this->lives   [ $key ] = $life ;

            return true ;
        } ;

        $memcached->method( 'add' )->willReturnCallback( fn( string $key , mixed $value , int $life = 0 ) :bool => !isset( $this->counters[ $key ] ) && $keep( $key , $value , $life ) ) ;
        $memcached->method( 'set' )->willReturnCallback( $keep ) ;

        $memcached->method( 'delete' )->willReturnCallback( function( string $key ) :bool
        {
            $known = !$this->cacheDown && isset( $this->counters[ $key ] ) ;

            if ( $known )
            {
                unset( $this->counters[ $key ] ) ;
            }

            return $known ;
        }) ;

        $memcached->method( 'decrement'        )->willReturnCallback( static fn( string $key ) :int|false => $step( $key , -1 ) ) ;
        $memcached->method( 'increment'        )->willReturnCallback( static fn( string $key ) :int|false => $step( $key ,  1 ) ) ;
        $memcached->method( 'get'              )->willReturnCallback( fn( string $key ) :mixed => $this->cacheDown ? false : ( $this->counters[ $key ] ?? false ) ) ;
        $memcached->method( 'getResultCode'    )->willReturnCallback( fn() :int => $this->cacheDown ? Memcached::RES_HOST_LOOKUP_FAILURE : Memcached::RES_NOTFOUND ) ;
        $memcached->method( 'getResultMessage' )->willReturnCallback( fn() :string => $this->cacheDown ? 'SERVER IS DOWN' : 'NOT FOUND' ) ;

        return $memcached ;
    }
}
