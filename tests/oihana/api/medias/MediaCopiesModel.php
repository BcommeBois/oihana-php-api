<?php

namespace tests\oihana\api\medias ;

use Generator ;

use oihana\api\medias\MediaCopier ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\StreamModel ;

/**
 * The model of the records, in memory, as the copies read it : the records of the nature bound, one at a time, with
 * the fields asked only.
 */
final class MediaCopiesModel implements StreamModel
{
    /**
     * The records.
     *
     * @var list<array<string, mixed>>
     */
    public array $records = [] ;

    /**
     * The options of every stream asked.
     *
     * @var list<array<mixed>>
     */
    public array $streams = [] ;

    /**
     * @param array<mixed> $init
     */
    public function stream( array $init = [] ) :Generator
    {
        $this->streams[] = $init ;

        $binds  = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $fields = array_filter( array_keys( (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ) , is_string( ... ) ) ;

        foreach ( $this->records as $record )
        {
            if ( ( $record[ MediaProp::NATURE ] ?? null ) !== ( $binds[ MediaCopier::BIND_NATURE ] ?? null ) )
            {
                continue ;
            }

            yield (object) array_intersect_key( $record , array_flip( $fields ) ) ;
        }
    }
}
