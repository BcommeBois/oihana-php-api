<?php

namespace oihana\api\medias ;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\core\date\DateFormat ;
use oihana\exceptions\BindException;
use oihana\files\exceptions\StorageException ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaHolderConditions ;
use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\lessThanOrEqual ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\date\formatDateTime ;
use function oihana\core\date\now ;
use function oihana\core\strings\key ;

/**
 * The way out of the media library : it removes a record from the trash for good, then its file when no record holds
 * it any more.
 *
 * A file is stored under its hash ({@see MediaRecorder}) : two records may hold the same file — two catalogues on the
 * same storage, or a catalogue that allows duplicates. The file is erased only once the last record that holds it is
 * gone, whether that record is in the trash or not. The files kept with the media ({@see MediaCompanion}) go the same way,
 * those of a media of another site too.
 *
 * The links of the media to the resources go first ({@see MediaAttacher::detachMedia()}), when the way out has them ;
 * the record second, the file last : a failure between them leaves a file without a record, which a diagnosis finds
 * and nobody loses, never a record without its file.
 *
 * ```php
 * $purger = new MediaPurger( $catalogues , $storages , $model ) ;
 *
 * foreach ( $purger->expired() as $media )
 * {
 *     $purger->purge( $media ) ;
 * }
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final class MediaPurger
{
    /**
     * Creates the way out.
     *
     * @param Catalogues                         $catalogues The catalogues, which say how long their trash keeps a media
     *                                                       thrown away before its day of purge was written.
     * @param Storages                           $storages   The storages of the catalogues.
     * @param CountModel&DeleteModel&ListModel   $model      The model of the collection of the records.
     * @param callable():string|null             $clock      Returns the current date, as `now()` writes it ; `now()` when null.
     * @param MediaAttacher|null                 $attacher   The links of the media to the resources, removed with a media.
     */
    public function __construct
    (
        private readonly Catalogues                       $catalogues ,
        private readonly Storages                         $storages   ,
        private readonly CountModel&DeleteModel&ListModel $model      ,
        ?callable                                         $clock    = null ,
        private readonly ?MediaAttacher                   $attacher = null
    )
    {
        $this->clock = $clock ;
    }

    /**
     * The bind variable of the catalogue, when the expired records are looked for.
     */
    public const string BIND_CATALOGUE = 'mediaPurgerCatalogue' ;

    /**
     * The bind variable of the date before which a record in the trash has expired.
     */
    public const string BIND_CUTOFF = 'mediaPurgerCutoff' ;

    /**
     * The bind variable of the current day, against which the day written on a record of the trash is compared.
     */
    public const string BIND_NOW = 'mediaPurgerNow' ;

    /**
     * The bind variable of the hash, when the records that still hold a file are counted.
     */
    public const string BIND_SHA256 = 'mediaPurgerSha256' ;

    /**
     * The bind variable of the storage, when the records that still hold a file are counted.
     */
    public const string BIND_STORAGE = 'mediaPurgerStorage' ;

    /**
     * The fields a purge reads — the storage among them, which no reading of the API returns.
     */
    public const array FIELDS =
    [
        Schema::_KEY          => Filter::DEFAULT  ,
        Schema::NAME          => Filter::DEFAULT  ,
        Schema::SHA256        => Filter::DEFAULT  ,
        MediaProp::CATALOGUE  => Filter::DEFAULT  ,
        MediaProp::COMPANIONS => Filter::DEFAULT  ,
        MediaProp::NATURE     => Filter::DEFAULT  ,
        MediaProp::STORAGE    => Filter::DEFAULT  ,
        MediaProp::TRASHED    => Filter::DATETIME ,
    ] ;

    /**
     * The injected clock, if any.
     *
     * @var callable():string|null
     */
    private $clock ;

    /**
     * Returns the records whose time in the trash is over.
     *
     * 1. A record carries the day it will be purged, `purgeDate`, written when it went to the trash : it is returned
     *    once that day is past, whatever its catalogue keeps today — one query, for every catalogue.
     * 2. A record thrown away before that day was written has none : it is returned as before, thrown away for more
     *    days than its catalogue keeps them today — one query for each catalogue of the register. A record of a
     *    catalogue no longer declared is then never returned : nobody knows how long to keep it.
     *
     * @param int|null $limit The most records each query returns ; null for all of them.
     *
     * @return list<object> The records, with the fields of {@see self::FIELDS}.
     *
     * @throws BindException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     */
    public function expired( ?int $limit = null ) :array
    {
        $now     = $this->clock !== null ? ( $this->clock )() : now() ;
        $expired = [] ;
        $binds   = [] ;

        $this->collect
        (
            [
                mediaTrashCondition( true ) ,
                notEqual( key( MediaProp::PURGE_DATE , AQL::DOC ) , AQL::NULL ) ,
                lessThanOrEqual
                (
                    key( MediaProp::PURGE_DATE , AQL::DOC ) ,
                    aqlBind( formatDateTime( $now , format : DateFormat::ZULU ) , $binds , self::BIND_NOW )
                ) ,
            ] ,
            $binds ,
            $limit ,
            $expired
        ) ;

        foreach ( $this->catalogues->keys() as $key )
        {
            $catalogue = $this->catalogues->get( $key ) ;

            if ( $catalogue === null )
            {
                continue ;
            }

            $binds = [] ;

            $this->collect
            (
                [
                    equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $key , $binds , self::BIND_CATALOGUE ) ) ,
                    mediaTrashCondition( true ) ,
                    equal( key( MediaProp::PURGE_DATE , AQL::DOC ) , AQL::NULL ) ,
                    lessThanOrEqual
                    (
                        key( MediaProp::TRASHED , AQL::DOC ) ,
                        aqlBind( formatDateTime( $now . ' -' . $catalogue->trashDays . ' days' ) , $binds , self::BIND_CUTOFF )
                    ) ,
                ] ,
                $binds ,
                $limit ,
                $expired
            ) ;
        }

        return $expired ;
    }

    /**
     * Removes the links of a record, the record for good, then its file and those kept with it, each when no other record
     * holds it.
     *
     * @param object $media The record, with the fields of {@see self::FIELDS}.
     *
     * @return bool True when the file of the media was erased too ; false when another record still holds it, or the API
     *              does not keep it. The files kept with the media do not change the answer.
     *
     * @throws BindException
     * @throws StorageException When a file cannot be erased.
     */
    public function purge( object $media ) :bool
    {
        $text = static fn( string $property ) :?string => is_string( $media->{ $property } ?? null ) && $media->{ $property } !== '' ? $media->{ $property } : null ;

        $key        = $text( Schema::_KEY       ) ;
        $sha256     = $text( Schema::SHA256     ) ;
        $storageKey = $text( MediaProp::STORAGE ) ;

        if ( $key === null )
        {
            return false ;
        }

        $this->attacher?->detachMedia( $key ) ;

        $this->model->delete( [ Arango::VALUE => $key ] ) ;

        if ( $storageKey === null )
        {
            return false ;
        }

        $erased = $sha256 !== null && $text( MediaProp::NATURE ) === MediaNature::HOSTED && $this->release( $storageKey , $sha256 ) ;

        foreach ( MediaCompanion::of( $media ) as $companion )
        {
            $this->release( $storageKey , $companion->sha256 ) ;
        }

        return $erased ;
    }

    /**
     * Erases a file of a storage, unless a record still holds it — in the trash or not, as its own file or as one kept with
     * it.
     *
     * @param string $storageKey The key of the storage.
     * @param string $sha256     The hash of the file.
     *
     * @return bool True when the file was erased ; false when a record holds it, or the storage does not.
     *
     * @throws BindException
     * @throws StorageException When the file cannot be erased.
     */
    public function release( string $storageKey , string $sha256 ) :bool
    {
        $storage = $this->storages->get( $storageKey ) ;

        return $storage !== null && $this->holders( $storageKey , $sha256 ) === 0 && $storage->delete( $sha256 ) ;
    }

    /**
     * Adds to a list the records a query of the trash finds.
     *
     * @param list<string>        $conditions The conditions of the query.
     * @param array<string,mixed> $binds      Its bind variables.
     * @param int|null            $limit      The most records it returns ; null for all of them.
     * @param list<object>        $expired    The list, completed.
     *
     * @return void
     */
    private function collect( array $conditions , array $binds , ?int $limit , array &$expired ) :void
    {
        $init =
        [
            Arango::CONDITIONS   => $conditions ,
            Arango::BINDS        => $binds ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ] ;

        if ( $limit !== null )
        {
            $init[ Arango::LIMIT ] = $limit ;
        }

        foreach ( $this->model->list( $init ) as $record )
        {
            if ( is_object( $record ) )
            {
                $expired[] = $record ;
            }
        }
    }

    /**
     * Counts the records, in the trash or not, that hold a file of a storage — their own, or one kept with it.
     *
     * @param string $storageKey
     * @param string $sha256
     *
     * @return int
     *
     * @throws BindException
     */
    private function holders( string $storageKey , string $sha256 ) :int
    {
        $binds      = [] ;
        $conditions = mediaHolderConditions( $storageKey , $sha256 , $binds , self::BIND_STORAGE , self::BIND_SHA256 ) ;

        return $this->model->count( [ Arango::CONDITIONS => $conditions , Arango::BINDS => $binds ] ) ;
    }
}
