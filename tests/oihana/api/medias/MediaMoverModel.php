<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\embeds\MediaEmbedRecorder ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaSource ;
use oihana\api\medias\MediaMover ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

/**
 * The model of the records, in memory, as a move reads them : a record by its key out of the trash, a duplicate of a
 * catalogue, the bytes of a catalogue ; and the changes it writes. Given the records of a controller, it reads and
 * writes them instead of its own.
 */
final class MediaMoverModel implements ListModel , UpdateModel
{
    /**
     * Creates the model.
     *
     * @param MediaRecordsModel|null $shared The records of a controller, read and written instead of its own.
     */
    public function __construct( private readonly ?MediaRecordsModel $shared = null )
    {
    }

    /**
     * The records, by key.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $records = [] ;

    /**
     * The changes written, in order.
     *
     * @var list<array<mixed>>
     */
    public array $updates = [] ;

    /**
     * Reads what a move asks for : a record holds only the fields asked, as a model gives it.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $binds     = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $catalogue = $binds[ MediaMover::BIND_CATALOGUE ] ?? null ;

        if ( array_key_exists( Arango::COLLECT , $init ) )
        {
            $bytes = 0 ;

            foreach ( $this->rows() as $record )
            {
                $bytes += ( $record[ MediaProp::CATALOGUE ] ?? null ) === $catalogue ? (int) ( $record[ Schema::CONTENT_SIZE ] ?? 0 ) : 0 ;
            }

            return [ (object) [ MediaMover::BYTES => $bytes ] ] ;
        }

        $embedded = array_key_exists( MediaEmbedRecorder::BIND_IDENTIFIER , $binds ) ;

        if ( !$embedded && !array_key_exists( MediaMover::BIND_KEY , $binds ) && !array_key_exists( MediaMover::BIND_SHA256 , $binds ) )
        {
            $found = [] ;

            foreach ( $this->rows() as $key => $record )
            {
                if ( ( $record[ MediaProp::TRASHED ] ?? null ) === null && ( $record[ MediaProp::CATALOGUE ] ?? null ) === $catalogue )
                {
                    $found[] = (object) [ Schema::_KEY => (string) $key , ...$record ] ;
                }
            }

            return $found ;
        }

        foreach ( $this->rows() as $key => $record )
        {
            if ( ( $record[ MediaProp::TRASHED ] ?? null ) !== null )
            {
                continue ;
            }

            $source = [ MediaSource::NAME => $binds[ MediaEmbedRecorder::BIND_SITE ] ?? null , MediaSource::IDENTIFIER => $binds[ MediaEmbedRecorder::BIND_IDENTIFIER ] ?? null ] ;

            $found = match ( true )
            {
                array_key_exists( MediaMover::BIND_KEY , $binds )            => (string) $key === $binds[ MediaMover::BIND_KEY ] ,
                ( $record[ MediaProp::CATALOGUE ] ?? null ) !== $catalogue   => false ,
                $embedded                                                    => ( $record[ MediaProp::SOURCE ] ?? null ) === $source ,
                default                                                      => ( $record[ Schema::SHA256 ] ?? null ) === ( $binds[ MediaMover::BIND_SHA256 ] ?? null ) ,
            } ;

            if ( $found )
            {
                $fields = (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ;
                $record = [ Schema::_KEY => (string) $key , ...$record ] ;

                return [ (object) ( $fields === [] ? $record : array_intersect_key( $record , $fields ) ) ] ;
            }
        }

        return [] ;
    }

    /**
     * Changes the record of a key.
     *
     * @param array<mixed> $init
     */
    public function update( array $init = [] ) :mixed
    {
        $this->updates[] = $init ;

        if ( $this->shared !== null )
        {
            return $this->shared->update( $init ) ;
        }

        $key = (string) ( $init[ Arango::VALUE ] ?? '' ) ;

        $this->records[ $key ] = [ ...( $this->records[ $key ] ?? [] ) , ...(array) ( $init[ Arango::DOC ] ?? [] ) ] ;

        return (object) $this->records[ $key ] ;
    }

    /**
     * The records, by key : those of the controller when they are shared.
     *
     * @return array<string, array<string, mixed>>
     */
    private function rows() :array
    {
        if ( $this->shared === null )
        {
            return $this->records ;
        }

        $rows = [] ;

        foreach ( $this->shared->records as $record )
        {
            $rows[ (string) ( $record[ Schema::_KEY ] ?? '' ) ] = $record ;
        }

        return $rows ;
    }
}
