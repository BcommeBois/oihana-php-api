<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaExporter ;
use oihana\api\medias\MediaResourceIdentifiers ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

/**
 * A model in memory that reads its documents the way the export asks for them : those of a catalogue, those a folder holds,
 * those of several keys — each condition with its bind —, with the fields asked only.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
final class MediaExporterModel implements ListModel
{
    use ReadsDocuments ;

    /**
     * Creates the model.
     *
     * @param list<array<string, mixed>> $documents The documents.
     * @param class-string|null          $schema    The class of the documents ; null : plain objects.
     */
    public function __construct( public array $documents = [] , public ?string $schema = null )
    {
    }

    /**
     * How many times the documents were read.
     */
    public int $reads = 0 ;

    /**
     * What each condition keeps, with the bind it names.
     */
    private const array CONDITIONS =
    [
        'doc.catalogue == @' . MediaExporter::BIND_CATALOGUE          => MediaExporter::BIND_CATALOGUE ,
        '@' . MediaExporter::BIND_FOLDER . ' IN doc.ancestors'        => MediaExporter::BIND_FOLDER ,
        'doc._key IN @' . MediaResourceIdentifiers::BIND_KEYS         => MediaResourceIdentifiers::BIND_KEYS ,
        'doc.number == @' . MediaResourceIdentifiers::BIND_IDENTIFIER => MediaResourceIdentifiers::BIND_IDENTIFIER ,
    ] ;

    /**
     * Returns the documents the conditions keep.
     *
     * @param array<mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $this->reads++ ;

        $binds     = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $fields    = (array) ( $init[ Arango::QUERY_FIELDS ] ?? [] ) ;
        $documents = $this->documents ;

        foreach ( (array) ( $init[ Arango::CONDITIONS ] ?? [] ) as $condition )
        {
            $bind  = is_string( $condition ) ? ( self::CONDITIONS[ $condition ] ?? null ) : null ;
            $value = $bind === null ? null : ( $binds[ $bind ] ?? null ) ;

            $documents = array_filter
            (
                $documents ,
                static fn( array $document ) :bool => match ( $bind )
                {
                    MediaExporter::BIND_CATALOGUE             => ( $document[ MediaProp::CATALOGUE ] ?? null ) === $value ,
                    MediaExporter::BIND_FOLDER                => in_array( $value , (array) ( $document[ MediaProp::ANCESTORS ] ?? [] ) , true ) ,
                    MediaResourceIdentifiers::BIND_IDENTIFIER => ( $document[ 'number' ] ?? null ) === $value ,
                    MediaResourceIdentifiers::BIND_KEYS       => in_array( $document[ Schema::_KEY ] ?? null , (array) $value , true ) ,
                    default                                   => false ,
                }
            ) ;
        }

        $limit = $init[ Arango::LIMIT ] ?? null ;

        return array_values( array_map( fn( array $document ) :object => $this->document( array_intersect_key( $document , $fields ) ) , array_slice( $documents , 0 , is_int( $limit ) ? $limit : null ) ) ) ;
    }
}
