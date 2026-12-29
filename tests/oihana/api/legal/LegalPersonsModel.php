<?php

namespace tests\oihana\api\legal ;

use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

/**
 * Documents given as they are, whatever is asked : what was asked is kept, to be looked at.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
final class LegalPersonsModel extends Documents
{
    /**
     * Creates the model.
     */
    public function __construct( string $collection )
    {
        $this->collection = $collection ;

        $this->initializeDeleteSignals() ; // the bonds listen to them
    }

    /**
     * The options of each count, the first one first.
     *
     * @var list<array<array-key, mixed>>
     */
    public array $counted = [] ;

    /**
     * What the next counts find ; zero once there is none left.
     *
     * @var list<int>
     */
    public array $counts = [] ;

    /**
     * The options of each list, the first one first.
     *
     * @var list<array<array-key, mixed>>
     */
    public array $listed = [] ;

    /**
     * What a list finds.
     *
     * @var list<object>
     */
    public array $rows = [] ;

    /**
     * @param array<array-key, mixed> $init
     */
    public function count( array $init = [] ) :int
    {
        $this->counted[] = $init ;

        return array_shift( $this->counts ) ?? 0 ;
    }

    /**
     * @param array<array-key, mixed> $init
     */
    public function get( array $init = [] ) :?object
    {
        return array_find( $this->rows , static fn( object $row ) :bool => $row->_key === $init[ Arango::VALUE ] ) ;
    }

    /**
     * @param array<array-key, mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $this->listed[] = $init ;

        return $this->rows ;
    }
}
