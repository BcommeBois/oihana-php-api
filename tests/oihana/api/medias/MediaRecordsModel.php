<?php

namespace tests\oihana\api\medias ;

use RuntimeException ;

use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

/**
 * The model of the records, in memory : it keeps what it is given, and finds a record by its catalogue and its hash
 * the way the way in asks for it.
 */
final class MediaRecordsModel implements InsertModel , ListModel
{
    /**
     * Whether the next insert fails, as a database that is down.
     */
    public bool $fails = false ;

    /**
     * The options of every list asked.
     *
     * @var list<array<mixed>>
     */
    public array $lists = [] ;

    /**
     * The records written.
     *
     * @var list<array<string, mixed>>
     */
    public array $records = [] ;

    /**
     * Writes a record, with a key.
     *
     * @param array<mixed> $init
     *
     * @throws RuntimeException When the model is set to fail.
     */
    public function insert( array $init = [] ) :mixed
    {
        if ( $this->fails )
        {
            throw new RuntimeException( 'The database is down.' ) ;
        }

        $record = [] ;

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $record[ (string) $name ] = $value ;
        }

        $record[ Schema::_KEY ] = (string) ( count( $this->records ) + 1 ) ;

        $this->records[] = $record ;

        return (object) $record ;
    }

    /**
     * Finds the record of a catalogue that holds a hash.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $this->lists[] = $init ;

        $binds = (array) ( $init[ Arango::BINDS ] ?? [] ) ;

        foreach ( $this->records as $record )
        {
            if
            (
                $record[ MediaProp::CATALOGUE ] === ( $binds[ MediaRecorder::BIND_CATALOGUE ] ?? null )
                && $record[ Schema::SHA256 ] === ( $binds[ MediaRecorder::BIND_SHA256 ] ?? null )
            )
            {
                return [ (object) $record ] ;
            }
        }

        return [] ;
    }
}
