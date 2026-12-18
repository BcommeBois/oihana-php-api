<?php

namespace oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\enums\MediaHistoryType ;
use oihana\api\medias\enums\MediaRoomField ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\enums\Char ;
use oihana\exceptions\BindException ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\operators\equal ;
use function oihana\core\strings\key ;

/**
 * The journal of the media library : what happens to its room, one line at a time. A line is added, never changed ;
 * only its retention removes it (`purgeAt`, an index TTL on the collection).
 *
 * A line is a schema.org `CheckAction`, told apart by its `additionalType` ({@see MediaHistoryType}) :
 *
 * - **`room`** : a measure of a storage, of its copies or of a catalogue — what the diagnosis found ;
 * - **`roomAlert`** : an email about the room that left — its case ({@see MediaRoomCase}) in `result.case`.
 *
 * ```json
 * {
 *   "@type"          : "CheckAction" ,
 *   "additionalType" : "room" ,
 *   "object"         : { "@type" : "MediaStorage" , "id" : "disk" } ,
 *   "result"         : { "freeBytes" : 19327352832 , "totalBytes" : 268435456000 , "usedBytes" : 3000000000 } ,
 *   "startTime"      : "2026-12-18T03:45:00Z" ,
 *   "purgeAt"        : "2028-12-17T03:45:00Z"
 * }
 * ```
 *
 * The last line of a kind is read by its time : the model of the collection must allow the sort on `startTime`
 * ({@see self::SORTABLE}), and an index on `[ object.id , additionalType , startTime ]` keeps it cheap.
 *
 * @author  Marc Alcaraz
 * @package oihana\api\medias
 */
final class MediaHistory
{
    /**
     * Creates the journal.
     *
     * @param InsertModel&ListModel $model    The model of the collection of the journal ; it sorts on `startTime`.
     * @param int                   $keepDays How many days a line is kept ; at least one.
     * @param callable():int|null   $clock    Returns the current Unix time ; `time()` when null.
     *
     * @throws InvalidArgumentException When the days a line is kept are fewer than one.
     */
    public function __construct
    (
        private readonly InsertModel&ListModel $model ,
        public  readonly int                   $keepDays = self::KEEP_DAYS ,
        ?callable                              $clock    = null
    )
    {
        if ( $keepDays < 1 )
        {
            throw new InvalidArgumentException( sprintf( 'A line of the journal of the media library must be kept at least one day, %d given.' , $keepDays ) ) ;
        }

        $this->clock = $clock ;
    }

    /**
     * The bind variable of the key of what the line is about.
     */
    public const string BIND_KEY = 'mediaHistoryKey' ;

    /**
     * The bind variable of the kind of the line read.
     */
    public const string BIND_KIND = 'mediaHistoryKind' ;

    /**
     * The bind variable of what the line is about : a value of {@see MediaRoomSubject}.
     */
    public const string BIND_SUBJECT = 'mediaHistorySubject' ;

    /**
     * The seconds of a day.
     */
    private const int DAY_SECONDS = 86400 ;

    /**
     * How many days a line is kept, when nothing says : two years, two seasons of a curve.
     */
    public const int KEEP_DAYS = 730 ;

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
    public const string TYPE = 'CheckAction' ;

    /**
     * The injected clock, if any.
     *
     * @var callable():int|null
     */
    private $clock ;

    /**
     * Returns the last email about the room of a storage, of its copies or of a catalogue ; null when none left.
     *
     * @param string $subject What it is : a value of {@see MediaRoomSubject}.
     * @param string $key     Its key.
     *
     * @return object|null The line.
     *
     * @throws BindException
     */
    public function lastAlert( string $subject , string $key ) :?object
    {
        return $this->last( MediaHistoryType::ROOM_ALERT , $subject , $key ) ;
    }

    /**
     * Returns the last measure of a storage, of its copies or of a catalogue ; null when none was taken.
     *
     * @param string $subject What it is : a value of {@see MediaRoomSubject}.
     * @param string $key     Its key.
     *
     * @return object|null The line.
     *
     * @throws BindException
     */
    public function lastMeasure( string $subject , string $key ) :?object
    {
        return $this->last( MediaHistoryType::ROOM , $subject , $key ) ;
    }

