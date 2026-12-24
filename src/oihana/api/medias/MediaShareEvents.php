<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;
use Throwable ;

use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaShareEventField ;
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
use function oihana\arango\db\operators\logicalOr ;
use function oihana\arango\db\operators\notEqual ;
use function oihana\core\strings\betweenParentheses ;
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
 * A user who reads a file through a share writes a line too ({@see writeOf()}) : it holds the `_key` of the user
 * (`user`) in place of a link, and the address the call came from. It names no share : a user may hold a folder through
 * a share to them and through a share to their role at once.
 *
 * `ancestors` holds the folders above what the line is about, and its folder : the journal of a folder reads the lines
 * of the folders it holds as well. The model of the collection must allow the sort on `startTime` ({@see self::SORTABLE}) ;
 * an index on `[ link , startTime ]`, one on `[ ancestors[*] , startTime ]`, and one on `[ user , startTime ]`, keep the
 * readings cheap.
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
     * The bind variable of a user : the one read, or the one left out.
     */
    public const string BIND_USER = 'mediaShareEventsUser' ;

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
     * @param string|null  $except The `_key` of a user whose readings are left out : who reads the journal never reads the
     *                             files they opened themselves. What they decided of a file sent by a link stays.
     *
     * @return array{0: list<object>, 1: int} The lines, and how many there are in all.
     *
     * @throws BindException
     */
    public function ofFolder( string $folder , array $types = [] , ?string $since = null , ?string $until = null , int $limit = 50 , int $offset = 0 , ?string $except = null ) :array
    {
        $binds      = [] ;
        $conditions = [ in( aqlBind( $folder , $binds , self::BIND_KEY ) , key( MediaShareEventField::ANCESTORS , AQL::DOC ) ) ] ;

        if ( $except !== null )
        {
            $conditions[] = betweenParentheses( logicalOr
            (
                notEqual( key( MediaShareEventField::USER    , AQL::DOC ) , aqlBind( $except , $binds , self::BIND_USER ) ) ,
                notEqual( key( MediaShareEventField::DEPOSIT , AQL::DOC ) , AQL::NULL )
            ) ) ;
        }

        return $this->read( $conditions , $binds , $types , $since , $until , $limit , $offset ) ;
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

        return $this->read( [ equal( key( MediaShareEventField::LINK , AQL::DOC ) , aqlBind( $link , $binds , self::BIND_KEY ) ) ] , $binds , $types , $since , $until , $limit , $offset ) ;
    }

    /**
     * Reads the lines of a user under what was shared with them, the most recent first : the files they read, and the
     * signed links they asked, in the folder shared and the folders it holds, or on the media shared. What they decided of a
     * file sent by a link is left out.
     *
     * @param string       $user   The `_key` of the recipient of the share.
     * @param string       $object The key of the folder or the media shared.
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
    public function ofShare( string $user , string $object , array $types = [] , ?string $since = null , ?string $until = null , int $limit = 50 , int $offset = 0 ) :array
    {
        $binds = [] ;
        $key   = aqlBind( $object , $binds , self::BIND_KEY ) ;

        $conditions =
        [
            equal( key( MediaShareEventField::USER    , AQL::DOC ) , aqlBind( $user , $binds , self::BIND_USER ) ) ,
            equal( key( MediaShareEventField::DEPOSIT , AQL::DOC ) , AQL::NULL ) ,
            betweenParentheses( logicalOr( equal( key( MediaShareEventField::MEDIA , AQL::DOC ) , $key ) , in( $key , key( MediaShareEventField::ANCESTORS , AQL::DOC ) ) ) ) ,
        ] ;

        return $this->read( $conditions , $binds , $types , $since , $until , $limit , $offset ) ;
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
     *                                     {@see MediaShareEventField::FILES}, {@see MediaShareEventField::ATTEMPTS},
     *                                     {@see MediaShareEventField::DEPOSIT}, {@see MediaShareEventField::REASON}, and
     *                                     {@see MediaShareEventField::USER} for who decided of a deposit.
     *
     * @return bool Whether the line is written.
     */
    public function write( string $type , object $link , ?object $object , ?object $media = null , ?string $ip = null , array $fields = [] ) :bool
    {
        $now    = $this->now() ;
        $folder = ( $link->{ Schema::ADDITIONAL_TYPE } ?? null ) === MediaShareObject::FOLDER ? $object : null ;
        $media  = $media ?? ( $folder === null ? $object : null ) ;

        $record    = $media ?? $folder ;
        $ancestors = self::keys( $record === null ? null : ( get_object_vars( $record )[ MediaProp::ANCESTORS ] ?? null ) ) ;

        if ( $media === null && $folder !== null )
        {
            $ancestors[] = self::text( $folder , Schema::_KEY ) ?? Char::EMPTY ;
            $ancestors   = self::keys( $ancestors ) ;
        }

        return $this->insert
        (
            $type ,
            [
                MediaShareEventField::CATALOGUE => self::text( $object ?? $media , MediaProp::CATALOGUE ) ,
                MediaShareEventField::LINK      => self::text( $link , Schema::_KEY ) ,
                MediaShareEventField::FOLDER    => $ancestors === [] ? null : $ancestors[ array_key_last( $ancestors ) ] ,
                MediaShareEventField::MEDIA     => $media === null ? null : self::text( $media , Schema::_KEY ) ,
                MediaShareEventField::ANCESTORS => array_values( array_unique( $ancestors ) ) ,
                MediaShareEventField::IP        => $ip ,
                ...$fields ,
            ]
        ) ;
    }

    /**
     * Writes a line about a user who read a file, or asked a signed link to it. A journal that cannot be written does not
     * stop what the user asked for : the line is lost, and the answer is false.
     *
     * ```php
     * $events->writeOf( MediaShareEventType::FILE_READ , '100900' , $media , $ip , [ MediaShareEventField::BYTES => 482113 ] ) ;
     * ```
     *
     * @param string               $type   The kind of the line : {@see \oihana\api\medias\enums\MediaShareEventType::FILE_READ}
     *                                     or {@see \oihana\api\medias\enums\MediaShareEventType::LINK_SIGNED}.
     * @param string               $user   The `_key` of the user.
     * @param object               $media  The media, with its catalogue and its path.
     * @param string|null          $ip     The address the call came from.
     * @param array<string, mixed> $fields What the line tells more : {@see MediaShareEventField::BYTES}.
     *
     * @return bool Whether the line is written.
     */
    public function writeOf( string $type , string $user , object $media , ?string $ip = null , array $fields = [] ) :bool
    {
        $ancestors = self::keys( get_object_vars( $media )[ MediaProp::ANCESTORS ] ?? null ) ;

        return $this->insert
        (
            $type ,
            [
                MediaShareEventField::CATALOGUE => self::text( $media , MediaProp::CATALOGUE ) ,
                MediaShareEventField::USER      => $user ,
                MediaShareEventField::FOLDER    => $ancestors === [] ? null : $ancestors[ array_key_last( $ancestors ) ] ,
                MediaShareEventField::MEDIA     => self::text( $media , Schema::_KEY ) ,
                MediaShareEventField::ANCESTORS => array_values( array_unique( $ancestors ) ) ,
                MediaShareEventField::IP        => $ip ,
                ...$fields ,
            ]
        ) ;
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
     * Inserts a line, dated now, with the date its retention removes it.
     *
     * @param string               $type   The kind of the line.
     * @param array<string, mixed> $fields What it is about.
     *
     * @return bool Whether the line is written.
     */
    private function insert( string $type , array $fields ) :bool
    {
        $now = $this->now() ;

        try
        {
            $this->model->insert
            ([
                Arango::DOC =>
                [
                    Schema::AT_TYPE         => self::TYPE ,
                    Schema::ADDITIONAL_TYPE => $type ,
                    Schema::START_TIME      => gmdate( Iso8601Format::DATE_TIME_ZULU , $now ) ,
                    ...$fields ,
                    self::PURGE_AT          => gmdate( Iso8601Format::DATE_TIME_ZULU , $now + $this->keepDays * self::DAY_SECONDS ) ,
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
     * @param list<string> $conditions
     * @param array<mixed> $binds
     * @param list<string> $types
     *
     * @return array{0: list<object>, 1: int}
     *
     * @throws BindException
     */
    private function read( array $conditions , array $binds , array $types , ?string $since , ?string $until , int $limit , int $offset ) :array
    {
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
