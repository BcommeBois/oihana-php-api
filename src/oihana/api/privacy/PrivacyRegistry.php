<?php

namespace oihana\api\privacy ;

use InvalidArgumentException ;

use oihana\enums\Char ;

/**
 * Where the data of people are : the kinds of records one looks for them in, the places that hold something about them, and the
 * collections that hold nothing.
 *
 * Each collection is told, one way or the other. {@see self::undeclared()} gives those nobody spoke of : a test that asks it fails
 * the day a collection is added and forgotten.
 *
 * ```php
 * $registry = new PrivacyRegistry
 * (
 *     kinds   : [ 'users' => new PrivacyKind( $users ) ] ,
 *     places  : [ new PrivacyPlace( name : 'sessions' , model : $sessions , match : [ 'userId' => 'users.identifier' ] ) ] ,
 *     without : [ 'countries' ] ,
 * ) ;
 *
 * $registry->undeclared( [ 'countries' , 'newsletter' , 'sessions' ] ) ; // [ 'newsletter' ]
 * ```
 *
 * @package oihana\api\privacy
 * @author  Marc Alcaraz
 */
final readonly class PrivacyRegistry
{
    /**
     * Creates the registry.
     *
     * @param array<string, PrivacyKind>  $kinds    The kinds of records, by name.
     * @param list<PrivacyPlace>          $places   The places, in the order they are told.
     * @param list<string>                $without  The collections that hold no data about people.
     * @param list<array<string, string>> $excluded What is never read here, in words, by language : the backups, another software.
     *
     * @throws InvalidArgumentException When a place looks for a kind nobody declared or has no path, when two places have the same
     *                                  name, or when a collection of a place is said to hold nothing.
     */
    public function __construct
    (
        public array $kinds ,
        public array $places ,
        public array $without  = [] ,
        public array $excluded = []
    )
    {
        $names = [] ;

        foreach( $places as $place )
        {
            $refuse = static fn( string $why ) => throw new InvalidArgumentException
            (
                sprintf( 'The place "%s" %s.' , $place->name , $why )
            ) ;

            if( in_array( $place->name , $names , true ) )
            {
                throw new InvalidArgumentException( sprintf( 'Two places are named "%s".' , $place->name ) ) ;
            }

            if( $place->match === [] )
            {
                $refuse( 'does not tell where the person is' ) ;
            }

            if( in_array( $place->model->collection , $without , true ) )
            {
                $refuse( 'reads a collection said to hold no data' ) ;
            }

            foreach( $place->sources() as $source )
            {
                if( $source !== PrivacyPlace::EMAIL && !isset( $kinds[ self::kindOf( $source ) ] ) )
                {
                    $refuse( sprintf( 'looks for "%s", unknown' , $source ) ) ;
                }
            }

            $names[] = $place->name ;
        }
    }

    /**
     * Returns the attributes the places need of the records of a kind, beside their key.
     *
     * @param string $kind The name of the kind.
     *
     * @return list<string> Each one once.
     */
    public function attributesOf( string $kind ) :array
    {
        $attributes = [] ;

        foreach( $this->places as $place )
        {
            foreach( $place->sources() as $source )
            {
                if( str_starts_with( $source , $kind . Char::DOT ) )
                {
                    $attributes[] = substr( $source , strlen( $kind ) + 1 ) ;
                }
            }
        }

        return array_values( array_unique( $attributes ) ) ;
    }

    /**
     * Tells whether a source is an email address : it is then compared whatever its case, as people write it.
     *
     * It is the address given, {@see PrivacyPlace::EMAIL}, or an attribute its kind declares among its addresses : `users.email`.
     *
     * @param string $source The source.
     *
     * @return bool
     */
    public function isEmail( string $source ) :bool
    {
        [ $kind , $attribute ] = [ ...explode( Char::DOT , $source , 2 ) , null ] ;

        return $source === PrivacyPlace::EMAIL || in_array( $attribute , $this->kinds[ $kind ]->emails ?? [] , true ) ;
    }

    /**
     * Returns the collections nobody spoke of.
     *
     * @param list<string> $collections The names of the collections.
     *
     * @return list<string> Those that are neither read by a place, nor said to hold nothing.
     */
    public function undeclared( array $collections ) :array
    {
        $read = array_map( static fn( PrivacyPlace $place ) :?string => $place->model->collection , $this->places ) ;

        return array_values( array_diff( $collections , array_filter( $read ) , $this->without ) ) ;
    }

    /**
     * Returns the kind a source is about.
     *
     * @param string $source The source : `users`, or `users.identifier`.
     *
     * @return string Its name : `users`.
     */
    private static function kindOf( string $source ) :string
    {
        return explode( Char::DOT , $source , 2 )[ 0 ] ;
    }
}
