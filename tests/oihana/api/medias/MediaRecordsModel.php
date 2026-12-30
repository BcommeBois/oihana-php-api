<?php

namespace tests\oihana\api\medias ;

use RuntimeException ;

use oihana\api\help\HelpMedias ;
use oihana\arango\db\enums\Clause ;
use oihana\arango\enums\Arango ;
use oihana\medias\embeds\MediaEmbedRecorder ;
use oihana\medias\enums\MediaProp ;
use oihana\medias\enums\MediaSource ;
use oihana\medias\MediaCatalogueDestroyer ;
use oihana\medias\MediaCompanion ;
use oihana\medias\MediaFolders ;
use oihana\medias\MediaImporter ;
use oihana\medias\MediaPortraits ;
use oihana\medias\MediaPurger ;
use oihana\medias\MediaRecorder ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateManyModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaObject ;

use function oihana\medias\helpers\mediaTrashCondition ;

/**
 * The model of the records, in memory : it keeps what it is given, finds a record by its catalogue and its hash the
 * way the way in asks for it, sums the sizes of a catalogue, and the expired records and the holders of a file the way the way out asks for them.
 */
final class MediaRecordsModel implements CountModel , DeleteModel , GetModel , InsertModel , ListModel , UpdateManyModel , UpdateModel
{
    use HoldsFiles     ,
        ReadsDocuments ;

    /**
     * The class of the documents, as `AQL::SCHEMA` gives it to a model ; null : plain objects.
     *
     * @var class-string|null
     */
    public ?string $schema = MediaObject::class ;

    /**
     * The condition that keeps the records of the closed folders.
     */
    private const string CLOSED = 'doc.closedIn != null' ;

    /**
     * The condition of the weight of the closed folders.
     */
    private const string ENCLOSED = 'doc.closedIn > null' ;

    /**
     * The condition that leaves the closed folders aside.
     */
    private const string OPEN = 'doc.closedIn == null' ;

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
     * The options of every `updateMany()` asked.
     *
     * @var list<array<mixed>>
     */
    public array $manies = [] ;

    /**
     * The records written.
     *
     * @var list<array<string, mixed>>
     */
    public array $records = [] ;

    /**
     * Counts the records of a storage that hold a hash — or, when a folder is bound, the records of the folder out of
     * the trash.
     *
     * @param array<mixed> $init
     */
    public function count( array $init = [] ) :int
    {
        $binds = (array) ( $init[ Arango::BINDS ] ?? [] ) ;

        if ( array_key_exists( MediaCatalogueDestroyer::BIND_CATALOGUE , $binds ) )
        {
            return count( $this->ofCatalogue( $init ) ) ;
        }

        if ( array_key_exists( MediaFolders::BIND_CLOSED_IN , $binds ) )
        {
            return count
            (
                array_filter
                (
                    $this->records ,
                    fn( array $record ) :bool => ( $record[ MediaProp::CLOSED_IN ] ?? null ) === $binds[ MediaFolders::BIND_CLOSED_IN ]
                                               && ( $record[ MediaProp::TRASHED ] ?? null ) !== null
                )
            ) ;
        }

        if ( array_key_exists( MediaFolders::BIND_PARENT , $binds ) )
        {
            return count
            (
                array_filter
                (
                    $this->records ,
                    fn( array $record ) :bool => ( $record[ Schema::IS_PART_OF ] ?? null ) === $binds[ MediaFolders::BIND_PARENT ]
                                               && ( $record[ MediaProp::TRASHED ] ?? null ) === null
                )
            ) ;
        }

        return count
        (
            array_filter
            (
                $this->records ,
                static fn( array $record ) :bool => self::holds( $record , $binds[ MediaPurger::BIND_STORAGE ] ?? null , $binds[ MediaPurger::BIND_SHA256 ] ?? null )
            )
        ) ;
    }

