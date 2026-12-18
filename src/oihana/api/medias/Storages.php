<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaStorageDriver ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\storage\DiskStorage ;
use oihana\files\storage\Storage ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaStorage ;

/**
 * The register of the storages of the media library : where the files of each catalogue are kept.
 *
 * A storage is a document of the base, read by {@see fromDocuments()} — written by {@see MediaStorages} —, or a block
 * of the configuration, read by {@see fromConfig()} — the seed of a new installation :
 *
 * ```toml
 * [[medias.storages]]
 * key            = "disk"
 * driver         = "disk"
 * root           = "/srv/library/storage"
 * cache          = "/srv/library/copies"
 * minFreeBytes   = 10737418240 # 10 GiB : no file enters below
 * alertFreeBytes = 26843545600 # 25 GiB : the diagnosis alerts below
 * ```
 *
 * Each storage keeps its own room : `minFreeBytes`, under which no file — original or copy — enters it, and
 * `alertFreeBytes`, under which the diagnosis alerts ; null for no guard. An archived storage (`active = false`) stays
 * in the register : its media are still read, and no active catalogue names it.
 *
 * `cache` is the root of the copies of the storage — the images of its catalogues made smaller ({@see MediaCopier}) —,
 * a storage of its own, apart from the originals : a copy is made again whenever it is missing, an original never.
 * Without it, the catalogues of the storage make no copies.
 *
 * A catalogue names its storage (`storage = "disk"`) ; when only one storage is declared, a catalogue that names
 * none uses it. A storage of another kind — an object storage — is given to the constructor, built by the
 * application : the configuration only knows the drivers of {@see MediaStorageDriver}.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class Storages
{
    /**
     * Creates the register.
     *
     * @param array<string, Storage> $storages       The storages, by key, in the order of the configuration.
     * @param array<string, Storage> $caches         The storages of the copies, by the key of the storage of their
     *                                               originals.
     * @param array<string, int>     $minFreeBytes   The room each storage keeps free, in bytes, by key ; a storage
     *                                               without one has no guard.
     * @param array<string, int>     $alertFreeBytes The room under which each storage alerts, in bytes, by key ; a
     *                                               storage without one never alerts on its room.
     * @param list<string>           $archived       The keys of the archived storages.
     * @param array<string, string>  $unreadable     The documents that could not be read, by key : why.
     *
     * @throws InvalidArgumentException If a key cannot be read, a storage of copies, a room or an archived key has no
     *                                  storage, or a room is negative.
     */
    public function __construct
    (
        array $storages       = [] ,
        array $caches         = [] ,
        array $minFreeBytes   = [] ,
        array $alertFreeBytes = [] ,
        array $archived       = [] ,
        array $unreadable     = []
    )
    {
        foreach ( array_keys( $storages ) as $key )
        {
            if ( preg_match( Catalogue::KEY_PATTERN , (string) $key ) !== 1 )
            {
                throw new InvalidArgumentException( sprintf( 'The key of a storage must match %s, "%s" given.' , Catalogue::KEY_PATTERN , $key ) ) ;
            }
        }

        foreach ( array_keys( $caches ) as $key )
        {
            if ( !isset( $storages[ $key ] ) )
            {
                throw new InvalidArgumentException( sprintf( 'The copies of the storage "%s" have no storage of originals.' , $key ) ) ;
            }
        }

        foreach ( [ MediaStorage::MIN_FREE_BYTES => $minFreeBytes , MediaStorage::ALERT_FREE_BYTES => $alertFreeBytes ] as $name => $rooms )
        {
            foreach ( $rooms as $key => $bytes )
            {
                if ( !isset( $storages[ $key ] ) )
                {
                    throw new InvalidArgumentException( sprintf( 'The %s of the storage "%s" has no storage.' , $name , $key ) ) ;
                }

                if ( $bytes < 0 )
                {
                    throw new InvalidArgumentException( sprintf( 'The %s of the storage "%s" cannot be negative.' , $name , $key ) ) ;
                }
            }
        }

        foreach ( $archived as $key )
        {
            if ( !isset( $storages[ $key ] ) )
            {
                throw new InvalidArgumentException( sprintf( 'The archived storage "%s" is not declared.' , $key ) ) ;
            }
        }

        $this->alertFreeBytes = $alertFreeBytes ;
        $this->archived       = array_fill_keys( $archived , true ) ;
        $this->caches         = $caches ;
        $this->minFreeBytes   = $minFreeBytes ;
        $this->storages       = $storages ;
        $this->unreadable     = $unreadable ;
    }

    /**
     * The keys a block of the configuration may hold.
     */
    private const array KEYS =
    [
        MediaConfig::ALERT_FREE_BYTES ,
        MediaConfig::CACHE            ,
        MediaConfig::DRIVER           ,
        MediaConfig::KEY              ,
        MediaConfig::MIN_FREE_BYTES   ,
        MediaConfig::ROOT             ,
    ] ;

    /**
     * What the rooms of the `[medias]` section belong to, for the messages.
     */
    private const string LIBRARY = 'the media library' ;

    /**
     * The room under which each storage alerts, by key.
     *
     * @var array<string, int>
     */
    private array $alertFreeBytes ;

    /**
     * The archived storages, by key.
     *
     * @var array<string, true>
     */
    private array $archived ;

    /**
     * The storages of the copies, by the key of the storage of their originals.
     *
     * @var array<string, Storage>
     */
    private array $caches ;

    /**
     * The room each storage keeps free, by key.
     *
     * @var array<string, int>
     */
    private array $minFreeBytes ;

    /**
     * The storages, by key.
     *
     * @var array<string, Storage>
     */
    private array $storages ;

    /**
     * The documents that could not be read, by key : why.
     *
     * @var array<string, string>
     */
    private array $unreadable ;

    /**
     * Returns the room under which a storage alerts, in bytes, or null when it never alerts on its room.
     *
     * @param string $key The key of the storage.
     *
     * @return int|null
     */
    public function alertFreeBytes( string $key ) :?int
    {
        return $this->alertFreeBytes[ $key ] ?? null ;
    }

    /**
     * Returns the storage of the copies of a storage, or null when it keeps none.
     *
     * @param string $key The key of the storage of the originals.
     *
     * @return Storage|null
     */
    public function cache( string $key ) :?Storage
    {
        return $this->caches[ $key ] ?? null ;
    }

    /**
     * Returns the keys of the storages that keep copies, in the order of the configuration.
     *
     * @return list<string>
     */
    public function cacheKeys() :array
    {
        return array_keys( $this->caches ) ;
    }

    /**
     * Returns the storage that keeps the files of a catalogue.
     *
     * @param Catalogue $catalogue The catalogue.
     *
     * @return Storage
     *
     * @throws InvalidArgumentException If the catalogue names a storage that is not declared, or names none while
     *                                  zero or several are declared.
     */
    public function forCatalogue( Catalogue $catalogue ) :Storage
    {
        return $this->storages[ $this->keyOf( $catalogue ) ] ;
    }

    /**
     * Creates the register from the `[medias]` section of the configuration — the seed of a new installation.
     *
     * The `minFreeBytes` and `alertFreeBytes` of the section are the room of a storage that gives none of its own.
     *
     * @param mixed $section The section ; null, or a section without storages, gives an empty register.
     *
     * @return Storages
     *
     * @throws InvalidArgumentException If the section, or one of its storages, cannot be read — a root that does
     *                                  not exist included.
     */
    public static function fromConfig( mixed $section ) :Storages
    {
        if ( $section === null )
        {
            return new Storages() ;
        }

        if ( !is_array( $section ) )
        {
            throw new InvalidArgumentException( 'The configuration of the media library must be a table.' ) ;
        }

        $definitions = $section[ MediaConfig::STORAGES ] ?? [] ;

        if ( !is_array( $definitions ) || !array_is_list( $definitions ) )
        {
            throw new InvalidArgumentException( 'The storages of the media library must be a list of tables.' ) ;
        }

        $defaults =
        [
            MediaConfig::MIN_FREE_BYTES   => self::bytes( self::LIBRARY , MediaConfig::MIN_FREE_BYTES   , $section[ MediaConfig::MIN_FREE_BYTES   ] ?? null ) ,
            MediaConfig::ALERT_FREE_BYTES => self::bytes( self::LIBRARY , MediaConfig::ALERT_FREE_BYTES , $section[ MediaConfig::ALERT_FREE_BYTES ] ?? null ) ,
        ] ;

        $storages  = [] ;
        $caches    = [] ;
        $minFree   = [] ;
        $alertFree = [] ;

        foreach ( $definitions as $index => $definition )
        {
            if ( !is_array( $definition ) )
            {
                throw new InvalidArgumentException( sprintf( 'The storage n° %d of the media library must be a table.' , $index + 1 ) ) ;
            }

            $key = $definition[ MediaConfig::KEY ] ?? null ;

            if ( !is_string( $key ) )
            {
                throw new InvalidArgumentException( sprintf( 'The storage n° %d of the media library must have a key, as a string.' , $index + 1 ) ) ;
            }

            if ( isset( $storages[ $key ] ) )
            {
                throw new InvalidArgumentException( sprintf( 'The storage "%s" is declared twice.' , $key ) ) ;
            }

            $unknown = array_diff( array_map( strval( ... ) , array_keys( $definition ) ) , self::KEYS ) ;

            if ( $unknown !== [] )
            {
                throw new InvalidArgumentException( sprintf( 'The storage "%s" has keys it does not know : %s.' , $key , implode( ', ' , $unknown ) ) ) ;
            }

            unset( $definition[ MediaConfig::KEY ] ) ;

            [ $storages[ $key ] , $cache , $min , $alert ] = self::read( $key , [ ...array_filter( $defaults , static fn( ?int $bytes ) :bool => $bytes !== null ) , ...$definition ] ) ;

            if ( $cache !== null )
            {
                $caches[ $key ] = $cache ;
            }

            if ( $min !== null )
            {
                $minFree[ $key ] = $min ;
            }

            if ( $alert !== null )
            {
                $alertFree[ $key ] = $alert ;
            }
        }

        return new Storages( $storages , $caches , $minFree , $alertFree ) ;
    }

    /**
     * Creates the register from the documents of the base : each one a storage, its key in `_key`.
     *
     * A document that cannot be read — a driver it does not know, a directory gone — is set apart rather than refused :
     * the other storages stay usable, and {@see unreadable()} tells why for the diagnosis. Its media cannot be read
     * until it is mended.
     *
     * ```php
     * $storages = Storages::fromDocuments( $model->list() ) ;
     * $storages->minFreeBytes( 'disk' ) ; // 10737418240
     * ```
     *
     * @param iterable<mixed> $documents The documents.
     *
     * @return Storages
     */
    public static function fromDocuments( iterable $documents ) :Storages
    {
        $storages   = [] ;
        $caches     = [] ;
        $minFree    = [] ;
        $alertFree  = [] ;
        $archived   = [] ;
        $unreadable = [] ;
        $index      = 0 ;

        foreach ( $documents as $document )
        {
            $index++ ;

            $fields = is_object( $document ) ? get_object_vars( $document ) : ( is_array( $document ) ? $document : null ) ;
            $key    = $fields === null ? null : ( $fields[ Schema::_KEY ] ?? null ) ;

            if ( $fields === null || !is_string( $key ) || preg_match( Catalogue::KEY_PATTERN , $key ) !== 1 )
            {
                $unreadable[ sprintf( '#%d' , $index ) ] = sprintf( 'The storage n° %d has no key that can be read.' , $index ) ;
                continue ;
            }

            if ( isset( $storages[ $key ] ) || isset( $unreadable[ $key ] ) )
            {
                $unreadable[ $key ] = sprintf( 'The storage "%s" is declared twice.' , $key ) ;
                unset( $storages[ $key ] , $caches[ $key ] , $minFree[ $key ] , $alertFree[ $key ] ) ;
                $archived = array_values( array_diff( $archived , [ $key ] ) ) ;
                continue ;
            }

            try
            {
                [ $storage , $cache , $min , $alert ] = self::read( $key , $fields ) ;
            }
            catch ( InvalidArgumentException $exception )
            {
                $unreadable[ $key ] = $exception->getMessage() ;
                continue ;
            }

            $storages[ $key ] = $storage ;

            if ( $cache !== null )
            {
                $caches[ $key ] = $cache ;
            }

            if ( $min !== null )
            {
                $minFree[ $key ] = $min ;
            }

            if ( $alert !== null )
            {
                $alertFree[ $key ] = $alert ;
            }

            if ( ( $fields[ Schema::ACTIVE ] ?? true ) === false )
            {
                $archived[] = $key ;
            }
        }

        return new Storages( $storages , $caches , $minFree , $alertFree , $archived , $unreadable ) ;
    }

    /**
     * Returns the storage of a key, or null when none is declared under it.
     *
     * @param string $key The key of the storage.
     *
     * @return Storage|null
     */
    public function get( string $key ) :?Storage
    {
        return $this->storages[ $key ] ?? null ;
    }

    /**
     * Tells whether a storage is declared under a key.
     *
     * @param string $key The key of the storage.
     *
     * @return bool
     */
    public function has( string $key ) :bool
    {
        return isset( $this->storages[ $key ] ) ;
    }

    /**
     * Tells whether a storage is active : declared, and not archived.
     *
     * @param string $key The key of the storage.
     *
     * @return bool
     */
    public function isActive( string $key ) :bool
    {
        return isset( $this->storages[ $key ] ) && !isset( $this->archived[ $key ] ) ;
    }

    /**
     * Tells whether a storage is set apart because its document cannot be read.
     *
     * @param string $key The key of the storage.
     *
     * @return bool
     */
    public function isUnreadable( string $key ) :bool
    {
        return isset( $this->unreadable[ $key ] ) ;
    }

    /**
     * Returns the key of the storage that keeps the files of a catalogue : the one it names, or the only one declared.
     *
     * @param Catalogue $catalogue The catalogue.
     *
     * @return string
     *
     * @throws InvalidArgumentException If the catalogue names a storage that is not declared, or names none while
     *                                  zero or several are declared.
     */
    public function keyOf( Catalogue $catalogue ) :string
    {
        if ( $catalogue->storage !== null )
        {
            if ( !isset( $this->storages[ $catalogue->storage ] ) )
            {
                throw new InvalidArgumentException
                (
                    isset( $this->unreadable[ $catalogue->storage ] )
                    ? sprintf( 'The catalogue "%s" names the storage "%s", which cannot be read : %s' , $catalogue->key , $catalogue->storage , $this->unreadable[ $catalogue->storage ] )
                    : sprintf( 'The catalogue "%s" names the storage "%s", which is not declared.' , $catalogue->key , $catalogue->storage )
                ) ;
            }

            return $catalogue->storage ;
        }

        if ( count( $this->storages ) === 1 )
        {
            return (string) array_key_first( $this->storages ) ;
        }

        throw new InvalidArgumentException
        (
            $this->storages === []
            ? sprintf( 'The catalogue "%s" has no storage : none is declared.' , $catalogue->key )
            : sprintf( 'The catalogue "%s" names no storage, and %d are declared : it must name one.' , $catalogue->key , count( $this->storages ) )
        ) ;
    }

    /**
     * Returns the keys of the storages, in the order of the configuration.
     *
     * @return list<string>
     */
    public function keys() :array
    {
        return array_keys( $this->storages ) ;
    }

    /**
     * Returns the room a storage keeps free, in bytes, or null when it has no guard.
     *
     * @param string $key The key of the storage.
     *
     * @return int|null
     */
    public function minFreeBytes( string $key ) :?int
    {
        return $this->minFreeBytes[ $key ] ?? null ;
    }

    /**
     * Returns the documents that could not be read, by key — a document without a key that can be read under `#n`,
     * its rank : why.
     *
     * @return array<string, string>
     */
    public function unreadable() :array
    {
        return $this->unreadable ;
    }

    /**
     * Reads a room of a storage : a number of bytes, zero or more, or null.
     *
     * @param string $owner What the room belongs to, for the messages : `the media library`, `the storage "disk"`.
     * @param string $name  The name of the room, for the messages.
     * @param mixed  $value The value.
     *
     * @return int|null
     *
     * @throws InvalidArgumentException If the value is not a number of bytes.
     */
    private static function bytes( string $owner , string $name , mixed $value ) :?int
    {
        if ( $value === null )
        {
            return null ;
        }

        if ( !is_int( $value ) || $value < 0 )
        {
            throw new InvalidArgumentException( sprintf( 'The %s of %s must be a number of bytes, zero or more.' , $name , $owner ) ) ;
        }

        return $value ;
    }

    /**
     * Builds a storage on a disk, from a directory of the configuration.
     *
     * @param string $key    The key of the storage.
     * @param mixed  $root   The directory.
     * @param string $option The key of the directory in the block, for the messages : `root` or `cache`.
     *
     * @return DiskStorage
     *
     * @throws InvalidArgumentException If the directory is not given, or cannot be used.
     */
    private static function disk( string $key , mixed $root , string $option ) :DiskStorage
    {
        if ( !is_string( $root ) || trim( $root ) === '' )
        {
            throw new InvalidArgumentException( sprintf( 'The storage "%s" must have a %s directory.' , $key , $option ) ) ;
        }

        try
        {
            return new DiskStorage( $root ) ;
        }
        catch ( DirectoryException $exception )
        {
            throw new InvalidArgumentException
            (
                sprintf( 'The %s of the storage "%s" cannot be used : %s' , $option , $key , $exception->getMessage() ) ,
                0 ,
                $exception
            ) ;
        }
    }

    /**
     * Reads a storage : its storage of originals, of copies, and its room.
     *
     * @param string       $key    The key of the storage.
     * @param array<mixed> $fields Its fields : `driver`, `root`, `cache`, `minFreeBytes`, `alertFreeBytes` ; the others
     *                             are ignored.
     *
     * @return array{0: Storage, 1: Storage|null, 2: int|null, 3: int|null}
     *
     * @throws InvalidArgumentException If the storage cannot be read.
     */
    private static function read( string $key , array $fields ) :array
    {
        $driver = $fields[ MediaStorage::DRIVER ] ?? null ;

        if ( $driver !== MediaStorageDriver::DISK )
        {
            throw new InvalidArgumentException
            (
                sprintf( 'The storage "%s" names a driver it does not know : %s.' , $key , is_string( $driver ) ? '"' . $driver . '"' : 'none' )
            ) ;
        }

        $cache = $fields[ MediaStorage::CACHE ] ?? null ;
        $owner = sprintf( 'the storage "%s"' , $key ) ;
        $min   = self::bytes( $owner , MediaStorage::MIN_FREE_BYTES   , $fields[ MediaStorage::MIN_FREE_BYTES   ] ?? null ) ;
        $alert = self::bytes( $owner , MediaStorage::ALERT_FREE_BYTES , $fields[ MediaStorage::ALERT_FREE_BYTES ] ?? null ) ;

        return
        [
            self::disk( $key , $fields[ MediaStorage::ROOT ] ?? null , MediaStorage::ROOT ) ,
            $cache === null ? null : self::disk( $key , $cache , MediaStorage::CACHE ) ,
            $min ,
            $alert ,
        ] ;
    }
}
