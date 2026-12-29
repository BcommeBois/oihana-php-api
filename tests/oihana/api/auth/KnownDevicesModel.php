<?php

namespace tests\oihana\api\auth ;

use DateTimeImmutable ;
use RuntimeException ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\auth\KnownDevice ;

/**
 * Devices kept in memory : written once by their key, listed as the conditions of {@see \oihana\api\auth\KnownDevices} ask, and
 * removed with their user.
 *
 * @package tests\oihana\api\auth
 * @author  Marc Alcaraz
 */
final class KnownDevicesModel extends Documents
{
    /**
     * Creates the model.
     *
     * @param DateTimeImmutable $now The current date : what the store writes as the first use.
     */
    public function __construct( public DateTimeImmutable $now )
    {
    }

    /**
     * What was asked of the last list.
     *
     * @var array<array-key, mixed>
     */
    public array $asked = [] ;

    /**
     * Whether the store fails.
     */
    public bool $broken = false ;

    /**
     * The devices, by their key.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $devices = [] ;

    /**
     * How many times a list was read.
     */
    public int $lists = 0 ;

    /**
     * The options of the last write.
     */
    public mixed $options = null ;

    /**
     * @param array<array-key, mixed> $init
     */
    public function delete( array $init = [] ) :null
    {
        if( $this->broken )
        {
            throw new RuntimeException( 'no base' ) ;
        }

        $this->devices = array_filter( $this->devices , static fn( array $device ) :bool => $device[ $init[ Arango::KEY ] ] !== $init[ Arango::VALUE ] ) ;

        return null ;
    }

    /**
     * @param array<array-key, mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $this->asked = $init ;
        $this->lists++ ;

        [ $userKey , $created ] = array_values( $init[ Arango::BINDS ] ) ;

        $found = array_filter( $this->devices , static fn( array $device ) :bool => $device[ KnownDevice::USER_ID ] === $userKey && $device[ Schema::CREATED ] < $created ) ;

        return array_map( static fn( array $device ) :object => (object) $device , array_values( $found ) ) ;
    }

    /**
     * @param array<array-key, mixed> $init
     */
    public function upsert( array $init = [] ) :object
    {
        $key           = $init[ Arango::SEARCH ][ Schema::_KEY ] ;
        $now           = $this->now->format( 'Y-m-d\TH:i:s.v\Z' ) ;
        $this->options = $init[ Arango::OPTIONS ] ?? null ;

        $this->devices[ $key ] = isset( $this->devices[ $key ] )
            ? [ ...$this->devices[ $key ] , ...$init[ Arango::UPDATE ] , Schema::MODIFIED => $now ]
            : [ ...$init[ Arango::INSERT ] , Schema::CREATED => $now , Schema::MODIFIED => $now ] ;

        return (object) $this->devices[ $key ] ;
    }
}
