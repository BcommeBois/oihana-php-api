<?php

namespace tests\oihana\api\auth ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

/**
 * Users kept in memory : read by their key, listed whatever the conditions, and written.
 *
 * @package tests\oihana\api\auth
 * @author  Marc Alcaraz
 */
final class AccountUsersModel extends Documents
{
    /**
     * Creates the model.
     *
     * @param array<array-key, array<string, mixed>> $users The users, by their key.
     */
    public function __construct( public array $users )
    {
    }

    /**
     * What was asked of the last list.
     *
     * @var array<array-key, mixed>
     */
    public array $asked = [] ;

    /**
     * How many times a list was read.
     */
    public int $lists = 0 ;

    /**
     * What was written, in order.
     *
     * @var list<mixed>
     */
    public array $written = [] ;

    /**
     * @param array<array-key, mixed> $init
     */
    public function get( array $init = [] ) :?object
    {
        $user = $this->users[ self::text( $init[ Arango::VALUE ] ?? null ) ] ?? null ;

        return $user === null ? null : (object) $user ;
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

        return array_map( static fn( array $user ) :object => (object) $user , array_values( $this->users ) ) ;
    }

    /**
     * @param array<array-key, mixed> $init
     */
    public function update( array $init = [] ) :?object
    {
        $key    = self::text( $init[ Arango::VALUE ] ?? null ) ;
        $fields = $init[ Arango::DOC ] ?? null ;

        $this->written[] = [ $key , $fields ] ;

        foreach ( is_array( $fields ) ? $fields : [] as $name => $value )
        {
            $this->users[ $key ][ (string) $name ] = $value ;
        }

        return $this->get( $init ) ;
    }

    /**
     * Returns a value when it is a text ; an empty one otherwise.
     */
    private static function text( mixed $value ) :string
    {
        return is_string( $value ) ? $value : '' ;
    }
}
