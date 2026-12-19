<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaCatalogues ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

/**
 * The records of the media, as {@see MediaCatalogues::usage()} reads them — a count and bytes by catalogue —, and as
 * {@see MediaCatalogues::unadmitted()} reads them — a count by catalogue, type and trash.
 */
final class MediaCatalogueRecordsModel implements ListModel
{
    /**
     * The aggregate of the last grouping by catalogue, as {@see MediaCatalogues::usage()} asks it.
     *
     * @var array<mixed>
     */
    public array $aggregate = [] ;

    /**
     * The bytes of the records, by key of catalogue.
     *
     * @var array<string, int>
     */
    public array $bytes = [] ;

    /**
     * The count of the records, by key of catalogue.
     *
     * @var array<string, int>
     */
    public array $counts = [] ;

    /**
     * The count of the records by catalogue, type and trash : each row the catalogue, the type, in the trash, the count.
     *
     * @var list<array{0: string, 1: string, 2: bool, 3: int}>
     */
    public array $formats = [] ;

    /**
     * The count of the records in the trash, by key of catalogue.
     *
     * @var array<string, int>
     */
    public array $trash = [] ;

    /**
     * The bytes of the records in the trash, by key of catalogue.
     *
     * @var array<string, int>
     */
    public array $trashBytes = [] ;

    /**
     * Returns a row by catalogue : its key, its counts and its bytes, out of the trash and in it ; or, when the query groups by type, a row by
     * catalogue, type and trash.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $collect = $init[ Arango::COLLECT ] ?? [] ;
        $assign  = is_array( $collect ) ? ( $collect[ AQL::ASSIGN ] ?? [] ) : [] ;

        if ( is_array( $assign ) && array_key_exists( Schema::ENCODING_FORMAT , $assign ) )
        {
            return array_map
            (
                static fn( array $row ) :object => (object)
                [
                    MediaProp::CATALOGUE    => $row[ 0 ] ,
                    Schema::ENCODING_FORMAT => $row[ 1 ] ,
                    MediaProp::TRASHED      => $row[ 2 ] ,
                    MediaCatalogues::COUNT  => $row[ 3 ] ,
                ] ,
                $this->formats
            ) ;
        }

        $aggregate       = is_array( $collect ) ? ( $collect[ AQL::AGGREGATE ] ?? [] ) : [] ;
        $this->aggregate = is_array( $aggregate ) ? $aggregate : [] ;

        $rows = [] ;

        foreach ( $this->counts as $key => $count )
        {
            $rows[] = (object)
            [
                MediaProp::CATALOGUE         => $key ,
                MediaCatalogues::COUNT       => $count ,
                MediaCatalogues::TRASH       => $this->trash[ $key ] ?? 0 ,
                MediaCatalogues::BYTES       => $this->bytes[ $key ] ?? 0 ,
                MediaCatalogues::TRASH_BYTES => $this->trashBytes[ $key ] ?? 0 ,
            ] ;
        }

        return $rows ;
    }
}
