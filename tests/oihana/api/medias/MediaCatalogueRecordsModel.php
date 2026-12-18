<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaCatalogues ;
use oihana\models\interfaces\ListModel ;

/**
 * The records of the media, as {@see MediaCatalogues::usage()} reads them : a count and bytes by catalogue.
 */
final class MediaCatalogueRecordsModel implements ListModel
{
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
     * Returns a row by catalogue : its key, its count and its bytes.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $rows = [] ;

        foreach ( $this->counts as $key => $count )
        {
            $rows[] = (object)
            [
                MediaProp::CATALOGUE   => $key ,
                MediaCatalogues::COUNT => $count ,
                MediaCatalogues::BYTES => $this->bytes[ $key ] ?? 0 ,
            ] ;
        }

        return $rows ;
    }
}
