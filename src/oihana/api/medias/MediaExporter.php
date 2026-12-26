<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;
use JsonException ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use oihana\api\medias\enums\MediaLinkField ;
use oihana\api\medias\enums\MediaManifest ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\files\archive\zip\ZipStream ;
use oihana\files\exceptions\DirectoryException ;
use oihana\files\exceptions\FileException ;
use oihana\files\exceptions\StorageException ;
use oihana\files\storage\Storage ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaDocumentFields ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\in ;
use function oihana\core\strings\key ;
use function oihana\files\writeFileAtomic ;

/**
 * The media of a catalogue, written in one archive another instance reads : the files, and what the records tell of them.
 *
 * | Carried                                                                        | Left                                          |
 * | :--                                                                            | :--                                           |
 * | the file, its picture, its subtitles                                           | the copies of an image : they are made there  |
 * | the fields of {@see self::FIELDS} : its name, its rights, what is told of it   | its key, its dates, who sent it or owns it    |
 * | its folder, by the names that lead to it                                       | the shares, the share links, the journal      |
 * | whether it is published                                                        | the trash, the closed folders                 |
 * | the resources that use it, when their type tells what names them everywhere    | the other uses : they are counted             |
 *
 * The archive is a ZIP : its description, {@see MediaManifest::FILE}, then each file once, named by its hash, in
 * {@see MediaManifest::FILES}. It weighs 4 GiB at most : a catalogue that weighs more goes folder by folder.
 *
 * Nothing is written while a file is missing : an archive is whole, or is not there. It is never written over another file,
 * and only the account that writes it reads it : it holds the originals, with all a photo tells of itself.
 *
 * ```php
 * $export = $exporter->export( 'posters' , '/srv/api/exports/posters.zip' ) ;
 *
 * $export->medias  ; // 40
 * $export->trashed ; // 3 : left in the trash
 *
 * $exporter->export( 'posters' , '/srv/api/exports/summer.zip' , '9001' ) ; // a folder, with all it holds
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaExporter
{
    /**
     * Creates the way out of the media of a catalogue.
     *
     * @param Catalogues                    $catalogues  The register of the catalogues.
     * @param ListModel                     $medias      The model of the records of the media.
     * @param ListModel                     $folders     The model of the folders.
     * @param Storages                      $storages    The storages of the media.
     * @param MediaAttacher|null            $attacher    The links between the media and the resources ; null carries none.
     * @param MediaResources|null           $resources   The register of the types of resource, to read what names a resource.
     * @param MediaResourceIdentifiers|null $identifiers What names a resource in every instance.
     */
    public function __construct
    (
        private Catalogues                $catalogues ,
        private ListModel                 $medias ,
        private ListModel                 $folders ,
        private Storages                  $storages ,
        private ?MediaAttacher            $attacher    = null ,
        private ?MediaResources           $resources   = null ,
        private ?MediaResourceIdentifiers $identifiers = null
    )
    {
    }

    /**
     * The bind variable of the catalogue, when its media or its folders are read.
     */
    public const string BIND_CATALOGUE = 'mediaExporterCatalogue' ;

    /**
     * The bind variable of the folder, when its media are read.
     */
    public const string BIND_FOLDER = 'mediaExporterFolder' ;

    /**
     * The fields of a record the archive carries, as they are written. One that tells nothing is left out.
     */
    public const array FIELDS =
    [
        Schema::ALTERNATE_NAME   ,
        Schema::CAPTION          ,
        Schema::CONTENT_LOCATION ,
        Schema::COPYRIGHT_HOLDER ,
        Schema::CREDIT_TEXT      ,
        Schema::DATE_CREATED     ,
        Schema::DESCRIPTION      ,
        Schema::DURATION         ,
        Schema::EMBED_URL        ,
        Schema::ENCODING_FORMAT  ,
        Schema::EXIF_DATA        ,
        Schema::EXPIRES          ,
        Schema::HEIGHT           ,
        Schema::IN_LANGUAGE      ,
        Schema::KEYWORDS         ,
        Schema::LICENSE          ,
        Schema::NAME             ,
        Schema::NUMBER_OF_PAGES  ,
        Schema::SHA256           ,
        Schema::WIDTH            ,
        MediaProp::NATURE        ,
        MediaProp::PEAKS         ,
        MediaProp::PROVENANCE    ,
        MediaProp::SOURCE        ,
    ] ;

    /**
     * The fields of a folder read.
     */
    public const array FOLDER_FIELDS =
    [
        Schema::_KEY         => Filter::DEFAULT ,
        Schema::DESCRIPTION  => Filter::DEFAULT ,
        Schema::NAME         => Filter::DEFAULT ,
        MediaProp::ANCESTORS => Filter::DEFAULT ,
        MediaProp::CLOSED_IN => Filter::DEFAULT ,
        MediaProp::COLOR     => Filter::DEFAULT ,
    ] ;

    /**
     * The options of the JSON of the description : indented, slashes and accents as they are, an error thrown.
     */
    public const int JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ;

    /**
     * The permissions of the archive : only the account that writes it reads it.
     */
    public const int PERMISSIONS = 0600 ;

    /**
     * The fields of a record read besides {@see self::FIELDS} : they decide, and are not carried as they are.
     */
    public const array RECORD_FIELDS =
    [
        Schema::_KEY           ,
        Schema::DATE_PUBLISHED ,
        Schema::IS_PART_OF     ,
        MediaProp::CLOSED_IN   ,
        MediaProp::COMPANIONS  ,
        MediaProp::STORAGE     ,
        MediaProp::TRASHED     ,
    ] ;

    /**
     * The version of the description.
     */
    public const int VERSION = 1 ;

    /**
     * The stream that holds the description while the archive is written : in memory, then on the disk when it is large.
     */
    private const string MEMORY = 'php://temp' ;

    /**
     * Writes the media of a catalogue, or of one of its folders, in an archive.
     *
     * @param string      $catalogue The key of the catalogue.
     * @param string      $file      The path of the archive : no file may be there.
     * @param string|null $folder    The key of a folder : only what it holds is written, at any depth ; null for the whole
     *                               catalogue. Its path is kept, so that it finds its place back.
     *
     * @return MediaExport What the archive holds, and what stayed out of it.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DirectoryException          When the directory of the archive cannot be used.
     * @throws FileException               When a file is missing or changes while it is read, the archive would weigh more
     *                                     than a ZIP can, a file is already there, or the archive cannot be written.
     * @throws InvalidArgumentException    When the catalogue is not there, or the folder is not one of its open folders.
     * @throws JsonException               When a record cannot be written as JSON.
     * @throws NotFoundExceptionInterface
     * @throws StorageException            When a file cannot be read.
     */
    public function export( string $catalogue , string $file , ?string $folder = null ) :MediaExport
    {
        if ( !$this->catalogues->has( $catalogue ) )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" is not there.' , $catalogue ) ) ;
        }

        if ( file_exists( $file ) )
        {
            throw new FileException( sprintf( 'The file "%s" is already there : name another one.' , $file ) ) ;
        }

        $folders = $this->folders( $catalogue , $folder ) ;
        $records = $this->records( $catalogue , $folder ) ;
        $kept    = [] ;
        $closed  = 0 ;
        $remote  = 0 ;
        $trashed = 0 ;

        foreach ( $records as $record )
        {
            match ( true )
            {
                ( $record->{ MediaProp::TRASHED   } ?? null ) !== null            => $trashed++ ,
                ( $record->{ MediaProp::CLOSED_IN } ?? null ) !== null            => $closed++ ,
                self::text( $record , MediaProp::NATURE ) === MediaNature::REMOTE => $remote++ ,
                default                                                           => $kept[ self::text( $record , Schema::_KEY ) ] = $record ,
            } ;
        }

        [ $usages , $used , $unidentified ] = $this->usages( array_map( strval( ... ) , array_keys( $kept ) ) ) ;

        $medias   = [] ;
        $contents = [] ;

        foreach ( $kept as $key => $record )
        {
            $contents += $this->contents( $record ) ;
            $medias[]  = self::describe( $record , $folders , $usages[ $key ] ?? [] ) ;
        }

        $manifest = json_encode
        (
            [
                MediaManifest::VERSION   => self::VERSION ,
                MediaManifest::CATALOGUE => $catalogue ,
                MediaManifest::FOLDERS   => array_values( $folders ) ,
                MediaManifest::MEDIAS    => $medias ,
            ] ,
            self::JSON
        )
        . PHP_EOL ;

        writeFileAtomic( $file , self::zip( $manifest , $contents )->chunks() , self::PERMISSIONS ) ;

        return new MediaExport
        (
            file         : $file ,
            bytes        : (int) filesize( $file ) ,
            medias       : count( $medias ) ,
            folders      : count( $folders ) ,
            files        : count( $contents ) ,
            usages       : $used ,
            closed       : $closed ,
            remote       : $remote ,
            trashed      : $trashed ,
            unidentified : $unidentified
        ) ;
    }

    /**
     * Returns the keys of the folders that lead to a media or a folder, from the root.
     *
     * @return list<string>
     */
    private static function ancestorsOf( object $document ) :array
    {
        $ancestors = $document->{ MediaProp::ANCESTORS } ?? null ;

        return is_array( $ancestors ) ? array_values( array_filter( $ancestors , is_string( ... ) ) ) : [] ;
    }

    /**
     * Returns the files a record holds — its own, its picture, its subtitles —, once each is found : a media of another site
     * may have none.
     *
     * @param object $record The record.
     *
     * @return array<string, array{0: Storage, 1: int}> The storage and the size of each, by hash.
     *
     * @throws FileException    When a file is missing.
     * @throws StorageException When a size cannot be read.
     */
    private function contents( object $record ) :array
    {
        $key     = self::text( $record , Schema::_KEY ) ;
        $storage = $this->storages->get( self::text( $record , MediaProp::STORAGE ) ) ;
        $hashes  = array_map( static fn( MediaCompanion $companion ) :string => $companion->sha256 , MediaCompanion::of( $record ) ) ;

        if ( self::text( $record , MediaProp::NATURE ) === MediaNature::HOSTED )
        {
            $hashes[] = self::text( $record , Schema::SHA256 ) ;
        }

        $contents = [] ;

        foreach ( $hashes as $sha256 )
        {
            if ( $storage === null || $sha256 === Char::EMPTY || !$storage->has( $sha256 ) )
            {
                throw new FileException( sprintf( 'A file of the media "%s" is missing — "%s" : nothing is written.' , $key , $sha256 ) ) ;
            }

            $contents[ $sha256 ] = [ $storage , $storage->size( $sha256 ) ] ;
        }

        return $contents ;
    }

    /**
     * Returns what the archive tells of a media.
     *
     * @param object                                  $record  Its record.
     * @param array<array-key, array<string, mixed>> $folders The folders, by key.
     * @param list<array<string, int|string>>         $usages  Where it is used.
     *
     * @return array<string, mixed>
     */
    private static function describe( object $record , array $folders , array $usages ) :array
    {
        $companions = array_map( static fn( MediaCompanion $companion ) :array => $companion->toArray() , MediaCompanion::of( $record ) ) ;
        $path       = $folders[ self::text( $record , Schema::IS_PART_OF ) ][ MediaManifest::PATH ] ?? null ;
        $published  = self::text( $record , Schema::DATE_PUBLISHED ) !== Char::EMPTY ;

        return self::told
        ([
            ...array_intersect_key( mediaDocumentFields( $record ) , array_flip( self::FIELDS ) ) ,
            MediaManifest::FOLDER    => $path ,
            MediaManifest::PUBLISHED => $published ? true : null ,
            MediaManifest::USAGES    => $usages ,
            MediaProp::COMPANIONS    => $companions ,
        ]) ;
    }

    /**
     * Returns the key of an end of a link.
     */
    private static function endOf( object $link , string $end ) :string
    {
        $id    = self::text( $link , $end ) ;
        $slash = strrpos( $id , Char::SLASH ) ;

        return $slash === false ? $id : substr( $id , $slash + 1 ) ;
    }

    /**
     * Returns the open folders of a catalogue, or a folder with those that lead to it and those it holds : a parent always
     * comes before what it holds.
     *
     * @param string      $catalogue The key of the catalogue.
     * @param string|null $folder    The key of the folder ; null for all of them.
     *
     * @return array<array-key, array<string, mixed>> The path of each, and its description, by key.
     *
     * @throws BindException
     * @throws InvalidArgumentException When the folder is not one of the open folders of the catalogue.
     */
    private function folders( string $catalogue , ?string $folder ) :array
    {
        $binds = [] ;
        $open  = [] ;

        $documents = $this->folders->list
        ([
            Arango::CONDITIONS   => [ equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $catalogue , $binds , self::BIND_CATALOGUE ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FOLDER_FIELDS ,
        ]) ;

        foreach ( $documents as $document )
        {
            if ( is_object( $document ) && ( $document->{ MediaProp::CLOSED_IN } ?? null ) === null )
            {
                $open[ self::text( $document , Schema::_KEY ) ] = $document ;
            }
        }

        if ( $folder !== null && !isset( $open[ $folder ] ) )
        {
            throw new InvalidArgumentException( sprintf( 'The catalogue "%s" has no open folder "%s".' , $catalogue , $folder ) ) ;
        }

        $above   = $folder === null ? [] : self::ancestorsOf( $open[ $folder ] ) ;
        $folders = [] ;

        foreach ( $open as $key => $document )
        {
            $key       = (string) $key ;
            $ancestors = self::ancestorsOf( $document ) ;

            if ( $folder !== null && $key !== $folder && !in_array( $folder , $ancestors , true ) && !in_array( $key , $above , true ) )
            {
                continue ;
            }

            $folders[ $key ] = self::told
            ([
                MediaManifest::PATH => array_map( static fn( string $step ) :string => self::text( $open[ $step ] ?? null , Schema::NAME ) , [ ...$ancestors , $key ] ) ,
                Schema::DESCRIPTION => $document->{ Schema::DESCRIPTION } ?? null ,
                MediaProp::COLOR    => $document->{ MediaProp::COLOR } ?? null ,
            ]) ;
        }

        uasort( $folders , static fn( array $a , array $b ) :int => $a[ MediaManifest::PATH ] <=> $b[ MediaManifest::PATH ] ) ;

        return $folders ;
    }

    /**
     * Returns the records of a catalogue, or those a folder holds, the trash and the closed folders included : they are
     * counted.
     *
     * @return list<object>
     *
     * @throws BindException
     */
    private function records( string $catalogue , ?string $folder ) :array
    {
        $binds      = [] ;
        $conditions = [ equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $catalogue , $binds , self::BIND_CATALOGUE ) ) ] ;

        if ( $folder !== null )
        {
            $conditions[] = in( aqlBind( $folder , $binds , self::BIND_FOLDER ) , key( MediaProp::ANCESTORS , AQL::DOC ) ) ;
        }

        return array_values( array_filter
        (
            $this->medias->list
            ([
                Arango::CONDITIONS   => $conditions ,
                Arango::BINDS        => $binds ,
                Arango::QUERY_FIELDS => array_fill_keys( [ ...self::RECORD_FIELDS , ...self::FIELDS ] , Filter::DEFAULT ) ,
            ]) ,
            is_object( ... )
        )) ;
    }

    /**
     * Returns a field of a document, as a text ; empty when it is none.
     */
    private static function text( ?object $document , string $field ) :string
    {
        $value = $document->{ $field } ?? null ;

        return is_string( $value ) ? $value : Char::EMPTY ;
    }

    /**
     * Returns the fields that tell something, in alphabetical order.
     *
     * @param array<string, mixed> $fields The fields.
     *
     * @return array<string, mixed>
     */
    private static function told( array $fields ) :array
    {
        $fields = array_filter( $fields , static fn( mixed $value ) :bool => $value !== null && $value !== Char::EMPTY && $value !== [] ) ;

        ksort( $fields ) ;

        return $fields ;
    }

    /**
     * Returns where the media are used, by a resource its type names in every instance.
     *
     * @param list<string> $medias The keys of the media.
     *
     * @return array{0: array<array-key, list<array<string, int|string>>>, 1: int, 2: int} The uses by media, in the order of
     *                                                                                     their places ; how many there are ;
     *                                                                                     how many are left.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function usages( array $medias ) :array
    {
        $links = [] ;

        foreach ( $this->attacher?->uses( $medias ) ?? [] as $link )
        {
            $links[ self::text( $link , Schema::ADDITIONAL_TYPE ) ][ self::endOf( $link , Schema::_FROM ) ][] = $link ;
        }

        $usages = [] ;
        $used   = 0 ;
        $left   = 0 ;

        foreach ( $links as $type => $linked )
        {
            $resource = $this->resources?->get( $type ) ;
            $named    = $resource === null ? [] : ( $this->identifiers?->of( $resource , array_map( strval( ... ) , array_keys( $linked ) ) ) ?? [] ) ;

            foreach ( $linked as $key => $uses )
            {
                if ( !isset( $named[ $key ] ) )
                {
                    $left += count( $uses ) ;
                    continue ;
                }

                foreach ( $uses as $use )
                {
                    $position = $use->{ MediaLinkField::POSITION } ?? null ;

                    $usages[ self::endOf( $use , Schema::_TO ) ][] =
                    [
                        MediaManifest::RESOURCE   => $type ,
                        MediaManifest::PROPERTY   => self::text( $use , MediaLinkField::PROPERTY ) ,
                        MediaManifest::IDENTIFIER => $named[ $key ] ,
                        MediaManifest::POSITION   => is_int( $position ) ? $position : 0 ,
                    ] ;

                    $used++ ;
                }
            }
        }

        return [ $usages , $used , $left ] ;
    }

    /**
     * Returns the archive : its description first, then the files.
     *
     * @param string                                   $manifest The description.
     * @param array<string, array{0: Storage, 1: int}> $contents The storage and the size of each file, by hash.
     *
     * @throws FileException When the archive would weigh more than a ZIP can.
     */
    private static function zip( string $manifest , array $contents ) :ZipStream
    {
        $zip = new ZipStream() ;

        $describe = static function() use ( $manifest ) :mixed
        {
            $stream = fopen( self::MEMORY , 'w+b' ) ;

            if ( $stream !== false )
            {
                fwrite( $stream , $manifest ) ;
                rewind( $stream ) ;
            }

            return $stream ;
        } ;

        try
        {
            $zip->addFile( MediaManifest::FILE , $describe , strlen( $manifest ) ) ;

            foreach ( $contents as $sha256 => [ $storage , $size ] )
            {
                $zip->addFile( MediaManifest::FILES . Char::SLASH . $sha256 , static fn() :mixed => $storage->open( (string) $sha256 ) , $size ) ;
            }
        }
        catch ( FileException $exception )
        {
            throw new FileException( 'The archive would weigh more than a ZIP can : write the catalogue folder by folder.' , previous : $exception ) ;
        }

        return $zip ;
    }
}
