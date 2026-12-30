<?php

namespace tests\oihana\api\legal ;

use RuntimeException ;

use oihana\arango\enums\Arango ;
use oihana\medias\enums\MediaRelation ;
use oihana\medias\MediaHeldReader ;
use oihana\models\interfaces\ListModel ;

use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaRecordsModel ;

/**
 * The model that reads the icon of the texts, in memory : it follows the links, and gives a media of a catalogue that is bound
 * only, as the relation does.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
final class LegalIconsModel implements ListModel
{
    /**
     * Creates the model.
     *
     * @param MediaLinksModel   $links      The links between the texts and the media.
     * @param MediaRecordsModel $medias     The media.
     * @param string            $collection The collection of the texts.
     */
    public function __construct
    (
        private readonly MediaLinksModel   $links ,
        private readonly MediaRecordsModel $medias ,
        private readonly string            $collection = 'legal_documents'
    )
    {
    }

    /**
     * How many times it was read.
     */
    public int $calls = 0 ;

    /**
     * Whether the base does not answer.
     */
    public bool $down = false ;

    /**
     * Lists the texts whose key is asked, each with its icon.
     *
     * @param array<array-key, mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $this->calls++ ;

        if( $this->down )
        {
            throw new RuntimeException( 'the base does not answer' ) ;
        }

        $texts = [] ;

        foreach( $init[ Arango::BINDS ][ MediaHeldReader::BIND_KEYS ] as $name )
        {
            $link  = $this->links->order( $this->collection . '/' . $name , 'icon' )[ 0 ] ?? null ;
            $media = array_find( $this->medias->records , static fn( array $media ) :bool => $link === '0:medias/' . $media[ '_key' ] ) ;
            $read  = in_array( $media[ 'catalogue' ] ?? null , $init[ Arango::BINDS ][ MediaRelation::BIND ] , true ) ;

            $texts[] = (object) [ '_key' => $name , 'icon' => $read ? $media : null ] ;
        }

        return $texts ;
    }
}