    /**
     * Returns the Unix time of a line ; null when it has none that can be read.
     *
     * @param object|null $line The line.
     *
     * @return int|null
     */
    public static function timeOf( ?object $line ) :?int
    {
        $time = $line === null ? null : ( get_object_vars( $line )[ Schema::START_TIME ] ?? null ) ;
        $time = is_string( $time ) ? strtotime( $time ) : false ;

        return $time === false ? null : $time ;
    }

    /**
     * Writes that an email about the room left.
     *
     * @param string               $subject What it is about : a value of {@see MediaRoomSubject}.
     * @param string               $key     Its key.
     * @param string               $case    The case of the email : a value of {@see MediaRoomCase}.
     * @param array<string, mixed> $room    What the email said : fields of {@see MediaRoomField}.
     *
     * @return void
     */
    public function writeAlert( string $subject , string $key , string $case , array $room = [] ) :void
    {
        $this->write( MediaHistoryType::ROOM_ALERT , $subject , $key , [ MediaRoomField::CASE => $case , ...$room ] ) ;
    }

    /**
     * Writes a measure of the room.
     *
     * @param string               $subject What is measured : a value of {@see MediaRoomSubject}.
     * @param string               $key     Its key.
     * @param array<string, mixed> $room    What is measured : fields of {@see MediaRoomField}.
     *
     * @return void
     */
    public function writeMeasure( string $subject , string $key , array $room ) :void
    {
        $this->write( MediaHistoryType::ROOM , $subject , $key , $room ) ;
    }

    /**
     * Returns the last line of a kind about a storage, its copies or a catalogue.
     *
     * @throws BindException
     */
    private function last( string $kind , string $subject , string $key ) :?object
    {
        $binds = [] ;

        // `@type` between grave accents : bare, AQL reads it as a bind parameter.
        $type = Schema::OBJECT . Char::DOT . Char::GRAVE_ACCENT . Schema::AT_TYPE . Char::GRAVE_ACCENT ;

        $lines = $this->model->list
        ([
            Arango::CONDITIONS =>
            [
                equal( key( Schema::OBJECT . Char::DOT . Schema::ID , AQL::DOC ) , aqlBind( $key     , $binds , self::BIND_KEY     ) ) ,
                equal( key( Schema::ADDITIONAL_TYPE                 , AQL::DOC ) , aqlBind( $kind    , $binds , self::BIND_KIND    ) ) ,
                equal( key( $type                                   , AQL::DOC ) , aqlBind( $subject , $binds , self::BIND_SUBJECT ) ) ,
            ] ,
            Arango::BINDS => $binds ,
            Arango::SORT  => Char::HYPHEN . Schema::START_TIME ,
            Arango::LIMIT => 1 ,
        ]) ;

        $line = $lines[ 0 ] ?? null ;

        return is_object( $line ) ? $line : null ;
    }

    /**
     * The current Unix time.
     */
    private function now() :int
    {
        return $this->clock !== null ? ( $this->clock )() : time() ;
    }

    /**
     * Adds a line.
     *
     * @param array<string, mixed> $result
     */
    private function write( string $kind , string $subject , string $key , array $result ) :void
    {
        $now = $this->now() ;

        $this->model->insert
        ([
            Arango::DOC =>
            [
                Schema::AT_TYPE         => self::TYPE ,
                Schema::ADDITIONAL_TYPE => $kind ,
                Schema::OBJECT          => [ Schema::AT_TYPE => $subject , Schema::ID => $key ] ,
                Schema::RESULT          => $result ,
                Schema::START_TIME      => gmdate( Iso8601Format::DATE_TIME_ZULU , $now ) ,
                self::PURGE_AT          => gmdate( Iso8601Format::DATE_TIME_ZULU , $now + $this->keepDays * self::DAY_SECONDS ) ,
            ] ,
        ]) ;
    }
}
