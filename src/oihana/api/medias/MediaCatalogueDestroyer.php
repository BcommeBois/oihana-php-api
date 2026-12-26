<?php

namespace oihana\api\medias ;

use DateInvalidTimeZoneException ;
use DateMalformedStringException ;
use InvalidArgumentException ;
use JsonException ;

use oihana\api\medias\enums\MediaCatalogueRefusal ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\exceptions\MediaCatalogueRefusedException ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\api\medias\helpers\mediaDocumentFields ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\api\medias\helpers\mediaTrashFields ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\date\now ;
use function oihana\core\strings\key ;
use function oihana\files\writeFileAtomic ;

/**
 * The way a catalogue of the media library goes : emptied into the trash, then destroyed — never through a route.
 *
 * - {@see trash()} sends every record of a catalogue out of the trash into it, then archives the catalogue : the
 *   records come back with a restore until the purge of the trash takes them ;
 * - {@see destroy()} removes a catalogue that holds no record any longer, the trash included : its folders, its four
 *   capabilities ({@see MediaCatalogueRights::revoke()}), then its document, and the link to its icon ;
 * - {@see destroyNow()} writes the catalogue and every record in a JSON file, purges every record — its links, then its
 *   file when no other record holds it ({@see MediaPurger::purge()}) —, then destroys the catalogue.
 *
 * A system or a protected catalogue is neither emptied nor destroyed while its flag is set, and a catalogue a property
 * of media names is not destroyed. One that holds, out of the trash, a media a property needs is neither emptied nor
 * destroyed ({@see MediaAttacher::assertReleasable()}) ; {@see used()} tells how many of its media the resources use.
 *
 * ```php
 * $destroyer->trash( 'posters' ) ;                     // 128 : what would go to the trash
 * $destroyer->trash( 'posters' , 'cicd' , apply : true ) ;
 * $destroyer->destroy( 'posters' ) ;                   // refused while the trash holds them
 * $destroyer->destroyNow( 'posters' , '/srv/api/backups/medias-catalogue-posters.json' ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaCatalogueDestroyer
{
    /**
     * Creates the way out of the catalogues.
     *
     * @param MediaCatalogues                     $catalogues The catalogues.
     * @param DeleteModel                         $model      The model of the catalogues, which removes a document.
     * @param CountModel&ListModel&UpdateModel    $medias     The model of the records of the media.
     * @param DeleteModel&ListModel               $folders    The model of the folders.
     * @param MediaCatalogueRights                $rights     The rights of the catalogues.
     * @param MediaCatalogueProperties|null       $properties The properties of media : a catalogue one names is not
     *                                                        destroyed ; null leaves them aside.
     * @param MediaPurger|null                    $purger     The purge of a record, for {@see destroyNow()}.
     * @param MediaAttacher|null                  $attacher   The links between the media and the resources ; null checks
     *                                                        none.
     * @param MediaReleaser|null                  $releaser   What lets the icon of a catalogue destroyed go ; null leaves its
     *                                                        link.
     * @param MediaResource|null                  $resource   The type of resource of the catalogues ; null when they have no
     *                                                        icon.
     */
    public function __construct
    (
        private MediaCatalogues                  $catalogues ,
        private DeleteModel                      $model      ,
        private CountModel&ListModel&UpdateModel $medias     ,
        private DeleteModel&ListModel            $folders    ,
        private MediaCatalogueRights             $rights     ,
        private ?MediaCatalogueProperties        $properties = null ,
        private ?MediaPurger                     $purger     = null ,
        private ?MediaAttacher                   $attacher   = null ,
        private ?MediaReleaser                   $releaser   = null ,
        private ?MediaResource                   $resource   = null
    )
    {
    }

    /**
     * The bind variable of the catalogue, when its records or its folders are read.
     */
    public const string BIND_CATALOGUE = 'mediaCatalogueDestroyerCatalogue' ;

    /**
     * The name of the catalogue, in the file of {@see destroyNow()}.
     */
    public const string CATALOGUE = 'catalogue' ;

    /**
     * The name of the file written, in what {@see destroyNow()} returns.
     */
    public const string FILE = 'file' ;

    /**
     * The name of the count of the folders removed, in what {@see destroy()} returns.
     */
    public const string FOLDERS = 'folders' ;

    /**
     * The options of the JSON of the file : indented, slashes and accents as they are, an error thrown.
     */
    public const int JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ;

    /**
     * The name of the records, in the file of {@see destroyNow()} ; of their count in what it returns.
     */
    public const string MEDIA = 'media' ;

    /**
     * The name of the subjects of the permissions removed, in what {@see destroy()} returns.
     */
    public const string PERMISSIONS = 'permissions' ;

    /**
     * Removes a catalogue that holds no record, the trash included : its folders, its capabilities, its document, the link to its
     * icon.
     *
     * @param string $key The key of the catalogue.
     *
     * @return array{folders: int, permissions: list<string>}|null What is removed ; null when no catalogue has the key.
     *
     * @throws MediaCatalogueRefusedException When the catalogue is a system or a protected catalogue, still holds
     *                                        records, or a property of media names it.
     */
    public function destroy( string $key ) :?array
    {
        if ( !$this->allowed( $key ) )
        {
            return null ;
        }

        $count = $this->medias->count( $this->records( $key , trash : true ) ) ;

        if ( $count > 0 )
        {
            throw new MediaCatalogueRefusedException
            (
                MediaCatalogueRefusal::NOT_EMPTY ,
                $key ,
                sprintf( 'The catalogue "%s" still holds %d record(s), the trash included : empty it first, or destroy it now.' , $key , $count )
            ) ;
        }

        $folders = [] ;

        foreach ( $this->folders->list( $this->records( $key , trash : true , fields : [ Schema::_KEY => Filter::DEFAULT ] ) ) as $folder )
        {
            $folderKey = self::keyOf( $folder ) ;

            if ( $folderKey !== null )
            {
                $folders[] = $folderKey ;
            }
        }

        if ( $folders !== [] )
        {
            $this->folders->delete( [ Arango::VALUE => $folders ] ) ;
        }

        $permissions = $this->rights->revoke( $key ) ;

        $this->model->delete( [ Arango::VALUE => $key ] ) ;

        if ( $this->resource !== null )
        {
            $this->releaser?->forgetKeys( $this->resource , [ $key ] ) ;
        }

        return [ self::FOLDERS => count( $folders ) , self::PERMISSIONS => $permissions ] ;
    }

    /**
     * Writes a catalogue and all its records in a JSON file, purges every record, then destroys the catalogue. Nothing
     * is purged when the file cannot be written.
     *
     * @param string $key  The key of the catalogue.
     * @param string $file The file of the export.
     *
     * @return array{folders: int, permissions: list<string>, media: int, file: string}|null What is removed ; null when
     *                                                                                    no catalogue has the key.
     *
     * @throws DirectoryException             When the directory of the file cannot be used.
     * @throws FileException                  When the file cannot be written.
     * @throws InvalidArgumentException       When no purge is given.
     * @throws JsonException                  When the export cannot be written as JSON.
     * @throws MediaCatalogueRefusedException When the catalogue is a system or a protected catalogue, or a property of
     *                                        media names it or needs one of its media.
     * @throws StorageException               When a file cannot be erased.
     */
    public function destroyNow( string $key , string $file ) :?array
    {
        if ( $this->purger === null )
        {
            throw new InvalidArgumentException( 'A catalogue is destroyed now with the purge of its records only.' ) ;
        }

        if ( !$this->allowed( $key ) )
        {
            return null ;
        }

        $this->assertReleasable( $key , $this->keys( $key ) ) ;

        $records = [] ;

        foreach ( $this->medias->list( $this->records( $key , trash : true ) ) as $record )
        {
            if ( is_array( $record ) || is_object( $record ) )
            {
                $records[] = mediaDocumentFields( $record ) ;
            }
        }

        writeFileAtomic
        (
            $file ,
            json_encode( [ self::CATALOGUE => mediaDocumentFields( $this->catalogues->find( $key ) ?? [] ) , self::MEDIA => $records ] , self::JSON ) . PHP_EOL
        ) ;

        $purged = 0 ;

        foreach ( $this->medias->list( $this->records( $key , trash : true , fields : MediaPurger::FIELDS ) ) as $record )
        {
            if ( is_object( $record ) )
            {
                $this->purger->purge( $record ) ;
                $purged++ ;
            }
        }

        $destroyed = $this->destroy( $key ) ?? [ self::FOLDERS => 0 , self::PERMISSIONS => [] ] ;

        return [ ...$destroyed , self::MEDIA => $purged , self::FILE => $file ] ;
    }

    /**
     * Sends every record of a catalogue out of the trash into it, then archives the catalogue. Each record gets the day
     * it will be purged, `purgeDate`, with the days the catalogue keeps it now.
     *
     * @param string      $key   The key of the catalogue.
     * @param string|null $actor The `_key` of the user who throws them away ; null from the console.
     * @param bool        $apply Whether to write ; false tells only how many would go.
     *
     * @return int|null How many records go to the trash ; null when no catalogue has the key.
     *
     * @throws MediaCatalogueRefusedException When the catalogue is a system or a protected catalogue, or a property needs
     *                                        one of its media — told without writing too.
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     */
    public function trash( string $key , ?string $actor = null , bool $apply = false ) :?int
    {
        if ( !$this->allowed( $key , properties : false ) )
        {
            return null ;
        }

        $keys = $this->keys( $key ) ;

        $this->assertReleasable( $key , $keys ) ;

        if ( !$apply )
        {
            return count( $keys ) ;
        }

        $document  = $this->catalogues->find( $key ) ;
        $catalogue = $document === null ? null : Catalogues::fromDocuments( [ $document ] )->get( $key ) ;
        $fields    = mediaTrashFields( now() , $actor , $catalogue ) ;

        foreach ( $keys as $recordKey )
        {
            $this->medias->update( [ Arango::DOC => $fields , Arango::VALUE => $recordKey ] ) ;
        }

        $this->catalogues->archive( $key ) ;

        return count( $keys ) ;
    }

    /**
     * Returns how many media of a catalogue, out of the trash, the resources use : what {@see trash()} would take away from
     * them.
     *
     * @param string $key The key of the catalogue.
     *
     * @return int 0 without the links.
     */
    public function used( string $key ) :int
    {
        return $this->attacher?->used( $this->keys( $key ) ) ?? 0 ;
    }

    /**
     * Tells whether a catalogue may go : false when it is not there ; a refusal when it is a system or a protected
     * catalogue, or when a property of media names it.
     *
     * @throws MediaCatalogueRefusedException
     */
    private function allowed( string $key , bool $properties = true ) :bool
    {
        $document = $this->catalogues->find( $key ) ;

        if ( $document === null )
        {
            return false ;
        }

        $fields = mediaDocumentFields( $document ) ;

        if ( ( $fields[ MediaCatalogue::SYSTEM ] ?? false ) === true )
        {
            throw new MediaCatalogueRefusedException( MediaCatalogueRefusal::SYSTEM , $key , sprintf( 'The catalogue "%s" is a system catalogue : clear its flag first.' , $key ) ) ;
        }

        if ( ( $fields[ MediaCatalogue::PROTECTED ] ?? false ) === true )
        {
            throw new MediaCatalogueRefusedException( MediaCatalogueRefusal::PROTECTED , $key , sprintf( 'The catalogue "%s" is protected : clear its flag first.' , $key ) ) ;
        }

        $naming = $properties ? ( $this->properties?->naming( $key ) ?? [] ) : [] ;

        if ( $naming !== [] )
        {
            throw new MediaCatalogueRefusedException
            (
                MediaCatalogueRefusal::PROPERTIES ,
                $key ,
                sprintf( 'Properties of media name the catalogue "%s" : %s. Change them first.' , $key , implode( ', ' , $naming ) ) ,
                null ,
                $naming
            ) ;
        }

        return true ;
    }

    /**
     * Refuses a catalogue that holds a media a property needs.
     *
     * @param string       $key    The key of the catalogue.
     * @param list<string> $medias The keys of its media.
     *
     * @throws MediaCatalogueRefusedException
     */
    private function assertReleasable( string $key , array $medias ) :void
    {
        try
        {
            $this->attacher?->assertReleasable( $medias , confirmed : true ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            throw new MediaCatalogueRefusedException
            (
                MediaCatalogueRefusal::REQUIRED_PROPERTY ,
                $key ,
                sprintf( 'The catalogue "%s" holds media a property needs. %s' , $key , $rejection->getMessage() ) ,
                $rejection
            ) ;
        }
    }

    /**
     * Returns the keys of the media of a catalogue out of the trash.
     *
     * @param string $key The key of the catalogue.
     *
     * @return list<string>
     */
    private function keys( string $key ) :array
    {
        $keys = [] ;

        foreach ( $this->medias->list( $this->records( $key , fields : [ Schema::_KEY => Filter::DEFAULT ] ) ) as $record )
        {
            $recordKey = self::keyOf( $record ) ;

            if ( $recordKey !== null )
            {
                $keys[] = $recordKey ;
            }
        }

        return $keys ;
    }

    /**
     * Returns the key of a document, or null.
     */
    private static function keyOf( mixed $document ) :?string
    {
        $key = is_array( $document ) || is_object( $document ) ? ( mediaDocumentFields( $document )[ Schema::_KEY ] ?? null ) : null ;

        return is_string( $key ) ? $key : null ;
    }

    /**
     * Returns the options that read the records — or the folders — of a catalogue.
     *
     * @param string                    $key    The key of the catalogue.
     * @param bool                      $trash  Whether the trash is read too ; false reads the records out of it.
     * @param array<string, mixed>|null $fields The fields read ; null for every field.
     *
     * @return array<string, mixed>
     */
    private function records( string $key , bool $trash = false , ?array $fields = null ) :array
    {
        $binds = [] ;

        $conditions = [ equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $key , $binds , self::BIND_CATALOGUE ) ) ] ;

        if ( !$trash )
        {
            $conditions[] = mediaTrashCondition() ;
        }

        return array_filter
        (
            [
                Arango::CONDITIONS   => $conditions ,
                Arango::BINDS        => $binds ,
                Arango::QUERY_FIELDS => $fields ,
            ] ,
            static fn( mixed $value ) :bool => $value !== null
        ) ;
    }
}
