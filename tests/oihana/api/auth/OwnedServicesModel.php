<?php

namespace tests\oihana\api\auth ;

use RuntimeException ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\auth\Service ;

/**
 * Services kept in memory : listed by their owner when they are active, as {@see \oihana\api\auth\OwnedServicesAlerter} asks,
 * and written by their key.
 *
 * @package tests\oihana\api\auth
 * @author  Marc Alcaraz
 */
final class OwnedServicesModel extends Documents
{
    /**
     * Creates the model.
     *
     * @param array<string, array<string, mixed>> $services The services, by their key.
     */
    public function __construct( public array $services )
    {
    }

    /**
     * What each list was asked.
     *
     * @var list<array<array-key, mixed>>
     */
    public array $asked = [] ;

    /**
     * Whether the services cannot be read.
     */
    public bool $broken = false ;

    /**
     * The keys of the services that cannot be written.
     *
     * @var list<string>
     */
    public array $locked = [] ;

    /**
     * @param array<array-key, mixed> $init
     *
     * @return array<int, object>
     */
    public function list( array $init = [] ) :array
    {
        $this->asked[] = $init ;

        if( $this->broken )
        {
            throw new RuntimeException( 'base down' ) ;
        }

        $owner = array_values( $init[ Arango::BINDS ] )[ 0 ] ;
        $found = [] ;

        foreach( $this->services as $key => $service )
        {
            if( $service[ Schema::OWNER ] === $owner && $service[ Schema::ACTIVE ] === true )
            {
                $found[] = new Service( [ Schema::_KEY => (string) $key , ...$service ] ) ;
            }
        }

        return $found ;
    }

    /**
     * @param array<array-key, mixed> $init
     */
    public function update( array $init = [] ) :null
    {
        $key = $init[ Arango::VALUE ] ;

        if( in_array( $key , $this->locked , true ) )
        {
            throw new RuntimeException( 'write refused' ) ;
        }

        $this->services[ $key ] = [ ...$this->services[ $key ] , ...$init[ Arango::DOC ] ] ;

        return null ;
    }
}