    /**
     * The sum of the sizes of the records of a catalogue, its trash included — what the way in asks before a file
     * enters.
     */
    public function bytes( mixed $catalogue ) :int
    {
        $bytes = 0 ;

        foreach ( $this->records as $record )
        {
            if ( ( $record[ MediaProp::CATALOGUE ] ?? null ) === $catalogue && is_int( $record[ Schema::CONTENT_SIZE ] ?? null ) )
            {
                $bytes += $record[ Schema::CONTENT_SIZE ] ;
            }
        }

        return $bytes ;
    }

    /**
     * Removes the record of a key.
     *
     * @param array<mixed> $init
     */
    public function delete( array $init = [] ) :?object
    {
        $values = $init[ Arango::VALUE ] ?? null ;

        if ( is_array( $values ) )
        {
            $this->records = array_values( array_filter( $this->records , fn( array $record ) :bool => !in_array( $record[ Schema::_KEY ] , $values , true ) ) ) ;
            return null ;
        }

        foreach ( $this->records as $index => $record )
        {
            if ( $record[ Schema::_KEY ] === ( $init[ Arango::VALUE ] ?? null ) )
            {
                array_splice( $this->records , $index , 1 ) ;
                return $this->document( $record ) ;
            }
        }

        return null ;
    }

    /**
     * Returns the record of a key, or null.
     *
     * @return array<string, mixed>|null
     */
    public function find( string $key ) :?array
    {
        return array_find( $this->records , fn( array $record ) :bool => $record[ Schema::_KEY ] === $key ) ;
    }

    /**
     * Whether the record of a key is there.
     *
     * @param array<mixed> $init
     */
    public function exist( array $init = [] ) :bool
    {
        return $this->get( $init ) !== null ;
    }

    /**
     * Returns the record of a key.
     *
     * @param array<mixed> $init
     */
    public function get( array $init = [] ) :?object
    {
        $key    = $init[ Arango::VALUE ] ?? null ;
        $record = is_string( $key ) ? $this->find( $key ) : null ;

        return $record === null ? null : $this->document( $record ) ;
    }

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

