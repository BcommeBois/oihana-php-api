<?php

namespace oihana\api\medias ;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\exceptions\BindException;
use oihana\files\exceptions\StorageException ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use function oihana\api\medias\helpers\mediaTrashCondition ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\lessThanOrEqual ;
use function oihana\core\date\formatDateTime ;
use function oihana\core\date\now ;
use function oihana\core\strings\key ;

/**
 * The way out of the media library : it removes a record from the trash for good, then its file when no record holds
 * it any more.
 *
 * A file is stored under its hash ({@see MediaRecorder}) : two records may hold the same file — two catalogues on the
 * same storage, or a catalogue that allows duplicates. The file is erased only once the last record that holds it is
 * gone, whether that record is in the trash or not.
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
     * @param Catalogues                         $catalogues The catalogues, which say how long their trash keeps a media.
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
        Schema::_KEY         => Filter::DEFAULT  ,
        Schema::NAME         => Filter::DEFAULT  ,
        Schema::SHA256       => Filter::DEFAULT  ,
        MediaProp::CATALOGUE => Filter::DEFAULT  ,
        MediaProp::NATURE    => Filter::DEFAULT  ,
        MediaProp::STORAGE   => Filter::DEFAULT  ,
        MediaProp::TRASHED   => Filter::DATETIME ,
    ] ;

    /**
     * The injected clock, if any.
     *
     * @var callable():string|null
     */
    private $clock ;

    /**
     * Returns the records whose time in the trash is over : thrown away for more days than their catalogue keeps
     * them. A record of a catalogue no longer declared is never returned : nobody knows how long to keep it.
     *
     * @param int|null $limit The most records to return, for each catalogue ; null for all of them.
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

        foreach ( $this->catalogues->keys() as $key )
        {
            $catalogue = $this->catalogues->get( $key ) ;

            if ( $catalogue === null )
            {
                continue ;
            }

            $binds = [] ;

            $init =
            [
                Arango::CONDITIONS =>
                [
                    equal( key( MediaProp::CATALOGUE , AQL::DOC ) , aqlBind( $key , $binds , self::BIND_CATALOGUE ) ) ,
                    mediaTrashCondition( true ) ,
                    lessThanOrEqual
                    (
                        key( MediaProp::TRASHED , AQL::DOC ) ,
                        aqlBind( formatDateTime( $now . ' -' . $catalogue->trashDays . ' days' ) , $binds , self::BIND_CUTOFF )
                    ) ,
                ] ,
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

        return $expired ;
    }

    /**
     * Removes the links of a record, the record for good, then its file when no other record holds it.
     *
     * @param object $media The record, with the fields of {@see self::FIELDS}.
     *
     * @return bool True when the file was erased too ; false when another record still holds it, or the API does not
     *              keep the file of the media.
     *
     * @throws BindException
     * @throws StorageException When the file cannot be erased.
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

        if ( $text( MediaProp::NATURE ) !== MediaNature::HOSTED || $sha256 === null || $storageKey === null )
        {
            return false ;
        }

        $storage = $this->storages->get( $storageKey ) ;

        if ( $storage === null || $this->holders( $storageKey , $sha256 ) > 0 )
        {
            return false ;
        }

        return $storage->delete( $sha256 ) ;
    }

    /**
     * Counts the records, in the trash or not, that hold a file of a storage.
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
        $binds = [] ;

        return $this->model->count
        ([
            Arango::CONDITIONS =>
            [
                equal( key( MediaProp::STORAGE , AQL::DOC ) , aqlBind( $storageKey , $binds , self::BIND_STORAGE ) ) ,
                equal( key( Schema::SHA256     , AQL::DOC ) , aqlBind( $sha256     , $binds , self::BIND_SHA256  ) ) ,
            ] ,
            Arango::BINDS => $binds ,
        ]) ;
    }
}
