<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaStorageDriver ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\storage\DiskStorage ;
use oihana\files\storage\Storage ;

/**
 * The register of the storages of the media library : where the files of each catalogue are kept.
 *
 * A storage is declared in the configuration, beside the catalogues, and built once :
 *
 * ```toml
 * [[medias.storages]]
 * key    = "disk"
 * driver = "disk"
 * root   = "/srv/library/storage"
 * ```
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
     * @param array<string, Storage> $storages The storages, by key, in the order of the configuration.
     *
     * @throws InvalidArgumentException If a key cannot be read.
     */
    public function __construct( array $storages = [] )
    {
        foreach ( array_keys( $storages ) as $key )
        {
            if ( preg_match( Catalogue::KEY_PATTERN , (string) $key ) !== 1 )
            {
                throw new InvalidArgumentException( sprintf( 'The key of a storage must match %s, "%s" given.' , Catalogue::KEY_PATTERN , $key ) ) ;
            }
        }

        $this->storages = $storages ;
    }

    /**
     * The keys a block of the configuration may hold.
     */
    private const array KEYS =
    [
        MediaConfig::DRIVER ,
        MediaConfig::KEY    ,
        MediaConfig::ROOT   ,
    ] ;

    /**
     * The storages, by key.
     *
     * @var array<string, Storage>
     */
    private array $storages ;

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
     * Creates the register from the `[medias]` section of the configuration.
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

        $storages = [] ;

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

            $storages[ $key ] = self::build( $key , $definition ) ;
        }

        return new Storages( $storages ) ;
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
                    sprintf( 'The catalogue "%s" names the storage "%s", which is not declared.' , $catalogue->key , $catalogue->storage )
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
     * Builds the storage of one block of the configuration.
     *
     * @param string       $key        The key of the storage.
     * @param array<mixed> $definition The block.
     *
     * @return Storage
     *
     * @throws InvalidArgumentException If the block cannot be read.
     */
    private static function build( string $key , array $definition ) :Storage
    {
        $unknown = array_diff( array_map( strval( ... ) , array_keys( $definition ) ) , self::KEYS ) ;

        if ( $unknown !== [] )
        {
            throw new InvalidArgumentException( sprintf( 'The storage "%s" has keys it does not know : %s.' , $key , implode( ', ' , $unknown ) ) ) ;
        }

        $driver = $definition[ MediaConfig::DRIVER ] ?? null ;

        if ( $driver !== MediaStorageDriver::DISK )
        {
            throw new InvalidArgumentException
            (
                sprintf( 'The storage "%s" names a driver it does not know : %s.' , $key , is_string( $driver ) ? '"' . $driver . '"' : 'none' )
            ) ;
        }

        $root = $definition[ MediaConfig::ROOT ] ?? null ;

        if ( !is_string( $root ) || trim( $root ) === '' )
        {
            throw new InvalidArgumentException( sprintf( 'The storage "%s" must have a root directory.' , $key ) ) ;
        }

        try
        {
            return new DiskStorage( $root ) ;
        }
        catch ( DirectoryException $exception )
        {
            throw new InvalidArgumentException
            (
                sprintf( 'The root of the storage "%s" cannot be used : %s' , $key , $exception->getMessage() ) ,
                0 ,
                $exception
            ) ;
        }
    }
}
