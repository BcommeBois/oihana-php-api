<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;
use Throwable ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareEventField ;
use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\enums\MediaShareObject ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\CountModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateManyModel ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\greaterThanOrEqual ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\lessThan ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\key ;

/**
 * The journal of the shares of the media library : what is opened, downloaded or refused through a share link, one line
 * at a time. A line is added, never changed but to erase the address of the visitor ({@see forget()}) ; its retention
 * removes it (`purgeAt`, an index TTL on the collection).
 *
 * A line is a data, not a sentence : what the statistics will count.
 *
 * ```json
 * {
 *   "@type"          : "Action" ,
 *   "additionalType" : "fileDownloaded" ,
 *   "startTime"      : "2027-01-04T09:13:10Z" ,
 *   "catalogue"      : "contracts" ,
 *   "link"           : "4100" ,
 *   "folder"         : "200" ,
 *   "media"          : "100042" ,
 *   "ancestors"      : [ "100" , "200" ] ,
 *   "ip"             : "203.0.113.7" ,
 *   "bytes"          : 482113 ,
 *   "purgeAt"        : "2028-01-04T09:13:10Z"
 * }
 * ```
 *
 * A line never holds the token of a link, its password, a code, nor the address of the recipient of a personal link :
 * the key of the link, whose record tells the rest while it exists.
 *
 * `ancestors` holds the folders above what the line is about, and its folder : the journal of a folder reads the lines
 * of the folders it holds as well. The model of the collection must allow the sort on `startTime` ({@see self::SORTABLE}) ;
 * an index on `[ link , startTime ]`, and one on `[ ancestors[*] , startTime ]`, keep the readings cheap.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final class MediaShareEvents
{
    /**
     * Creates the journal.
     *
     * @param CountModel&InsertModel&ListModel&UpdateManyModel $model    The model of the collection ; it sorts on
     *                                                                   `startTime`.
     * @param int                                              $keepDays How many days a line is kept ; at least one.
     * @param int                                              $ipDays   How many days the address of the visitor is
     *                                                                   kept ; at least one, and no more than the line.
     * @param callable():int|null                              $clock    Returns the current Unix time ; `time()` when
     *                                                                   null.
     *
     * @throws InvalidArgumentException When a number of days is below one, or the address outlives the line.
     */
    public function __construct
    (
        private readonly CountModel&InsertModel&ListModel&UpdateManyModel $model ,
        public  readonly int $keepDays = self::KEEP_DAYS ,
        public  readonly int $ipDays   = self::IP_DAYS ,
        ?callable            $clock    = null
    )
    {
        if ( $keepDays < 1 || $ipDays < 1 )
        {
            throw new InvalidArgumentException( sprintf( 'A line of the journal of the shares, and the address it holds, are kept one day at least : %d and %d given.' , $keepDays , $ipDays ) ) ;
        }

        if ( $ipDays > $keepDays )
        {
            throw new InvalidArgumentException( sprintf( 'The address of a visitor is kept no longer than the line that holds it : %d days, not %d.' , $keepDays , $ipDays ) ) ;
        }

        $this->clock = $clock ;
    }

    /**
     * The bind variable of the moment before which an address is erased.
     */
    public const string BIND_BEFORE = 'mediaShareEventsBefore' ;

    /**
     * The bind variable of the key read : a link or a folder.
     */
    public const string BIND_KEY = 'mediaShareEventsKey' ;

    /**
     * The bind variable of the first moment read.
     */
    public const string BIND_SINCE = 'mediaShareEventsSince' ;

    /**
     * The bind variable of the kinds read.
     */
    public const string BIND_TYPES = 'mediaShareEventsTypes' ;

    /**
     * The bind variable of the moment the reading stops at.
     */
    public const string BIND_UNTIL = 'mediaShareEventsUntil' ;

    /**
     * The addresses erased in one writing.
     */
    public const int BATCH = 500 ;

    /**
     * The seconds of a day.
     */
    private const int DAY_SECONDS = 86400 ;

    /**
     * How many days the address of a visitor is kept, when nothing says : six months.
     */
    public const int IP_DAYS = 180 ;

    /**
     * How many days a line is kept, when nothing says : a year.
     */
    public const int KEEP_DAYS = 365 ;

    /**
     * The field of the date a line is removed, read by the index TTL.
     */
    public const string PURGE_AT = 'purgeAt' ;

    /**
     * The fields the model of the journal must allow to sort on.
     */
    public const array SORTABLE = [ Schema::START_TIME ] ;

    /**
     * The `@type` of a line.
     */
    public const string TYPE = 'Action' ;

    /**
     * The injected clock, if any.
     *
     * @var callable():int|null
     */
    private $clock ;

    /**
     * Counts the lines that still hold an address older than the days it is kept.
     *
     * @return int
     *
     * @throws BindException
     */
    public function aged() :int
    {
        $binds = [] ;

        return (int) $this->model->count( [ Arango::CONDITIONS => $this->agedConditions( $binds ) , Arango::BINDS => $binds ] ) ;
    }

    /**
     * Erases the address of the visitor from the lines older than the days it is kept, by batches of {@see self::BATCH}.
     *
     * @return int How many lines lost their address.
     *
     * @throws BindException
     */
    public function forget() :int
    {
        $erased = 0 ;

        do
        {
            $binds = [] ;
            $lines = $this->model->list
            ([
                Arango::CONDITIONS   => $this->agedConditions( $binds ) ,
                Arango::BINDS        => $binds ,
                Arango::LIMIT        => self::BATCH ,
                Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
            ]) ;

            $documents = [] ;

            foreach ( $lines as $line )
            {
                $key = is_object( $line ) ? ( $line->{ Schema::_KEY } ?? null ) : null ;

                if ( is_string( $key ) )
                {
                    $documents[ $key ] = [ MediaShareEventField::IP => null ] ;
                }
            }

            if ( $documents !== [] )
            {
                $this->model->updateMany( [ Arango::DOCUMENTS => $documents , Arango::TOUCH => false ] ) ;
                $erased += count( $documents ) ;
            }
        }
        while ( count( $documents ) === self::BATCH ) ;

        return $erased ;
    }

    /**
     * Reads the lines of a folder, and of the folders it holds, the most recent first.
     *
     * @param string       $folder The key of the folder.
     * @param list<string> $types  The kinds read, of {@see \oihana\api\medias\enums\MediaShareEventType} ; all of them when
     *                             empty.
     * @param string|null  $since  The first moment read, included, ISO 8601 in UTC.
     * @param string|null  $until  The moment the reading stops at, excluded, ISO 8601 in UTC.
     * @param int          $limit  The most lines read.
     * @param int          $offset The lines skipped.
     *
     * @return array{0: list<object>, 1: int} The lines, and how many there are in all.
     *
     * @throws BindException
     */
    public function ofFolder( string $folder , array $types = [] , ?string $since = null , ?string $until = null , int $limit = 50 , int $offset = 0 ) :array
    {
        $binds = [] ;

        return $this->read( in( aqlBind( $folder , $binds , self::BIND_KEY ) , key( MediaShareEventField::ANCESTORS , AQL::DOC ) ) , $binds , $types , $since , $until , $limit , $offset ) ;
    }

    /**
     * Reads the lines of a link, the most recent first.
     *
     * @param string       $link   The key of the link.
     * @param list<string> $types  The kinds read ; all of them when empty.
     * @param string|null  $since  The first moment read, included, ISO 8601 in UTC.
     * @param string|null  $until  The moment the reading stops at, excluded, ISO 8601 in UTC.
     * @param int          $limit  The most lines read.
     * @param int          $offset The lines skipped.
     *
     * @return array{0: list<object>, 1: int} The lines, and how many there are in all.
     *
     * @throws BindException
     */
    public function ofLink( string $link , array $types = [] , ?string $since = null , ?string $until = null , int $limit = 50 , int $offset = 0 ) :array
    {
        $binds = [] ;

        return $this->read( equal( key( MediaShareEventField::LINK , AQL::DOC ) , aqlBind( $link , $binds , self::BIND_KEY ) ) , $binds , $types , $since , $until , $limit , $offset ) ;
    }

    /**
     * Writes a line about a link. A journal that cannot be written does not stop what the visitor asked for : the line is
     * lost, and the answer is false.
     *
     * ```php
     * $events->write( MediaShareEventType::FILE_DOWNLOADED , $link , $folder , $media , $ip , [ MediaShareEventField::BYTES => 482113 ] ) ;
     * ```
     *
     * @param string               $type   The kind of the line, of {@see \oihana\api\medias\enums\MediaShareEventType}.
     * @param object               $link   The link.
     * @param object|null          $object What the line is about, with its catalogue and its path : the folder of a link
     *                                     to a folder — or the one under it an archive holds —, the media of a link to a
     *                                     media.
     * @param object|null          $media  The media the line is about, in the folder of a link.
     * @param string|null          $ip     The address of the visitor.
     * @param array<string, mixed> $fields What the line tells more : {@see MediaShareEventField::BYTES},
     *                                     {@see MediaShareEventField::FILES}, {@see MediaShareEventField::ATTEMPTS}.
     *
     * @return bool Whether the line is written.
     */
    public function write( string $type , object $link , ?object $object , ?object $media = null , ?string $ip = null , array $fields = [] ) :bool
    {
        $now    = $this->now() ;
        $folder = ( $link->{ MediaShareLinkField::TYPE } ?? null ) === MediaShareObject::FOLDER ? $object : null ;
        $media  = $media ?? ( $folder === null ? $object : null ) ;

        $record    = $media ?? $folder ;
        $ancestors = self::keys( $record === null ? null : ( get_object_vars( $record )[ MediaProp::ANCESTORS ] ?? null ) ) ;

        if ( $media === null && $folder !== null )
        {
            $ancestors[] = self::text( $folder , Schema::_KEY ) ?? Char::EMPTY ;
            $ancestors   = self::keys( $ancestors ) ;
        }

        $place = $ancestors === [] ? null : $ancestors[ array_key_last( $ancestors ) ] ;

        try
        {
            $this->model->insert
            ([
                Arango::DOC =>
                [
                    Schema::AT_TYPE                  => self::TYPE ,
                    Schema::ADDITIONAL_TYPE          => $type ,
                    Schema::START_TIME               => gmdate( Iso8601Format::DATE_TIME_ZULU , $now ) ,
                    MediaShareEventField::CATALOGUE  => self::text( $object ?? $media , MediaProp::CATALOGUE ) ,
                    MediaShareEventField::LINK       => self::text( $link , Schema::_KEY ) ,
                    MediaShareEventField::FOLDER     => $place ,
                    MediaShareEventField::MEDIA      => $media === null ? null : self::text( $media , Schema::_KEY ) ,
                    MediaShareEventField::ANCESTORS  => array_values( array_unique( $ancestors ) ) ,
                    MediaShareEventField::IP         => $ip ,
                    ...$fields ,
                    self::PURGE_AT                   => gmdate( Iso8601Format::DATE_TIME_ZULU , $now + $this->keepDays * self::DAY_SECONDS ) ,
                ] ,
            ]) ;
        }
        catch ( Throwable )
        {
            return false ;
        }

        return true ;
    }

    /**
     * The conditions of the lines that still hold an address older than the days it is kept.
     *
     * @param array<mixed> $binds
     *
     * @return list<string>
     *
     * @throws BindException
     */
    private function agedConditions( array &$binds ) :array
    {
        $before = gmdate( Iso8601Format::DATE_TIME_ZULU , $this->now() - $this->ipDays * self::DAY_SECONDS ) ;

        return
        [
            lessThan ( key( Schema::START_TIME , AQL::DOC )        , aqlBind( $before , $binds , self::BIND_BEFORE ) ) ,
            notEqual ( key( MediaShareEventField::IP , AQL::DOC ) , AQL::NULL ) ,
        ] ;
    }

    /**
     * The keys of a list : the texts it holds.
     *
     * @return list<string>
     */
    private static function keys( mixed $list ) :array
    {
        return is_array( $list ) ? array_values( array_filter( $list , static fn( mixed $key ) :bool => is_string( $key ) && $key !== Char::EMPTY ) ) : [] ;
    }

    /**
     * The current Unix time.
     */
    private function now() :int
    {
        return $this->clock !== null ? ( $this->clock )() : time() ;
    }

    /**
     * Reads lines, the most recent first.
     *
     * @param array<string, mixed> $binds
     * @param list<string>         $types
     *
     * @return array{0: list<object>, 1: int}
     *
     * @throws BindException
     */
    private function read( string $condition , array $binds , array $types , ?string $since , ?string $until , int $limit , int $offset ) :array
    {
        $conditions = [ $condition ] ;

        if ( $types !== [] )
        {
            $conditions[] = in( key( Schema::ADDITIONAL_TYPE , AQL::DOC ) , aqlBind( $types , $binds , self::BIND_TYPES ) ) ;
        }

        if ( $since !== null )
        {
            $conditions[] = greaterThanOrEqual( key( Schema::START_TIME , AQL::DOC ) , aqlBind( $since , $binds , self::BIND_SINCE ) ) ;
        }

        if ( $until !== null )
        {
            $conditions[] = lessThan( key( Schema::START_TIME , AQL::DOC ) , aqlBind( $until , $binds , self::BIND_UNTIL ) ) ;
        }

        $init  = [ Arango::CONDITIONS => $conditions , Arango::BINDS => $binds ] ;
        $lines = [] ;

        foreach ( $this->model->list( [ ...$init , Arango::LIMIT => $limit , Arango::OFFSET => $offset , Arango::SORT => Char::HYPHEN . Schema::START_TIME ] ) as $line )
        {
            if ( is_object( $line ) )
            {
                $lines[] = $line ;
            }
        }

        return [ $lines , (int) $this->model->count( $init ) ] ;
    }

    /**
     * A text of a record ; null when it has none.
     */
    private static function text( ?object $record , string $field ) :?string
    {
        $value = $record === null ? null : ( get_object_vars( $record )[ $field ] ?? null ) ;

        return is_string( $value ) && $value !== Char::EMPTY ? $value : null ;
    }
}
