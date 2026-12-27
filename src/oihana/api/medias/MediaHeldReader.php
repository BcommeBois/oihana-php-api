<?php

namespace oihana\api\medias ;

use Closure ;
use Throwable ;

use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use Psr\Log\LoggerInterface ;

use function oihana\api\mail\helpers\maskEmailsIn ;
use function oihana\api\medias\helpers\mediaReadableCatalogues ;
use function oihana\api\medias\helpers\mediaShortForm ;
use function oihana\api\medias\helpers\mediaThumbnails ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;

/**
 * Gives the records another record holds the media of one of their properties, once that record is read : the icon of each
 * role of a person, and that of each policy of these roles.
 *
 * The model of the record is not touched, and neither is its query : what reads a person to check his rights reads no media.
 * Only what is about to be shown is completed.
 *
 * ```php
 * $reader = new MediaHeldReader( $catalogues , '/medias' , $enforcer , 'https://api.example.org/files' , $logger ) ;
 *
 * $reader->show( $user , [ 'roles' => $roles , 'roles.policies' => $policies ] , 'icon' , 'u42' ) ;
 *
 * // { "roles" : [ { "_key" : "7" , "icon" : { "_key" : "42" , "encodingFormat" : "…" , "contentUrl" : "…" } , "policies" : […] } ] }
 * ```
 *
 * - Each model is read once, whatever the number of records and of places : it holds the property as a relation
 *   ({@see \oihana\api\medias\helpers\mediaPropertyRelation()}), so a media of a catalogue the person does not read, of the
 *   trash or of a closed folder is not given.
 * - A media has its short form ({@see mediaShortForm()}) ; a record without one has `null`.
 * - A reading that fails never keeps a record from being shown : its media are `null`, and the logger tells why.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaHeldReader
{
    /**
     * Creates the reader.
     *
     * @param Catalogues                       $catalogues The register of the catalogues.
     * @param string                           $object     The object the capabilities of the catalogues are given on — the path
     *                                                     of the media library.
     * @param CapabilityEnforcerInterface|null $enforcer   What tells the capabilities of a person ; without it, no media is given.
     * @param string|null                      $publicUrl  The absolute address of the route that reads a file without a token ;
     *                                                     null keeps every address with a token.
     * @param LoggerInterface|null             $logger     The logger of a reading that fails.
     */
    public function __construct
    (
        private Catalogues                   $catalogues ,
        private string                       $object ,
        private ?CapabilityEnforcerInterface $enforcer  = null ,
        private ?string                      $publicUrl = null ,
        private ?LoggerInterface             $logger    = null ,
    )
    {
    }

    /**
     * The bind variable of the keys of the records held.
     */
    public const string BIND_KEYS = 'mediaHeldReaderKeys' ;

    /**
     * Gives the records held at each path the media of a property.
     *
     * @param mixed                    $result   A record, a list of records, or anything else, left as it is (by reference).
     * @param array<string, ListModel> $models   The model of the records held, by the path that leads to them : `roles`,
     *                                           `roles.policies` — through an object or a list of them.
     * @param string                   $property The property that holds one media, in each of these models.
     * @param mixed                    $userId   The identifier of the person who reads, as the request holds it.
     *
     * @return void
     */
    public function show( mixed &$result , array $models , string $property , mixed $userId ) :void
    {
        $keys = [] ;

        foreach ( $models as $path => $model )
        {
            $this->walk( $result , explode( Char::DOT , $path ) , static function( string $key ) use ( &$keys , $model ) :void
            {
                $keys[ spl_object_id( $model ) ][ $key ] = $key ;
            }) ;
        }

        if ( $keys === [] )
        {
            return ;
        }

        $medias = $this->read( $models , $keys , $property , $userId ) ;

        foreach ( $models as $path => $model )
        {
            $found = $medias[ spl_object_id( $model ) ] ?? [] ;

            $this->walk( $result , explode( Char::DOT , $path ) , static function( string $key , array|object &$record ) use ( $found , $property ) :void
            {
                if ( is_object( $record ) )
                {
                    $record->{ $property } = $found[ $key ] ?? null ;
                }
                else
                {
                    $record[ $property ] = $found[ $key ] ?? null ;
                }
            }) ;
        }
    }

    /**
     * Reads the media of the records of each model, in their short form.
     *
     * @param array<string, ListModel>            $models   The models, by path : the same one may be there twice.
     * @param array<int, array<array-key, string>> $keys     The keys of the records, by model.
     * @param string                              $property The property that holds the media.
     * @param mixed                               $userId   The identifier of the person who reads.
     *
     * @return array<int, array<array-key, mixed>> The media by the key of its record, by model. Empty when the reading fails.
     */
    private function read( array $models , array $keys , string $property , mixed $userId ) :array
    {
        try
        {
            $catalogues = mediaReadableCatalogues( $this->catalogues , $this->enforcer , $userId , $this->object ) ;
            $medias     = [] ;

            foreach ( $catalogues === [] ? [] : $models as $model )
            {
                $id = spl_object_id( $model ) ;

                if ( isset( $keys[ $id ] ) && !isset( $medias[ $id ] ) )
                {
                    $medias[ $id ] = $this->mediasOf( $model , array_values( $keys[ $id ] ) , $property , $catalogues ) ;
                }
            }

            return $medias ;
        }
        catch ( Throwable $error )
        {
            $this->logger?->warning( sprintf( 'The "%s" of the records held by another one could not be read : %s' , $property , maskEmailsIn( $error->getMessage() ) ) ) ;

            return [] ;
        }
    }

    /**
     * Reads the media of some records of a model.
     *
     * @param ListModel    $model      The model of the records.
     * @param list<string> $keys       Their keys.
     * @param string       $property   The property that holds the media.
     * @param list<string> $catalogues The catalogues the person reads.
     *
     * @return array<array-key, mixed> The media, in its short form, by the key of its record.
     *
     * @throws BindException
     */
    private function mediasOf( ListModel $model , array $keys , string $property , array $catalogues ) :array
    {
        $binds  = [ MediaRelation::BIND => $catalogues ] ;
        $medias = [] ;

        $records = $model->list
        ([
            Arango::CONDITIONS   => [ in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $keys , $binds , self::BIND_KEYS ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => count( $keys ) ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT , $property => Filter::EDGE ] ,
        ]) ;

        foreach ( $records as $record )
        {
            $key   = is_object( $record ) ? ( $record->{ Schema::_KEY } ?? null ) : null ;
            $media = is_object( $record ) ? ( $record->{ $property    } ?? null ) : null ;

            if ( is_string( $key ) && $media !== null )
            {
                mediaThumbnails( $this->catalogues , $media , $this->publicUrl ) ;
                mediaShortForm( $media ) ;

                $medias[ $key ] = $media ;
            }
        }

        return $medias ;
    }

    /**
     * Follows a path, and gives each record found at its end to a function. A path that leads nowhere gives none, and neither
     * does a record without a key.
     *
     * @param mixed                                          $node  A record, a list of records or, at the end of the path, what is held (by reference).
     * @param list<string>                                   $path  The names left to follow.
     * @param Closure( string , array<mixed>|object& ) :void $visit What receives the key of a record, then the record (by reference).
     *
     * @return void
     */
    private function walk( mixed &$node , array $path , Closure $visit ) :void
    {
        if ( is_array( $node ) && array_is_list( $node ) )
        {
            foreach ( $node as &$record )
            {
                $this->walk( $record , $path , $visit ) ;
            }

            unset( $record ) ;

            return ;
        }

        $name = array_shift( $path ) ;

        if ( $name === null )
        {
            $key = is_object( $node ) ? ( $node->{ Schema::_KEY } ?? null ) : ( is_array( $node ) ? ( $node[ Schema::_KEY ] ?? null ) : null ) ;

            if ( is_string( $key ) && ( is_array( $node ) || is_object( $node ) ) )
            {
                $visit( $key , $node ) ;
            }
        }
        elseif ( is_object( $node ) && isset( $node->{ $name } ) )
        {
            $this->walk( $node->{ $name } , $path , $visit ) ;
        }
        elseif ( is_array( $node ) && isset( $node[ $name ] ) )
        {
            $this->walk( $node[ $name ] , $path , $visit ) ;
        }
    }
}
