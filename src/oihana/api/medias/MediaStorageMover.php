<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaStorageRefusal ;
use oihana\api\medias\exceptions\MediaStorageRefusedException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\exceptions\BindException ;
use oihana\files\exceptions\StorageException ;
use oihana\files\storage\Storage ;
use oihana\files\storage\StorageInventory ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaHolderConditions ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\strings\key ;

/**
 * Moves the files of the records of a storage to another one : the files, checked, then the records, which name the
 * target from then on, then the files of the source no record holds any more.
 *
 * A record keeps the key of its storage and the hash of its file, nothing else : once it names the target, every
 * reading, every copy, the purge, find its file there. Its key, its links, its publication, its address and its
 * `modified` do not change. The copies of an image stay in the cache of the source, where the prune of the copies
 * removes them ; they are made again in the cache of the target when they are asked for.
 *
 * A record goes with every file it names, its own and those kept with it ({@see MediaCompanion}) : it names the target
 * only once the target holds them all. A media of another site has no file of its own : its picture goes, and its record
 * with it.
 *
 * The move works file by file, so that one stopped anywhere is taken up again by running it again : a record already
 * moved no longer names the source, a file already copied is not copied again. Stopped between the change of the
 * records and the erasing of the file, it leaves a file of the source no record holds : the prune of the files erases
 * it.
 *
 * ```php
 * $plan = $mover->plan( 'disk' , 'archive' , [ 'posters' ] ) ;
 *
 * if ( $plan->fits() )
 * {
 *     $done = $mover->move( 'disk' , 'archive' , [ 'posters' ] ) ;
 * }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final readonly class MediaStorageMover
{
    /**
     * Creates the move.
     *
     * @param Catalogues                       $catalogues The catalogues, to choose the records and to tell which
     *                                                     still send their new files to the source.
     * @param Storages                         $storages   The storages of the files.
     * @param CountModel&ListModel&UpdateModel $model      The model of the collection of the records.
     */
    public function __construct
    (
        private Catalogues                       $catalogues ,
        private Storages                         $storages   ,
        private CountModel&ListModel&UpdateModel $model
    )
    {
    }

    /**
     * The bind variable of the hash, when the records that still hold a file are counted.
     */
    public const string BIND_SHA256 = 'mediaStorageMoverSha256' ;

    /**
     * The bind variable of the storage, when its records are listed or counted.
     */
    public const string BIND_STORAGE = 'mediaStorageMoverStorage' ;

    /**
     * The fields a move reads of a record.
     */
    public const array FIELDS =
    [
        Schema::_KEY          => Filter::DEFAULT ,
        Schema::SHA256        => Filter::DEFAULT ,
        MediaProp::CATALOGUE  => Filter::DEFAULT ,
        MediaProp::COMPANIONS => Filter::DEFAULT ,
        MediaProp::NATURE     => Filter::DEFAULT ,
    ] ;

    /**
     * Moves the files of the records chosen, file by file : copied in the target unless it holds them already, their
     * hash read again, then the records whose files are all there changed, then the files of the source erased when no
     * record holds them there any more — unless `$keep`.
     *
     * Refused before anything is copied when the files do not fit in the target, its guard kept. The room is checked
     * again before each copy, since it may shrink meanwhile : the move stops at the first file that no longer fits,
     * and says so.
     *
     * @param string       $source     The key of the storage the files leave.
     * @param string       $target     The key of the storage they go to.
     * @param list<string> $catalogues The catalogues whose records move ; empty for every record of the source.
     * @param bool         $keep       Whether the files stay in the source too.
     * @param callable(string $sha256):void|null $progress Called after each file, moved or not.
     *
     * @return MediaStorageMove
     *
     * @throws BindException
     * @throws InvalidArgumentException     When a storage or a catalogue cannot be used.
     * @throws MediaStorageRefusedException When the files do not fit in the target ({@see MediaStorageRefusal::NO_ROOM}).
     */
    public function move( string $source , string $target , array $catalogues = [] , bool $keep = false , ?callable $progress = null ) :MediaStorageMove
    {
        [ $from , $to ] = $this->assertStorages( $source , $target ) ;

        [ $chosen , $holders , $held ] = $this->records( $source , $catalogues ) ;

        $plan = $this->report( $source , $target , $catalogues , $from , $to , $chosen , $holders , count( $held ) ) ;

        if ( !$plan->fits() )
        {
            throw new MediaStorageRefusedException
            (
                MediaStorageRefusal::NO_ROOM ,
                $target ,
                sprintf
                (
                    'The storage "%s" has %d bytes left and keeps %d free : the %d bytes to copy do not fit. Nothing is moved.' ,
                    $target ,
                    (int) $plan->free ,
                    (int) $plan->minFree ,
                    $plan->needed
                )
            ) ;
        }

        $minFree  = $this->storages->minFreeBytes( $target ) ;
        $moved    = 0 ;
        $changed  = 0 ;
        $erased   = 0 ;
        $copied   = [] ;
        $failures = [] ;
        $stopped  = false ;

        foreach ( $chosen as $sha256 => $keys )
        {
            $sha256 = (string) $sha256 ;

            try
            {
                $written = false ;

                if ( !$to->has( $sha256 ) )
                {
                    $file = $from->path( $sha256 ) ;

                    if ( $file === null )
                    {
                        $failures[] = sprintf( '%s : the source does not hold it.' , $sha256 ) ;
                        continue ;
                    }

                    if ( !$this->fitsOne( $to , $minFree , $from->size( $sha256 ) ) )
                    {
                        $stopped = true ;
                        break ;
                    }

                    $written = $to->put( $sha256 , $file ) ;
                }

                if ( !self::givesItsHash( $to , $sha256 ) )
                {
                    if ( $written )
                    {
                        $to->delete( $sha256 ) ;
                    }

                    $failures[] = sprintf( '%s : its copy in the target does not give its hash ; its records stay.' , $sha256 ) ;
                    continue ;
                }

                $moved++ ;

                $copied[ $sha256 ] = true ;
                $left              = [] ;

                foreach ( $keys as $key )
                {
                    if ( !array_all( $held[ $key ] , static fn( string $file ) :bool => isset( $copied[ $file ] ) ) )
                    {
                        continue ;
                    }

                    $this->model->update
                    ([
                        Arango::DOC   => [ MediaProp::STORAGE => $target ] ,
                        Arango::VALUE => $key ,
                        Arango::TOUCH => false ,
                    ]) ;

                    $changed++ ;

                    $left = [ ...$left , ...$held[ $key ] ] ;
                }

                foreach ( $keep ? [] : array_unique( $left ) as $file )
                {
                    if ( $this->holders( $source , $file ) === 0 && $from->delete( $file ) )
                    {
                        $erased++ ;
                    }
                }
            }
            catch ( StorageException $exception )
            {
                $failures[] = sprintf( '%s : %s' , $sha256 , $exception->getMessage() ) ;
            }
            finally
            {
                if ( $progress !== null && !$stopped )
                {
                    $progress( $sha256 ) ;
                }
            }
        }

        return new MediaStorageMove
        (
            source     : $plan->source     ,
            target     : $plan->target     ,
            catalogues : $plan->catalogues ,
            records    : $plan->records    ,
            files      : $plan->files      ,
            bytes      : $plan->bytes      ,
            present    : $plan->present    ,
            shared     : $plan->shared     ,
            needed     : $plan->needed     ,
            free       : $plan->free       ,
            minFree    : $plan->minFree    ,
            missing    : $plan->missing    ,
            senders    : $plan->senders    ,
            moved      : $moved            ,
            changed    : $changed          ,
            erased     : $erased           ,
            failures   : $failures         ,
            stopped    : $stopped
        ) ;
    }

    /**
     * Tells what a move would do, and writes nothing : the records chosen, their files and their bytes, the files the
     * target holds already, those shared with records that do not move, those the source lacks, whether the target
     * has the room, and the catalogues chosen that still send their new files to the source.
     *
     * @param string       $source     The key of the storage the files leave.
     * @param string       $target     The key of the storage they go to.
     * @param list<string> $catalogues The catalogues whose records move ; empty for every record of the source.
     *
     * @return MediaStorageMove
     *
     * @throws BindException
     * @throws InvalidArgumentException When a storage or a catalogue cannot be used.
     */
    public function plan( string $source , string $target , array $catalogues = [] ) :MediaStorageMove
    {
        [ $from , $to ] = $this->assertStorages( $source , $target ) ;

        [ $chosen , $holders , $held ] = $this->records( $source , $catalogues ) ;

        return $this->report( $source , $target , $catalogues , $from , $to , $chosen , $holders , count( $held ) ) ;
    }

    /**
     * Returns the storages of a move, once both can be used : declared and read, different, the target open.
     *
     * @return array{ 0: Storage , 1: Storage }
     *
     * @throws InvalidArgumentException When one cannot be used.
     */
    private function assertStorages( string $source , string $target ) :array
    {
        if ( $source === $target )
        {
            throw new InvalidArgumentException( sprintf( 'The files of the storage "%s" cannot move to itself : --to names another storage.' , $source ) ) ;
        }

        $from = $this->storages->get( $source ) ;
        $to   = $this->storages->get( $target ) ;

        foreach ( [ $source => $from , $target => $to ] as $key => $storage )
        {
            if ( $storage === null )
            {
                throw new InvalidArgumentException
                (
                    $this->storages->isUnreadable( (string) $key )
                    ? sprintf( 'The storage "%s" cannot be read : its files do not move.' , $key )
                    : sprintf( 'No storage has the key "%s".' , $key )
                ) ;
            }
        }

        if ( !$this->storages->isActive( $target ) )
        {
            throw new InvalidArgumentException( sprintf( 'The storage "%s" is archived : it takes no file. Restore it first.' , $target ) ) ;
        }

        /** @var Storage $from */
        /** @var Storage $to */
        return [ $from , $to ] ;
    }

    /**
     * Tells whether one more file fits in a storage, its guard kept : true when it has no guard, or does not tell the
     * room it has left.
     */
    private function fitsOne( Storage $storage , ?int $minFree , int $size ) :bool
    {
        if ( $minFree === null || !$storage instanceof StorageInventory )
        {
            return true ;
        }

        $free = $storage->freeBytes() ;

        return $free === null || $free - $size >= $minFree ;
    }

    /**
     * Reads the content of a file again, and tells whether it still gives its hash.
     *
     * @throws StorageException When the file cannot be opened.
     */
    private static function givesItsHash( Storage $storage , string $sha256 ) :bool
    {
        $stream  = $storage->open( $sha256 ) ;
        $context = hash_init( 'sha256' ) ;

        try
        {
            hash_update_stream( $context , $stream ) ;
        }
        finally
        {
            fclose( $stream ) ;
        }

        return hash_final( $context ) === $sha256 ;
    }

    /**
     * Counts the records, in the trash or not, that hold a file of a storage — their own, or one kept with it.
     *
     * @throws BindException
     */
    private function holders( string $storageKey , string $sha256 ) :int
    {
        $binds      = [] ;
        $conditions = mediaHolderConditions( $storageKey , $sha256 , $binds , self::BIND_STORAGE , self::BIND_SHA256 ) ;

        return $this->model->count( [ Arango::CONDITIONS => $conditions , Arango::BINDS => $binds ] ) ;
    }

    /**
     * Reads the records of the source that keep a file, in the trash or not : the keys of those chosen, by hash, the
     * count of every record that holds each file, and the files of each record chosen — its own, then those kept with it.
     *
     * @param list<string> $catalogues The catalogues chosen ; empty for every record.
     *
     * @return array{ 0: array<string, list<string>> , 1: array<string, int> , 2: array<string, list<string>> }
     *
     * @throws BindException
     * @throws InvalidArgumentException When a catalogue chosen is not declared.
     */
    private function records( string $source , array $catalogues ) :array
    {
        foreach ( $catalogues as $catalogue )
        {
            if ( !$this->catalogues->has( $catalogue ) )
            {
                throw new InvalidArgumentException( sprintf( 'No catalogue has the key "%s".' , $catalogue ) ) ;
            }
        }

        $binds   = [] ;
        $records = $this->model->list
        ([
            Arango::CONDITIONS   => [ equal( key( MediaProp::STORAGE , AQL::DOC ) , aqlBind( $source , $binds , self::BIND_STORAGE ) ) ] ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        $chosen  = [] ;
        $held    = [] ;
        $holders = [] ;

        foreach ( $records as $record )
        {
            if ( !is_object( $record ) )
            {
                continue ;
            }

            $key       = self::text( $record->{ Schema::_KEY         } ?? null ) ;
            $sha256    = self::text( $record->{ Schema::SHA256       } ?? null ) ;
            $catalogue = self::text( $record->{ MediaProp::CATALOGUE } ?? null ) ;

            $files     = $sha256 !== '' && self::text( $record->{ MediaProp::NATURE } ?? null ) === MediaNature::HOSTED ? [ $sha256 ] : [] ;

            foreach ( MediaCompanion::of( $record ) as $companion )
            {
                if ( !in_array( $companion->sha256 , $files , true ) )
                {
                    $files[] = $companion->sha256 ;
                }
            }

            if ( $key === '' || $files === [] )
            {
                continue ;
            }

            $isChosen = $catalogues === [] || in_array( $catalogue , $catalogues , true ) ;

            if ( $isChosen )
            {
                $held[ $key ] = $files ;
            }

            foreach ( $files as $file )
            {
                $holders[ $file ] = ( $holders[ $file ] ?? 0 ) + 1 ;

                if ( $isChosen )
                {
                    $chosen[ $file ][] = $key ;
                }
            }
        }

        return [ $chosen , $holders , $held ] ;
    }

    /**
     * Builds what a move would do from the records read.
     *
     * @param list<string>                $catalogues
     * @param array<string, list<string>> $chosen
     * @param array<string, int>          $holders
     * @param int                         $records The records chosen : one may hold several files.
     */
    private function report( string $source , string $target , array $catalogues , Storage $from , Storage $to , array $chosen , array $holders , int $records ) :MediaStorageMove
    {
        $bytes   = 0 ;
        $present = 0 ;
        $shared  = 0 ;
        $needed  = 0 ;
        $missing = [] ;

        foreach ( $chosen as $sha256 => $keys )
        {
            $sha256 = (string) $sha256 ;

            if ( ( $holders[ $sha256 ] ?? 0 ) > count( $keys ) )
            {
                $shared++ ;
            }

            if ( $to->has( $sha256 ) )
            {
                $present++ ;
                $bytes += $to->size( $sha256 ) ;
                continue ;
            }

            if ( !$from->has( $sha256 ) )
            {
                $missing[] = $sha256 ;
                continue ;
            }

            $size    = $from->size( $sha256 ) ;
            $bytes  += $size ;
            $needed += $size ;
        }

        $senders = [] ;

        foreach ( $catalogues === [] ? $this->catalogues->keys() : $catalogues as $key )
        {
            $catalogue = $this->catalogues->get( $key ) ;

            try
            {
                if ( $catalogue !== null && $this->storages->keyOf( $catalogue ) === $source )
                {
                    $senders[] = $key ;
                }
            }
            catch ( InvalidArgumentException )
            {
                // A catalogue without a storage sends nothing to the source.
            }
        }

        return new MediaStorageMove
        (
            source     : $source ,
            target     : $target ,
            catalogues : $catalogues ,
            records    : $records ,
            files      : count( $chosen ) ,
            bytes      : $bytes ,
            present    : $present ,
            shared     : $shared ,
            needed     : $needed ,
            free       : $to instanceof StorageInventory ? $to->freeBytes() : null ,
            minFree    : $this->storages->minFreeBytes( $target ) ,
            missing    : $missing ,
            senders    : $senders
        ) ;
    }

    /**
     * Returns a value when it is a string ; an empty string otherwise.
     */
    private static function text( mixed $value ) :string
    {
        return is_string( $value ) ? $value : '' ;
    }
}
