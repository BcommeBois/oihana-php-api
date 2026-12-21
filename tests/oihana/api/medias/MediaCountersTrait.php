<?php

namespace tests\oihana\api\medias ;

use Memcached ;

/**
 * A Memcached client whose counters are in memory.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
trait MediaCountersTrait
{
    /**
     * The counters, by key.
     *
     * @var array<string, int>
     */
    protected array $counters = [] ;

    /**
     * Returns the client.
     */
    protected function memcached() :Memcached
    {
        $memcached = $this->createStub( Memcached::class ) ;

        $memcached->method( 'add' )->willReturnCallback( function( string $key , mixed $value ) :bool
        {
            if ( isset( $this->counters[ $key ] ) )
            {
                return false ;
            }

            $this->counters[ $key ] = is_int( $value ) ? $value : 0 ;

            return true ;
        }) ;

        $memcached->method( 'decrement' )->willReturnCallback( fn( string $key ) :int|false => isset( $this->counters[ $key ] ) ? --$this->counters[ $key ] : false ) ;
        $memcached->method( 'get'       )->willReturnCallback( fn( string $key ) :int|false => $this->counters[ $key ] ?? false ) ;
        $memcached->method( 'increment' )->willReturnCallback( fn( string $key ) :int|false => isset( $this->counters[ $key ] ) ? ++$this->counters[ $key ] : false ) ;

        return $memcached ;
    }
}
