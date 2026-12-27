<?php

namespace tests\oihana\api\medias ;

use RuntimeException ;

use oihana\api\medias\MediaHeldReader ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\ListModel ;

/**
 * The model of records in memory, each with its icon : it gives those whose key is asked, and the icon of a catalogue that is
 * bound only, as the relation does.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
final class MediaHeldModel implements ListModel
{
    /**
     * Creates the model.
     *
     * @param array<array-key, array<string, mixed>|null> $icons The icon of each record, by its key.
     */
    public function __construct( public array $icons = [] )
    {
    }

    /**
     * What the model was asked, in order.
     *
     * @var list<array<mixed>>
     */
    public array $calls = [] ;

    /**
     * Whether the base answers.
     */
    public bool $down = false ;

    /**
     * Lists the records whose key is among those of the bind.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $this->calls[] = $init ;

        if ( $this->down )
        {
            throw new RuntimeException( 'the base does not answer to lea@example.com' ) ;
        }

        $binds      = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $keys       = (array) ( $binds[ MediaHeldReader::BIND_KEYS ] ?? [] ) ;
        $catalogues = (array) ( $binds[ MediaRelation::BIND        ] ?? [] ) ;
        $records    = [] ;

        foreach ( $this->icons as $key => $icon )
        {
            if ( in_array( (string) $key , $keys , true ) )
            {
                $records[] = (object) [ '_key' => (string) $key , 'icon' => in_array( $icon[ 'catalogue' ] ?? null , $catalogues , true ) ? $icon : null ] ;
            }
        }

        return $records ;
    }
}