        return $this->document( $record ) ;
    }

    /**
     * Finds the record of a catalogue that holds a hash, or a media of another site — out of the trash when the list asks
     * for it.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $this->lists[] = $init ;

        $binds = (array) ( $init[ Arango::BINDS ] ?? [] ) ;

        if ( array_key_exists( Arango::COLLECT , $init ) && array_key_exists( MediaRecorder::BIND_CATALOGUE , $binds ) )
        {
            return [ (object) [ MediaRecorder::BYTES => $this->bytes( $binds[ MediaRecorder::BIND_CATALOGUE ] ) ] ] ;
        }

        if ( array_key_exists( MediaCatalogueDestroyer::BIND_CATALOGUE , $binds ) )
        {
            return array_map( fn( array $record ) :object => $this->document( $record ) , $this->ofCatalogue( $init ) ) ;
        }

        $keys = $binds[ MediaPortraits::BIND_KEYS ] ?? $binds[ HelpMedias::BIND_KEYS ] ?? null ;

        if ( $keys !== null )
        {
            $trash = !in_array( mediaTrashCondition() , (array) ( $init[ Arango::CONDITIONS ] ?? [] ) , true ) ;
            $found = array_filter
            (
                $this->records ,
                static fn( array $record ) :bool => in_array( $record[ Schema::_KEY ] , (array) $keys , true )
                                                 && ( $trash || ( $record[ MediaProp::TRASHED ] ?? null ) === null )
            ) ;

            return array_values( array_map( fn( array $record ) :object => $this->document( array_intersect_key( $record , (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ) ) , $found ) ) ;
        }

        if ( array_key_exists( MediaImporter::BIND_CATALOGUE , $binds ) )
        {
            return $this->open( $binds[ MediaImporter::BIND_CATALOGUE ] , $init ) ;
        }

        if ( array_key_exists( Arango::COLLECT , $init ) && in_array( self::ENCLOSED , (array) ( $init[ Arango::CONDITIONS ] ?? [] ) , true ) )
        {
            return $this->weights() ;
        }

        if ( array_key_exists( MediaFolders::BIND_CLOSED_IN , $binds ) )
        {
            return array_values( array_map
            (
                fn( array $record ) :object => $this->document( $record ) ,
                array_filter
                (
                    $this->records ,
                    static fn( array $record ) :bool => ( $record[ MediaProp::CLOSED_IN ] ?? null ) === $binds[ MediaFolders::BIND_CLOSED_IN ]
                                                     && ( $record[ MediaProp::TRASHED ] ?? null ) === null
                )
            )) ;
        }

        if ( array_key_exists( MediaFolders::BIND_FOLDER , $binds ) )
        {
            return array_map( $this->document( ... ) , self::heldBy( $this->records , $init ) ) ;
        }

        if ( in_array( self::CLOSED , (array) ( $init[ Arango::CONDITIONS ] ?? [] ) , true ) )
        {
            return array_map
            (
                fn( array $record ) :object => $this->document( $record ) ,
                array_values( array_filter( $this->records , static fn( array $record ) :bool => ( $record[ MediaProp::CLOSED_IN ] ?? null ) !== null ) )
            ) ;
        }

        if ( array_key_exists( MediaPurger::BIND_NOW , $binds ) )
        {
            return $this->dated( $binds[ MediaPurger::BIND_NOW ] , (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ) ;
        }

        if ( array_key_exists( MediaPurger::BIND_CUTOFF , $binds ) )
        {
            return $this->expired( $binds , (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ) ;
        }

        $outOfTrash = in_array( mediaTrashCondition() , (array) ( $init[ Arango::CONDITIONS ] ?? [] ) , true ) ;

        $found = [] ;
        $limit = $init[ Arango::LIMIT ] ?? null ;

        $embedded  = array_key_exists( MediaEmbedRecorder::BIND_IDENTIFIER , $binds ) ;
        $catalogue = $binds[ $embedded ? MediaEmbedRecorder::BIND_CATALOGUE : MediaRecorder::BIND_CATALOGUE ] ?? null ;
        $closedIn  = $binds[ $embedded ? MediaEmbedRecorder::BIND_CLOSED_IN : MediaRecorder::BIND_CLOSED_IN ] ?? null ;

        foreach ( $this->records as $record )
        {
            $same = $embedded
                  ? ( $record[ MediaProp::SOURCE ] ?? null ) === [ MediaSource::NAME => $binds[ MediaEmbedRecorder::BIND_SITE ] ?? null , MediaSource::IDENTIFIER => $binds[ MediaEmbedRecorder::BIND_IDENTIFIER ] ]
                  : array_key_exists( Schema::SHA256 , $record ) && $record[ Schema::SHA256 ] === ( $binds[ MediaRecorder::BIND_SHA256 ] ?? null ) ;

            if
            (
                $record[ MediaProp::CATALOGUE ] === $catalogue
                && $same
                && ( $record[ MediaProp::CLOSED_IN ] ?? null ) === $closedIn
                && !( $outOfTrash && ( $record[ MediaProp::TRASHED ] ?? null ) !== null )
            )
            {
                $found[] = $this->document( $record ) ;
            }
        }

        return is_int( $limit ) ? array_slice( $found , 0 , $limit ) : $found ;
    }

    /**
     * Changes the properties of the record of a key.
     *
     * @param array<mixed> $init
     */
    public function update( array $init = [] ) :mixed
    {
        foreach ( $this->records as $index => $record )
        {
            if ( $record[ Schema::_KEY ] === ( $init[ Arango::VALUE ] ?? null ) )
            {
                $doc    = $init[ Arango::DOC ] ?? [] ;
                $former = $record ;

                foreach ( is_string( $doc ) ? self::written( $record , $doc , (array) ( $init[ Arango::BINDS ] ?? [] ) ) : (array) $doc as $name => $value )
                {
                    $record[ (string) $name ] = $value ;
                }

                $this->records[ $index ] = $record ;

                return $this->document( ( $init[ Arango::RETURN ] ?? null ) === Clause::OLD ? $former : $record ) ;
            }
        }

        return null ;
    }

    /**
     * The changes an expression writes in a record, as the base computes them : the files kept with a media, one of them
     * replaced or taken away, and the storage they are in. Any other expression is refused.
     *
     * @param array<string, mixed> $record The record.
     * @param string               $doc    The expression.
     * @param array<mixed>         $binds  Its bind variables.
     *
     * @return array<string, mixed>
     */
    private static function written( array $record , string $doc , array $binds ) :array
    {
        $pattern = '/^\{companions:(PUSH\()?doc\.companions\[\* FILTER CURRENT\.role != @(\w+)(?: \|\| CURRENT\.inLanguage != @(\w+))?\](?(1),@(\w+)\))(?:,storage:(null|@\w+))?\}$/' ;

        if ( preg_match( $pattern , $doc , $read , PREG_UNMATCHED_AS_NULL ) !== 1 )
        {
            throw new RuntimeException( 'expression not known : ' . $doc ) ;
        }

        [ , , $role , $language , $companion , $storage ] = $read ;

        $companions = array_values( array_filter
        (
            (array) ( $record[ MediaProp::COMPANIONS ] ?? [] ) ,
            static fn( mixed $entry ) :bool => ( ( (array) $entry )[ MediaCompanion::ROLE ] ?? null ) !== $binds[ $role ]
                || ( $language !== null && ( ( (array) $entry )[ Schema::IN_LANGUAGE ] ?? null ) !== $binds[ $language ] )
        ) ) ;

        if ( $companion !== null )
        {
            $companions[] = $binds[ $companion ] ;
        }

        return
        [
            MediaProp::COMPANIONS => $companions ,
            ...( $storage === null ? [] : [ MediaProp::STORAGE => $storage === 'null' ? null : $binds[ substr( $storage , 1 ) ] ] ) ,
        ] ;
    }

    /**
     * The records of a catalogue, out of the trash and of the closed folders when the conditions say so, with the fields asked.
     *
     * @param mixed        $catalogue
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    private function open( mixed $catalogue , array $init ) :array
    {
        $conditions = (array) ( $init[ Arango::CONDITIONS ] ?? [] ) ;
        $inTrash    = !in_array( mediaTrashCondition() , $conditions , true ) ;
        $inClosed   = !in_array( self::OPEN , $conditions , true ) ;
        $found      = [] ;

        foreach ( $this->records as $record )
        {
            if
            (
                ( $record[ MediaProp::CATALOGUE ] ?? null ) === $catalogue
                && ( $inTrash  || ( $record[ MediaProp::TRASHED   ] ?? null ) === null )
                && ( $inClosed || ( $record[ MediaProp::CLOSED_IN ] ?? null ) === null )
            )
            {
                $found[] = $this->document( array_intersect_key( $record , (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ) ) ;
            }
        }

        return $found ;
    }

    /**
     * The records of the trash whose day of purge, written, is past, with the fields asked.
     *
     * @param mixed        $now
     * @param array<mixed> $fields
     *
     * @return list<object>
     */
    private function dated( mixed $now , array $fields ) :array
    {
        $expired = [] ;

        foreach ( $this->records as $record )
        {
            $purgeDate = $record[ MediaProp::PURGE_DATE ] ?? null ;

            if ( is_string( $record[ MediaProp::TRASHED ] ?? null ) && is_string( $purgeDate ) && is_string( $now ) && $purgeDate <= $now )
            {
                $expired[] = $this->document( array_intersect_key( $record , $fields ) ) ;
            }
        }

        return $expired ;
    }

    /**
     * The records of a catalogue thrown away at the cut-off date or before, without a day of purge written, with the
     * fields asked.
     *
     * @param array<mixed> $binds
     * @param array<mixed> $fields
     *
     * @return list<object>
     */
    private function expired( array $binds , array $fields ) :array
    {
        $expired = [] ;
        $cutoff  = $binds[ MediaPurger::BIND_CUTOFF ] ?? null ;

        foreach ( $this->records as $record )
        {
            $trashed = $record[ MediaProp::TRASHED ] ?? null ;

            if
            (
                $record[ MediaProp::CATALOGUE ] === ( $binds[ MediaPurger::BIND_CATALOGUE ] ?? null )
                && is_string( $trashed )
                && ( $record[ MediaProp::PURGE_DATE ] ?? null ) === null
                && is_string( $cutoff )
                && $trashed <= $cutoff
            )
            {
                $expired[] = $this->document( array_intersect_key( $record , $fields ) ) ;
            }
        }

        return $expired ;
    }

    /**
     * The records — or the folders — of the catalogue the way out of the catalogues binds, out of the trash when it
     * asks for it.
     *
     * @param array<mixed> $init
     *
     * @return list<array<string, mixed>>
     */
    private function ofCatalogue( array $init ) :array
    {
        $binds      = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $outOfTrash = in_array( mediaTrashCondition() , (array) ( $init[ Arango::CONDITIONS ] ?? [] ) , true ) ;

        return array_values( array_filter
        (
            $this->records ,
            fn( array $record ) :bool => ( $record[ MediaProp::CATALOGUE ] ?? null ) === $binds[ MediaCatalogueDestroyer::BIND_CATALOGUE ]
                                       && !( $outOfTrash && ( $record[ MediaProp::TRASHED ] ?? null ) !== null )
        )) ;
    }

    /**
     * The weight of each closed folder, as the query collects it.
     *
     * @return list<object>
     */
    private function weights() :array
    {
        $weights = [] ;

        foreach ( $this->records as $record )
        {
            $key = $record[ MediaProp::CLOSED_IN ] ?? null ;

            if ( !is_string( $key ) )
            {
                continue ;
            }

            $kept = ( $record[ MediaProp::TRASHED ] ?? null ) === null ;
            $size = $record[ Schema::CONTENT_SIZE ] ?? 0 ;

            $weights[ $key ] ??= [ 'closedIn' => $key , 'bytes' => 0 , 'medias' => 0 , 'trash' => 0 ] ;

            $weights[ $key ][ 'bytes'  ] += $kept && is_int( $size ) ? $size : 0 ;
            $weights[ $key ][ 'medias' ] += $kept ? 1 : 0 ;
            $weights[ $key ][ 'trash'  ] += $kept ? 0 : 1 ;
        }

        return array_values( array_map( static fn( array $weight ) :object => (object) $weight , $weights ) ) ;
    }

    /**
     * Returns what a folder holds at any depth, by its path, the way {@see MediaFolders::carry()} asks for it.
     *
     * @param list<array<string, mixed>> $documents The documents.
     * @param array<mixed>               $init      The options of the list.
     *
     * @return list<array<string, mixed>>
     */
    public static function heldBy( array $documents , array $init ) :array
    {
        $binds  = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $folder = $binds[ MediaFolders::BIND_FOLDER ] ?? null ;

        return array_values
        (
            array_filter( $documents , static fn( array $document ) :bool => $folder === null || in_array( $folder , (array) ( $document[ MediaProp::ANCESTORS ] ?? [] ) , true ) )
        ) ;
    }

    /**
     * Changes several records, each by its key.
     *
     * @param array<mixed> $init
     */
    public function updateMany( array $init = [] ) :array
    {
        $this->manies[] = $init ;
        $this->records  = self::updatedMany( $this->records , $init ) ;

        return [] ;
    }

    /**
     * Returns the documents with the changes of an `updateMany()` merged, each by its key — the key of the change in
     * `Arango::DOCUMENTS`, as the model of the base reads it ; a key no document holds fails, as the base does.
     *
     * @param list<array<string, mixed>> $documents The documents.
     * @param array<mixed>               $init      The options : `Arango::DOCUMENTS`, the changes by key.
     *
     * @return list<array<string, mixed>>
     */
    public static function updatedMany( array $documents , array $init ) :array
    {
        foreach ( (array) ( $init[ Arango::DOCUMENTS ] ?? [] ) as $key => $change )
        {
            $found = false ;

            foreach ( $documents as $index => $document )
            {
                if ( $document[ Schema::_KEY ] === (string) $key )
                {
                    foreach ( (array) $change as $name => $value )
                    {
                        $document[ (string) $name ] = $value ;
                    }

                    $documents[ $index ] = $document ;
                    $found               = true ;
                }
            }

            if ( !$found )
            {
                throw new RuntimeException( 'document not found : ' . $key ) ;
            }
        }

        return $documents ;
    }
}
