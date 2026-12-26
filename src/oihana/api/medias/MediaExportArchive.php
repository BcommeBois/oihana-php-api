<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;
use JsonException ;
use ZipArchive ;

use oihana\api\medias\enums\MediaManifest ;
use oihana\api\medias\enums\MediaProp ;
use oihana\enums\Char ;
use oihana\enums\HashAlgorithm ;
use oihana\files\exceptions\FileException ;

use org\schema\constants\Schema ;

use function oihana\files\assertFile ;
use function oihana\files\formatFileSize ;

/**
 * An archive of the media of a catalogue ({@see MediaExporter}), opened to be read. Its description is read and checked at
 * once ; its files are read one at a time, whatever their weight.
 *
 * Nothing but the description and the files it names is read, and no name written in the archive makes a path : an archive
 * can write nowhere by itself. A file that does not give its hash back is refused.
 *
 * ```php
 * $archive = MediaExportArchive::open( '/srv/api/exports/posters.zip' ) ;
 *
 * $archive->catalogue ; // 'posters'
 * $archive->folders   ; // [ [ 'path' => [ 'Shows' ] , 'description' => null , 'color' => '#1565C0' ] , … ]
 * $archive->entries   ; // the media, as MediaExportEntry
 *
 * $archive->extract( $archive->entries[ 0 ]->sha256 , '/tmp/import/file' ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaExportArchive
{
    /**
     * Opens an archive.
     *
     * @param ZipArchive             $zip       The archive.
     * @param string                 $catalogue The key of the catalogue its media come from.
     * @param list<array{path: list<string>, description: string|null, color: string|null}> $folders
     *                                          Its folders, a parent before what it holds.
     * @param list<MediaExportEntry> $entries   Its media.
     */
    private function __construct
    (
        private ZipArchive $zip ,
        public string      $catalogue ,
        public array       $folders ,
        public array       $entries
    )
    {
    }

    /**
     * The bytes read at once from a file.
     */
    public const int CHUNK = 65536 ;

    /**
     * The heaviest description read, in bytes : 64 MiB.
     */
    public const int MAX_MANIFEST = 67108864 ;

    /**
     * The entry of `ZipArchive::statName()` that tells the size of a file, in bytes.
     */
    private const string SIZE = 'size' ;

    /**
     * Writes a file of the archive.
     *
     * @param string $sha256 The hash that names it.
     * @param string $target The path to write.
     *
     * @return void
     *
     * @throws FileException When the archive does not hold it, it does not give its hash back, or it cannot be written.
     */
    public function extract( string $sha256 , string $target ) :void
    {
        $name   = MediaManifest::FILES . Char::SLASH . $sha256 ;
        $size   = $this->zip->statName( $name )[ self::SIZE ] ?? null ;
        $source = $size === null ? false : $this->zip->getStream( $name ) ;

        if ( $source === false )
        {
            throw new FileException( sprintf( 'The archive does not hold the file "%s", or it cannot be read.' , $sha256 ) ) ;
        }

        $written = @fopen( $target , 'wb' ) ;

        if ( $written === false )
        {
            fclose( $source ) ;

            throw new FileException( sprintf( 'The file "%s" cannot be written.' , $target ) ) ;
        }

        try
        {
            $hash = hash_init( HashAlgorithm::SHA256 ) ;
            $read = 0 ;

            // A damaged file is told by its hash : what the reading says of it, a warning, is not needed.

            while ( ( $chunk = @fread( $source , self::CHUNK ) ) !== false && $chunk !== Char::EMPTY )
            {
                $read += strlen( $chunk ) ;

                if ( $read > $size )
                {
                    break ;
                }

                hash_update( $hash , $chunk ) ;

                if ( @fwrite( $written , $chunk ) !== strlen( $chunk ) )
                {
                    throw new FileException( sprintf( 'The file "%s" cannot be written.' , $target ) ) ;
                }
            }
        }
        finally
        {
            fclose( $source ) ;
            fclose( $written ) ;
        }

        if ( $read !== $size || hash_final( $hash ) !== $sha256 )
        {
            throw new FileException( sprintf( 'The file "%s" of the archive is damaged.' , $sha256 ) ) ;
        }
    }

    /**
     * Opens an archive, and reads its description.
     *
     * @param string $file The path of the archive.
     *
     * @return self
     *
     * @throws FileException When the file is no archive of a catalogue, its description cannot be read, or a file it names is
     *                       missing.
     */
    public static function open( string $file ) :self
    {
        assertFile( $file ) ;

        $zip = new ZipArchive() ;

        // @-suppressed : what is wrong with the file is told below.

        if ( @$zip->open( $file , ZipArchive::RDONLY ) !== true )
        {
            throw new FileException( sprintf( 'The file "%s" is not an archive.' , $file ) ) ;
        }

        $bytes = $zip->statName( MediaManifest::FILE )[ self::SIZE ] ?? null ;

        if ( $bytes === null )
        {
            throw new FileException( sprintf( 'The file "%s" is not the archive of a catalogue : it has no "%s".' , $file , MediaManifest::FILE ) ) ;
        }

        if ( $bytes > self::MAX_MANIFEST )
        {
            throw new FileException( sprintf( 'The description of the archive weighs %s, %s at most is read.' , formatFileSize( $bytes ) , formatFileSize( self::MAX_MANIFEST ) ) ) ;
        }

        try
        {
            $manifest = json_decode( (string) $zip->getFromName( MediaManifest::FILE ) , true , flags : JSON_THROW_ON_ERROR ) ;
            $manifest = is_array( $manifest ) ? $manifest : [] ;
            $version  = $manifest[ MediaManifest::VERSION ] ?? null ;

            if ( $version !== MediaExporter::VERSION )
            {
                throw new InvalidArgumentException( sprintf( 'it is of the version %s, and this one reads the version %d.' , is_int( $version ) ? $version : 'unknown' , MediaExporter::VERSION ) ) ;
            }

            $catalogue = $manifest[ MediaManifest::CATALOGUE ] ?? null ;

            if ( !is_string( $catalogue ) || preg_match( Catalogue::KEY_PATTERN , $catalogue ) !== 1 )
            {
                throw new InvalidArgumentException( 'it names no catalogue.' ) ;
            }

            $folders = array_map( self::folder( ... ) , self::rows( $manifest , MediaManifest::FOLDERS ) ) ;
            $entries = array_map( static fn( array $media ) :MediaExportEntry => new MediaExportEntry( $media ) , self::rows( $manifest , MediaManifest::MEDIAS ) ) ;

            foreach ( $entries as $entry )
            {
                $hashes = [ $entry->sha256 , ...array_map( static fn( MediaCompanion $companion ) :string => $companion->sha256 , $entry->companions ) ] ;

                foreach ( array_filter( $hashes , static fn( string $hash ) :bool => $hash !== Char::EMPTY ) as $hash )
                {
                    if ( $zip->locateName( MediaManifest::FILES . Char::SLASH . $hash ) === false )
                    {
                        throw new InvalidArgumentException( sprintf( 'it names the file "%s", which is missing.' , $hash ) ) ;
                    }
                }
            }
        }
        catch ( InvalidArgumentException | JsonException $exception )
        {
            throw new FileException( sprintf( 'The description of the archive "%s" cannot be used : %s' , $file , $exception->getMessage() ) , previous : $exception ) ;
        }

        return new self( $zip , $catalogue , $folders , $entries ) ;
    }

    /**
     * Reads what the description tells of a folder. An archive written before the folders had a color tells none.
     *
     * @param array<array-key, mixed> $folder
     *
     * @return array{path: list<string>, description: string|null, color: string|null}
     *
     * @throws InvalidArgumentException
     */
    private static function folder( array $folder ) :array
    {
        $color       = $folder[ MediaProp::COLOR ] ?? null ;
        $description = $folder[ Schema::DESCRIPTION ] ?? null ;
        $path        = MediaExportEntry::path( $folder[ MediaManifest::PATH ] ?? null ) ;

        if
        (
            $path === []
            || ( $description !== null && !is_string( $description ) )
            || ( $color !== null && ( !is_string( $color ) || preg_match( Catalogue::COLOR_PATTERN , $color ) !== 1 ) )
        )
        {
            throw new InvalidArgumentException( 'it holds a folder that cannot be read.' ) ;
        }

        return [ MediaManifest::PATH => $path , Schema::DESCRIPTION => $description , MediaProp::COLOR => $color ] ;
    }

    /**
     * Reads a list of tables of the description.
     *
     * @param array<array-key, mixed> $manifest
     *
     * @return list<array<array-key, mixed>>
     *
     * @throws InvalidArgumentException
     */
    private static function rows( array $manifest , string $name ) :array
    {
        $value = $manifest[ $name ] ?? null ;
        $rows  = is_array( $value ) ? array_filter( $value , is_array( ... ) ) : [] ;

        return $rows === $value && array_is_list( $rows ) ? $rows : throw new InvalidArgumentException( sprintf( 'its "%s" are no list.' , $name ) ) ;
    }
}
