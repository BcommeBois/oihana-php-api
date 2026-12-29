<?php

namespace tests\oihana\api\privacy ;

use Closure ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

/**
 * Documents given as they are : each list is kept, to be looked at, and answered by what the test says.
 *
 * @package tests\oihana\api\privacy
 * @author  Marc Alcaraz
 */
final class PrivacyModel extends Documents
{
    /**
     * Creates the model.
     *
     * @param string                                                 $collection The name of the collection.
     * @param (Closure(array<array-key, mixed>): list<object>)|null $answer     Answers a list, from its options.
     */
    public function __construct( string $collection , private readonly ?Closure $answer = null )
    {
        $this->collection = $collection ;
        $this->queryId    = $collection ;
    }

    /**
     * The options of each list, the first one first.
     *
     * @var list<array<array-key, mixed>>
     */
    public array $listed = [] ;

    /**
     * Returns the conditions of a list, with the values in place of the bind variables.
     *
     * @param int $index The list : `0` for the first one.
     *
     * @return list<string>
     */
    public function conditions( int $index = 0 ) :array
    {
        $values = [] ;

        foreach( $this->listed[ $index ][ Arango::BINDS ] as $name => $value )
        {
            $values[ '@' . $name ] = json_encode( $value , JSON_UNESCAPED_SLASHES ) ;
        }

        return array_map( static fn( string $condition ) :string => strtr( $condition , $values ) , $this->listed[ $index ][ Arango::CONDITIONS ] ) ;
    }

    /**
     * @param array<array-key, mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $this->listed[] = $init ;

        return $this->answer === null ? [] : ( $this->answer )( $init ) ;
    }
}
