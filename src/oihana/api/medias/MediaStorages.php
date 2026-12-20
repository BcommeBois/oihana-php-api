<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaStorageChange ;
use oihana\api\medias\enums\MediaStorageDriver ;
use oihana\api\medias\enums\MediaStorageRefusal ;
use oihana\api\medias\exceptions\MediaStorageRefusedException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\files\exceptions\DirectoryException ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaStorage ;

use function oihana\api\medias\helpers\mediaIsLabel ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\numerics\sum ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\ternary ;
use function oihana\core\strings\key ;
use function oihana\files\assertDirectory ;

/**
 * The storages of the media library, as documents of the base : what the command and the routes ask of them before
 * they write. The register the media library reads ({@see Storages}) is built from the same documents.
 *
 * - {@see create()} makes a storage — its key never changes —, {@see change()} changes any of its fields (the command),
 *   {@see update()} only those a route may change : its labels, and its room behind the right of the rules ;
 * - {@see archive()} and {@see restore()} close and open it ; {@see protect()} and {@see system()} set its flags ;
 *   {@see destroy()} removes the document of a storage nothing uses ;
 * - {@see find()} returns the document of a key, {@see all()} every document — the export ;
 * - {@see import()} writes a list of documents, all of them read before one is written.
 *
 * Every writing checks the storage : its key, a driver it knows, directories that exist and can be written, a room in
 * bytes — the alert never under the room kept free. A field the storage does not take is refused. The directories are
 * never made here : the command makes them first.
 *
 * ```php
 * $storages = new MediaStorages( $model , $medias , $catalogues ) ;
 *
 * $storages->create( 'archive' , [ 'driver' => 'disk' , 'root' => '/srv/archive/files' ] , 'u42' ) ;
 * $storages->update( 'archive' , [ 'alternateName' => [ 'fr' => 'Archives' , 'en' => 'Archive' ] ] ) ;
 * $storages->archive( 'archive' ) ; // refused while a catalogue names it
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaStorages
{
    /**
     * Creates the storages.
     *
     * @param DeleteModel&GetModel&InsertModel&ListModel&UpdateModel $model      The model of the storages.
     * @param CountModel&ListModel                                   $medias     The model of the records of the media,
     *                                                                           to count those a storage keeps.
     * @param Catalogues                                             $catalogues The register of the catalogues, to
     *                                                                           know which name a storage.
     */
    public function __construct
    (
        private DeleteModel&GetModel&InsertModel&ListModel&UpdateModel $model      ,
        private CountModel&ListModel                                   $medias     ,
        private Catalogues                                             $catalogues
    )
    {
    }

    /**
     * The bind variable of the key of a storage, when its media are counted.
     */
    public const string BIND_STORAGE = 'mediaStoragesStorage' ;

    /**
     * The name of the bytes of the records of a storage, in {@see usage()}.
     */
    public const string BYTES = 'bytes' ;

    /**
     * The fields of a storage the command changes : all but its key and its flags.
     */
    public const array CHANGE_FIELDS =
    [
        MediaStorage::ALERT_FREE_BYTES ,
        Schema::ALTERNATE_NAME         ,
        MediaStorage::CACHE            ,
        MediaStorage::COLOR            ,
        Schema::DESCRIPTION            ,
        MediaStorage::DRIVER           ,
        MediaStorage::MIN_FREE_BYTES   ,
        Schema::NAME                   ,
        MediaStorage::ROOT             ,
        MediaStorage::SECRET           ,
    ] ;

    /**
     * The name of the count of the records of a storage out of the trash, in {@see usage()}.
     */
    public const string COUNT = 'count' ;

    /**
     * The fields a storage takes when it is made : those that change.
     */
    public const array CREATE_FIELDS = self::CHANGE_FIELDS ;

    /**
     * The fields of a storage read and exported.
     */
    public const array FIELDS =
    [
        Schema::_KEY                   => Filter::DEFAULT ,
        Schema::NAME                   => Filter::DEFAULT ,
        Schema::ALTERNATE_NAME         => Filter::DEFAULT ,
        Schema::DESCRIPTION            => Filter::DEFAULT ,
        MediaStorage::COLOR            => Filter::DEFAULT ,
        MediaStorage::DRIVER           => Filter::DEFAULT ,
        MediaStorage::ROOT             => Filter::DEFAULT ,
        MediaStorage::CACHE            => Filter::DEFAULT ,
        MediaStorage::SECRET           => Filter::DEFAULT ,
        MediaStorage::MIN_FREE_BYTES   => Filter::DEFAULT ,
        MediaStorage::ALERT_FREE_BYTES => Filter::DEFAULT ,
        MediaStorage::SYSTEM           => Filter::DEFAULT ,
        MediaStorage::PROTECTED        => Filter::DEFAULT ,
        Schema::ACTIVE                 => Filter::DEFAULT ,
    ] ;

    /**
     * The flags of a storage, and their value when it is made : never through a route.
     */
    public const array FLAGS =
    [
        Schema::ACTIVE          => true  ,
        MediaStorage::PROTECTED => false ,
        MediaStorage::SYSTEM    => false ,
    ] ;

    /**
     * The fields of a storage no route ever gives : the directories of the server, and the name of its credentials.
     */
    public const array HIDDEN =
    [
        MediaStorage::CACHE  ,
        MediaStorage::ROOT   ,
        MediaStorage::SECRET ,
    ] ;

    /**
     * The fields an import takes : those of a creation, and the flags.
     */
    public const array IMPORT_FIELDS =
    [
        ...self::CREATE_FIELDS ,
        Schema::ACTIVE          ,
        MediaStorage::PROTECTED ,
        MediaStorage::SYSTEM    ,
    ] ;

    /**
     * The fields that hold a label : a text, or a text by language.
     */
    public const array LABELS =
    [
        Schema::ALTERNATE_NAME ,
        Schema::DESCRIPTION    ,
    ] ;

    /**
     * The fields of a storage that may be empty.
     */
    public const array NULLABLE =
    [
        MediaStorage::ALERT_FREE_BYTES ,
        Schema::ALTERNATE_NAME         ,
        MediaStorage::CACHE            ,
        MediaStorage::COLOR            ,
        Schema::DESCRIPTION            ,
        MediaStorage::MIN_FREE_BYTES   ,
        MediaStorage::SECRET           ,
    ] ;

    /**
     * What stands for the directory of the project in an exported directory : the export is read again on another
     * machine, whose project is elsewhere.
     */
    public const string PROJECT_PATH = '{{{projectPath}}}' ;

    /**
     * The fields of the rules of a storage — its room — : a route changes them with the right of the rules only, and
     * never on a protected storage.
     */
    public const array RULES =
    [
        MediaStorage::ALERT_FREE_BYTES ,
        MediaStorage::MIN_FREE_BYTES   ,
    ] ;

    /**
     * The name of the count of the records of a storage in the trash, in {@see usage()}.
     */
    public const string TRASH = 'trash' ;

    /**
     * The name of the bytes of the records of a storage in the trash, in {@see usage()}.
     */
    public const string TRASH_BYTES = 'trashBytes' ;

    /**
     * The fields a route changes : the labels and the color, and the rules.
     */
    public const array UPDATE_FIELDS =
    [
        MediaStorage::ALERT_FREE_BYTES ,
        Schema::ALTERNATE_NAME         ,
        MediaStorage::COLOR            ,
        Schema::DESCRIPTION            ,
        MediaStorage::MIN_FREE_BYTES   ,
        Schema::NAME                   ,
    ] ;

    /**
     * Returns every storage, as written, in the order of their keys : the fields of {@see self::FIELDS}.
     *
     * A directory under the directory of the project is written from {@see self::PROJECT_PATH}, so the export can be
     * read on another machine.
     *
     * @param string|null $projectPath The directory of the project ; null to keep every directory as it is.
     *
     * @return list<array<string, mixed>>
     */
    public function all( ?string $projectPath = null ) :array
    {
        $documents = [] ;

        foreach ( $this->documents() as $document )
        {
            $document = array_intersect_key( $document , self::FIELDS ) ;

            if ( $projectPath !== null )
            {
                foreach ( [ MediaStorage::ROOT , MediaStorage::CACHE ] as $name )
                {
                    $document[ $name ] = self::template( $document[ $name ] ?? null , $projectPath ) ;
                }
            }

            $documents[] = $document ;
        }

        return $documents ;
    }

    /**
     * Archives a storage : it stays readable, and no catalogue may name it.
     *
     * @param string $key The key of the storage.
     *
     * @return object|null The document written ; null when no storage has the key.
     *
     * @throws MediaStorageRefusedException When the storage is a system storage, or a catalogue names it.
     */
    public function archive( string $key ) :?object
    {
        $current = $this->find( $key ) ;

        if ( $current === null )
        {
            return null ;
        }

        $this->assertNotSystem( $key , $current ) ;
        $this->assertUnused( $key ) ;

        return $this->write( $key , [ Schema::ACTIVE => false ] ) ;
    }

    /**
     * Returns the keys of the catalogues that keep their files in a storage : those that name it, and those that name
     * none when it is the only storage.
     *
     * @param string $key The key of the storage.
     *
     * @return list<string>
     */
    public function cataloguesOf( string $key ) :array
    {
        $only = count( $this->documents() ) === 1 && $this->find( $key ) !== null ;
        $keys = [] ;

        foreach ( $this->catalogues->keys() as $catalogue )
        {
            $storage = $this->catalogues->get( $catalogue )?->storage ;

            if ( $storage === $key || ( $storage === null && $only ) )
            {
                $keys[] = $catalogue ;
            }
        }

        return $keys ;
    }

    /**
     * Changes the fields of a storage — the command : all but its key and its flags.
     *
     * @param string               $key    The key of the storage.
     * @param array<string, mixed> $fields The fields that change ; null empties a field of {@see self::NULLABLE}.
     *
     * @return object|null The document written ; null when no storage has the key.
     *
     * @throws InvalidArgumentException When a field cannot be read, or the storage it makes cannot be used.
     */
    public function change( string $key , array $fields ) :?object
    {
        $fields  = $this->read( $fields , self::CHANGE_FIELDS ) ;
        $current = $this->find( $key ) ;

        if ( $current === null )
        {
            return null ;
        }

        self::check( $key , [ ...self::fields( $current ) , ...$fields ] ) ;

        return $this->write( $key , $fields ) ;
    }

    /**
     * Makes a storage. Its name is its key when it gives none ; it is active, neither protected nor a system storage.
     *
     * @param string               $key    The key of the storage.
     * @param array<string, mixed> $fields Its fields : {@see self::CREATE_FIELDS}, `driver` and `root` at least.
     * @param string|null          $author The `_key` of the user who makes it ; null from the console.
     *
     * @return object|null The document written ; null when a storage already has the key.
     *
     * @throws InvalidArgumentException When a field cannot be read, or the storage cannot be used.
     */
    public function create( string $key , array $fields , ?string $author = null ) :?object
    {
        $fields = [ Schema::NAME => $key , ...$this->read( $fields , self::CREATE_FIELDS ) ] ;

        self::check( $key , $fields ) ;

        if ( $this->find( $key ) !== null )
        {
            return null ;
        }

        return self::object( $this->model->insert
        ([
            Arango::DOC =>
            [
                Schema::_KEY   => $key ,
                ...$fields ,
                ...self::FLAGS ,
                Schema::AUTHOR => $author ,
            ] ,
        ])) ;
    }

    /**
     * Removes the document of a storage nothing uses : no catalogue names it, no record keeps its file in it. Its
     * directories and their files are left where they are.
     *
     * @param string $key The key of the storage.
     *
     * @return object|null The document removed ; null when no storage has the key.
     *
     * @throws MediaStorageRefusedException When the storage is a system storage, a catalogue names it, or records keep
     *                                      their files in it.
     */
    public function destroy( string $key ) :?object
    {
        $current = $this->find( $key ) ;

        if ( $current === null )
        {
            return null ;
        }

        $this->assertNotSystem( $key , $current ) ;
        $this->assertUnused( $key ) ;

        $count = $this->mediaCount( $key ) ;

        if ( $count > 0 )
        {
            throw new MediaStorageRefusedException
            (
                MediaStorageRefusal::HOLDS_MEDIA ,
                $key ,
                sprintf( 'The storage "%s" keeps the files of %d media : move them first.' , $key , $count )
            ) ;
        }

        $this->model->delete( [ Arango::VALUE => $key ] ) ;

        return $current ;
    }

    /**
     * Returns the document of a storage, or null.
     *
     * @param string $key The key of the storage.
     *
     * @return object|null
     */
    public function find( string $key ) :?object
    {
        if ( $key === '' )
        {
            return null ;
        }

        return self::object( $this->model->get
        ([
            Arango::KEY          => Schema::_KEY ,
            Arango::QUERY_FIELDS => self::FIELDS ,
            Arango::VALUE        => $key ,
        ])) ;
    }

    /**
     * Writes a list of storages — a seed, or an export —, all of them read and checked before one is written. A storage
     * is written whole : a field it does not give is emptied, a flag it does not give takes the value of a new storage.
     *
     * @param list<mixed>           $documents   The storages, each with its key (`_key`).
     * @param bool                  $apply       Whether to write ; false tells only what would change.
     * @param string|null           $projectPath The directory of the project, which {@see self::PROJECT_PATH} stands
     *                                           for ; null when the documents do not use it.
     * @param array<string, string> $roots       The root to use instead of the one given, by key of storage.
     *
     * @return array<string, string> What changes, by key : a value of {@see MediaStorageChange}.
     *
     * @throws InvalidArgumentException When a storage cannot be read, or cannot be used — nothing is written.
     */
    public function import( array $documents , bool $apply = false , ?string $projectPath = null , array $roots = [] ) :array
    {
        $planned = [] ;

        foreach ( $documents as $index => $document )
        {
            if ( !is_array( $document ) && !is_object( $document ) )
            {
                throw new InvalidArgumentException( sprintf( 'The storage n° %d must be a table.' , $index + 1 ) ) ;
            }

            $document = self::fields( $document ) ;
            $key      = $document[ Schema::_KEY ] ?? null ;

            if ( !is_string( $key ) )
            {
                throw new InvalidArgumentException( sprintf( 'The storage n° %d must have a key, as a string.' , $index + 1 ) ) ;
            }

            if ( isset( $planned[ $key ] ) )
            {
                throw new InvalidArgumentException( sprintf( 'The storage "%s" is named twice.' , $key ) ) ;
            }

            unset( $document[ Schema::_KEY ] ) ;

            if ( isset( $roots[ $key ] ) )
            {
                $document[ MediaStorage::ROOT ] = $roots[ $key ] ;
            }

            foreach ( [ MediaStorage::ROOT , MediaStorage::CACHE ] as $name )
            {
                $document[ $name ] = self::resolve( $key , $name , $document[ $name ] ?? null , $projectPath ) ;
            }

            $fields = $this->read( array_filter( $document , static fn( mixed $value ) :bool => $value !== null ) , self::IMPORT_FIELDS ) ;
            $values =
            [
                ...array_fill_keys( self::NULLABLE , null ) ,
                Schema::NAME => $key ,
                ...self::FLAGS ,
                ...$fields ,
            ] ;

            self::check( $key , $values ) ;

            $planned[ $key ] = $values ;
        }

        $changes = [] ;

        foreach ( $planned as $key => $values )
        {
            $current = $this->find( $key ) ;

            if ( $current === null )
            {
                $changes[ $key ] = MediaStorageChange::CREATED ;

                if ( $apply )
                {
                    $this->model->insert( [ Arango::DOC => [ Schema::_KEY => $key , ...$values ] ] ) ;
                }

                continue ;
            }

            $stored = self::fields( $current ) ;
            $stored = array_map( static fn( string $name ) :mixed => $stored[ $name ] ?? null , array_combine( array_keys( $values ) , array_keys( $values ) ) ) ;

            if ( self::same( $stored , $values ) )
            {
                $changes[ $key ] = MediaStorageChange::UNCHANGED ;
                continue ;
            }

            $changes[ $key ] = MediaStorageChange::UPDATED ;

            if ( $apply )
            {
                $this->write( $key , $values ) ;
            }
        }

        return $changes ;
    }

    /**
     * Counts the records whose file is kept in a storage, the trash included.
     *
     * @param string $key The key of the storage.
     *
     * @return int
     */
    public function mediaCount( string $key ) :int
    {
        $binds = [] ;

        return $this->medias->count
        ([
            Arango::CONDITIONS => [ equal( key( MediaProp::STORAGE , AQL::DOC ) , aqlBind( $key , $binds , self::BIND_STORAGE ) ) ] ,
            Arango::BINDS      => $binds ,
        ]) ;
    }

    /**
     * Sets or clears the flag that freezes the rules of a storage through a route.
     *
     * @param string $key   The key of the storage.
     * @param bool   $value Whether it is protected.
     *
     * @return object|null The document written ; null when no storage has the key.
     */
    public function protect( string $key , bool $value ) :?object
    {
        return $this->find( $key ) === null ? null : $this->write( $key , [ MediaStorage::PROTECTED => $value ] ) ;
    }

    /**
     * Opens an archived storage again.
     *
     * @param string $key The key of the storage.
     *
     * @return object|null The document written ; null when no storage has the key.
     */
    public function restore( string $key ) :?object
    {
        return $this->find( $key ) === null ? null : $this->write( $key , [ Schema::ACTIVE => true ] ) ;
    }

    /**
     * Sets or clears the flag that keeps a storage from being archived or destroyed.
     *
     * @param string $key   The key of the storage.
     * @param bool   $value Whether it is a system storage.
     *
     * @return object|null The document written ; null when no storage has the key.
     */
    public function system( string $key , bool $value ) :?object
    {
        return $this->find( $key ) === null ? null : $this->write( $key , [ MediaStorage::SYSTEM => $value ] ) ;
    }

    /**
     * Changes what a route may change of a storage : its labels ; its room with the right of the rules, and never on a
     * protected storage.
     *
     * @param string       $key    The key of the storage.
     * @param array<mixed> $fields The fields that change : {@see self::UPDATE_FIELDS} ; a body as a client sends it.
     * @param bool         $rules  Whether the caller may change the rules.
     *
     * @return object|null The document written ; null when no storage has the key.
     *
     * @throws InvalidArgumentException     When a field is not one a route changes, or cannot be read.
     * @throws MediaStorageRefusedException When the rules change without the right, or on a protected storage.
     */
    public function update( string $key , array $fields , bool $rules = false ) :?object
    {
        $fields  = $this->read( $fields , self::UPDATE_FIELDS ) ;
        $current = $this->find( $key ) ;

        if ( $current === null )
        {
            return null ;
        }

        if ( array_intersect_key( $fields , array_flip( self::RULES ) ) !== [] )
        {
            if ( !$rules )
            {
                throw new MediaStorageRefusedException( MediaStorageRefusal::RULES , $key , sprintf( 'The room of the storage "%s" changes with the right of the rules only.' , $key ) ) ;
            }

            if ( ( self::fields( $current )[ MediaStorage::PROTECTED ] ?? false ) === true )
            {
                throw new MediaStorageRefusedException( MediaStorageRefusal::PROTECTED , $key , sprintf( 'The storage "%s" is protected : its room does not change through a route.' , $key ) ) ;
            }
        }

        self::check( $key , [ ...self::fields( $current ) , ...$fields ] ) ;

        return $this->write( $key , $fields ) ;
    }

    /**
     * Returns what the records keep in each storage, in one reading, by key of storage : their count out of the trash,
     * the count of those in the trash, the bytes of them all, and the bytes of those in the trash. A storage that
     * keeps nothing is not named.
     *
     * ```php
     * $storages->usage() ;
     * // [ 'disk' => [ 'count' => 1200 , 'trash' => 50 , 'bytes' => 3221225472 , 'trashBytes' => 134217728 ] ]
     * ```
     *
     * @return array<string, array{count: int, trash: int, bytes: int, trashBytes: int}>
     */
    public function usage() :array
    {
        $bytes = key( Schema::CONTENT_SIZE , AQL::DOC ) ;

        $rows = $this->medias->list
        ([
            Arango::COLLECT =>
            [
                AQL::ASSIGN    => [ MediaProp::STORAGE => key( MediaProp::STORAGE , AQL::DOC ) ] ,
                AQL::AGGREGATE =>
                [
                    self::BYTES       => sum( $bytes ) ,
                    self::COUNT       => sum( ternary( mediaTrashCondition()       , 1      , 0 ) ) ,
                    self::TRASH       => sum( ternary( mediaTrashCondition( true ) , 1      , 0 ) ) ,
                    self::TRASH_BYTES => sum( ternary( mediaTrashCondition( true ) , $bytes , 0 ) ) ,
                ] ,
            ] ,
        ]) ;

        $usage = [] ;

        foreach ( $rows as $row )
        {
            $row = is_object( $row ) || is_array( $row ) ? self::fields( $row ) : [] ;
            $key = $row[ MediaProp::STORAGE ] ?? null ;

            if ( !is_string( $key ) )
            {
                continue ;
            }

            $usage[ $key ] =
            [
                self::COUNT       => is_numeric( $row[ self::COUNT       ] ?? null ) ? (int) $row[ self::COUNT       ] : 0 ,
                self::TRASH       => is_numeric( $row[ self::TRASH       ] ?? null ) ? (int) $row[ self::TRASH       ] : 0 ,
                self::BYTES       => is_numeric( $row[ self::BYTES       ] ?? null ) ? (int) $row[ self::BYTES       ] : 0 ,
                self::TRASH_BYTES => is_numeric( $row[ self::TRASH_BYTES ] ?? null ) ? (int) $row[ self::TRASH_BYTES ] : 0 ,
            ] ;
        }

        return $usage ;
    }

    /**
     * Refuses a system storage.
     *
     * @throws MediaStorageRefusedException When the storage is a system storage.
     */
    private function assertNotSystem( string $key , object $current ) :void
    {
        if ( ( self::fields( $current )[ MediaStorage::SYSTEM ] ?? false ) === true )
        {
            throw new MediaStorageRefusedException
            (
                MediaStorageRefusal::SYSTEM ,
                $key ,
                sprintf( 'The storage "%s" is a system storage : clear its flag first.' , $key )
            ) ;
        }
    }

    /**
     * Refuses a storage a catalogue names.
     *
     * @throws MediaStorageRefusedException When a catalogue keeps its files in the storage.
     */
    private function assertUnused( string $key ) :void
    {
        $catalogues = $this->cataloguesOf( $key ) ;

        if ( $catalogues !== [] )
        {
            throw new MediaStorageRefusedException
            (
                MediaStorageRefusal::IN_USE ,
                $key ,
                sprintf( 'The storage "%s" keeps the files of the catalogues %s.' , $key , implode( ', ' , $catalogues ) )
            ) ;
        }
    }

    /**
     * Checks a storage before it is written.
     *
     * @param string              $key    The key of the storage.
     * @param array<string,mixed> $fields Its fields, whole.
     *
     * @throws InvalidArgumentException When the storage cannot be used.
     */
    private static function check( string $key , array $fields ) :void
    {
        if ( preg_match( Catalogue::KEY_PATTERN , $key ) !== 1 )
        {
            throw new InvalidArgumentException( sprintf( 'The key of a storage must match %s, "%s" given.' , Catalogue::KEY_PATTERN , $key ) ) ;
        }

        $name = $fields[ Schema::NAME ] ?? null ;

        if ( !is_string( $name ) || trim( $name ) === '' )
        {
            throw new InvalidArgumentException( sprintf( 'The name of the storage "%s" must be a text.' , $key ) ) ;
        }

        foreach ( self::LABELS as $label )
        {
            $value = $fields[ $label ] ?? null ;

            if ( $value !== null && !mediaIsLabel( $value ) )
            {
                throw new InvalidArgumentException( sprintf( 'The field "%s" of a storage is a text, or a text by language.' , $label ) ) ;
            }
        }

        $color = $fields[ MediaStorage::COLOR ] ?? null ;

        if ( $color !== null && ( !is_string( $color ) || preg_match( Catalogue::COLOR_PATTERN , $color ) !== 1 ) )
        {
            throw new InvalidArgumentException( sprintf( 'The color of the storage "%s" must be written #RRGGBB.' , $key ) ) ;
        }

        $driver = $fields[ MediaStorage::DRIVER ] ?? null ;

        if ( $driver !== MediaStorageDriver::DISK )
        {
            throw new InvalidArgumentException
            (
                sprintf( 'The storage "%s" names a driver it does not know : %s.' , $key , is_string( $driver ) ? '"' . $driver . '"' : 'none' )
            ) ;
        }

        self::directory( $key , MediaStorage::ROOT , $fields[ MediaStorage::ROOT ] ?? null ) ;

        if ( ( $fields[ MediaStorage::CACHE ] ?? null ) !== null )
        {
            self::directory( $key , MediaStorage::CACHE , $fields[ MediaStorage::CACHE ] ) ;
        }

        $secret = $fields[ MediaStorage::SECRET ] ?? null ;

        if ( $secret !== null && ( !is_string( $secret ) || trim( $secret ) === '' ) )
        {
            throw new InvalidArgumentException( sprintf( 'The secret of the storage "%s" is the name of a setting, as a text.' , $key ) ) ;
        }

        foreach ( self::RULES as $rule )
        {
            $bytes = $fields[ $rule ] ?? null ;

            if ( $bytes !== null && ( !is_int( $bytes ) || $bytes < 0 ) )
            {
                throw new InvalidArgumentException( sprintf( 'The %s of the storage "%s" must be a number of bytes, zero or more.' , $rule , $key ) ) ;
            }
        }

        $min   = $fields[ MediaStorage::MIN_FREE_BYTES   ] ?? null ;
        $alert = $fields[ MediaStorage::ALERT_FREE_BYTES ] ?? null ;

        if ( is_int( $min ) && is_int( $alert ) && $alert < $min )
        {
            throw new InvalidArgumentException( sprintf( 'The storage "%s" would alert after it refuses the files : its alertFreeBytes cannot be under its minFreeBytes.' , $key ) ) ;
        }

        foreach ( array_keys( self::FLAGS ) as $flag )
        {
            if ( !is_bool( $fields[ $flag ] ?? false ) )
            {
                throw new InvalidArgumentException( sprintf( 'The flag "%s" of the storage "%s" is true or false.' , $flag , $key ) ) ;
            }
        }
    }

    /**
     * Checks that a directory of a storage exists, and can be read and written.
     *
     * @throws InvalidArgumentException When the directory cannot be used.
     */
    private static function directory( string $key , string $name , mixed $path ) :void
    {
        if ( !is_string( $path ) )
        {
            throw new InvalidArgumentException( sprintf( 'The storage "%s" must have a %s directory.' , $key , $name ) ) ;
        }

        try
        {
            assertDirectory( $path , isWritable : true ) ;
        }
        catch ( DirectoryException $exception )
        {
            throw new InvalidArgumentException( sprintf( 'The %s of the storage "%s" cannot be used : %s' , $name , $key , $exception->getMessage() ) , 0 , $exception ) ;
        }
    }

    /**
     * Returns every document of the base, in the order of their keys.
     *
     * @return list<array<string, mixed>>
     */
    private function documents() :array
    {
        $documents = [] ;

        foreach ( $this->model->list( [ Arango::QUERY_FIELDS => self::FIELDS ] ) as $document )
        {
            if ( is_object( $document ) || is_array( $document ) )
            {
                $documents[] = self::fields( $document ) ;
            }
        }

        usort( $documents , static fn( array $a , array $b ) :int => strcmp( self::text( $a[ Schema::_KEY ] ?? null ) , self::text( $b[ Schema::_KEY ] ?? null ) ) ) ;

        return $documents ;
    }

    /**
     * Returns the fields of a document as an array, its objects as arrays.
     *
     * @param array<mixed>|object $document The document.
     *
     * @return array<string, mixed>
     */
    private static function fields( array|object $document ) :array
    {
        $fields = [] ;

        foreach ( (array) $document as $name => $value )
        {
            $fields[ (string) $name ] = is_object( $value ) ? (array) $value : $value ;
        }

        return $fields ;
    }

    /**
     * Returns what a model wrote when it is an object, null otherwise.
     */
    private static function object( mixed $written ) :?object
    {
        return is_object( $written ) ? $written : null ;
    }

    /**
     * Reads the fields given : none unknown, none empty but those that may be.
     *
     * @param array<mixed>  $fields  The fields.
     * @param list<string>  $allowed The fields allowed.
     *
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException When the fields are empty, or one is unknown or empty.
     */
    private function read( array $fields , array $allowed ) :array
    {
        $fields = self::fields( $fields ) ;

        if ( $fields === [] )
        {
            throw new InvalidArgumentException( 'The body changes nothing.' ) ;
        }

        $unknown = array_diff( array_keys( $fields ) , $allowed ) ;

        if ( $unknown !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'The body holds fields a storage does not take, or that cannot change : %s.' , implode( ', ' , $unknown ) ) ) ;
        }

        foreach ( $fields as $name => $value )
        {
            if ( $value === null && !in_array( $name , self::NULLABLE , true ) )
            {
                throw new InvalidArgumentException( sprintf( 'The field "%s" of a storage is never empty.' , $name ) ) ;
            }
        }

        return $fields ;
    }

    /**
     * Reads a directory of an import : {@see self::PROJECT_PATH} replaced by the directory of the project.
     *
     * @throws InvalidArgumentException When the directory uses the project, and none is given.
     */
    private static function resolve( string $key , string $name , mixed $path , ?string $projectPath ) :mixed
    {
        if ( !is_string( $path ) || !str_contains( $path , self::PROJECT_PATH ) )
        {
            return $path ;
        }

        if ( $projectPath === null )
        {
            throw new InvalidArgumentException( sprintf( 'The %s of the storage "%s" is under the directory of the project, and none is given.' , $name , $key ) ) ;
        }

        return str_replace( self::PROJECT_PATH , rtrim( $projectPath , DIRECTORY_SEPARATOR ) , $path ) ;
    }

    /**
     * Whether two sets of fields hold the same values, whatever their order.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private static function same( array $a , array $b ) :bool
    {
        ksort( $a ) ;
        ksort( $b ) ;

        return json_encode( $a ) === json_encode( $b ) ;
    }

    /**
     * Writes a directory of an export : the directory of the project replaced by {@see self::PROJECT_PATH}.
     */
    private static function template( mixed $path , string $projectPath ) :mixed
    {
        $projectPath = rtrim( $projectPath , DIRECTORY_SEPARATOR ) ;

        if ( !is_string( $path ) || $projectPath === '' )
        {
            return $path ;
        }

        if ( $path === $projectPath || str_starts_with( $path , $projectPath . DIRECTORY_SEPARATOR ) )
        {
            return self::PROJECT_PATH . substr( $path , strlen( $projectPath ) ) ;
        }

        return $path ;
    }

    /**
     * Returns a key or a text as a text, anything else as an empty text.
     */
    private static function text( mixed $value ) :string
    {
        return is_string( $value ) || is_int( $value ) ? (string) $value : '' ;
    }

    /**
     * Writes fields of a storage.
     *
     * @param string               $key    The key of the storage.
     * @param array<string, mixed> $fields The fields.
     *
     * @return object|null The document written.
     */
    private function write( string $key , array $fields ) :?object
    {
        return self::object( $this->model->update( [ Arango::DOC => $fields , Arango::VALUE => $key ] ) ) ;
    }
}
