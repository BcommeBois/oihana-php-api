<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaPropertyDoctor ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\CountModel ;

/**
 * The model of a resource in memory, that only counts : its documents, less those the diagnosis of the properties leaves out.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
final class MediaCountedModel implements CountModel
{
    /**
     * Creates the model.
     *
     * @param list<string> $ids The ids of the documents.
     */
    public function __construct( public array $ids = [] )
    {
    }

    /**
     * How many times the documents were counted.
     */
    public int $counts = 0 ;

    /**
     * Counts the documents whose id is not among those of the bind, as the condition asks.
     *
     * @param array<mixed> $init
     */
    public function count( array $init = [] ) :int
    {
        $this->counts++ ;

        $asked = ( $init[ Arango::CONDITIONS ] ?? null ) === [ 'doc._id NOT IN @' . MediaPropertyDoctor::BIND_HOLDERS ] ;
        $left  = ( (array) ( $init[ Arango::BINDS ] ?? [] ) )[ MediaPropertyDoctor::BIND_HOLDERS ] ?? null ;

        return $asked && is_array( $left ) ? count( array_diff( $this->ids , $left ) ) : -1 ;
    }
}
