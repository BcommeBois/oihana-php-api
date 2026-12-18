<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaHistory ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

/**
 * A journal of the media library in memory : it keeps the lines inserted, and gives the last one of a kind, as the
 * collection sorted on `startTime` would.
 */
final class MediaHistoryModel implements InsertModel , ListModel
{
    /**
     * Whether every call fails.
     */
    public bool $broken = false ;

    /**
     * The calls of `list()`.
     *
     * @var list<array<string, mixed>>
     */
    public array $calls = [] ;

    /**
     * The lines inserted, in their order.
     *
     * @var list<array<string, mixed>>
     */
    public array $lines = [] ;

    public function insert( array $init = [] ) :mixed
    {
        if ( $this->broken )
        {
            throw new \RuntimeException( 'The journal is down.' ) ;
        }

        $line = $init[ Arango::DOC ] ?? [] ;

        $this->lines[] = $line ;

        return $line ;
    }

    public function list( array $init = [] ) :array
    {
        if ( $this->broken )
        {
            throw new \RuntimeException( 'The journal is down.' ) ;
        }

        $this->calls[] = $init ;

        $binds = $init[ Arango::BINDS ] ?? [] ;
        $found = null ;

        foreach ( $this->lines as $line )
        {
            if
            (
                ( $line[ Schema::OBJECT ][ Schema::ID ] ?? null ) === ( $binds[ MediaHistory::BIND_KEY ] ?? null )
                && ( $line[ Schema::ADDITIONAL_TYPE ] ?? null ) === ( $binds[ MediaHistory::BIND_KIND ] ?? null )
                && ( $line[ Schema::OBJECT ][ Schema::AT_TYPE ] ?? null ) === ( $binds[ MediaHistory::BIND_SUBJECT ] ?? null )
                && ( $found === null || $line[ Schema::START_TIME ] >= $found[ Schema::START_TIME ] )
            )
            {
                $found = $line ;
            }
        }

        return $found === null ? [] : [ json_decode( (string) json_encode( $found ) ) ] ;
    }
}
