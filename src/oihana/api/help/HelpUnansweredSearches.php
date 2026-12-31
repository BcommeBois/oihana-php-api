<?php

namespace oihana\api\help ;

use DateTimeImmutable ;
use DateTimeZone ;
use Throwable ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Clause ;
use oihana\arango\db\options\UpsertOptions ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\core\date\Timezone ;
use oihana\enums\Char ;
use oihana\enums\HashAlgorithm ;
use oihana\exceptions\http\Error400 ;
use oihana\exceptions\http\Error404 ;

use org\iso\Iso8601Format ;
use org\schema\constants\Schema ;

use xyz\oihana\schema\help\HelpUnansweredSearch ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\helpers\aqlDocument ;
use function oihana\arango\db\operators\greaterThanOrEqual ;
use function oihana\core\date\addDays ;
use function oihana\core\strings\key ;
use function oihana\core\strings\keyValue ;
use function oihana\core\strings\latinize ;

/**
 * The searches that no help guide answers : they tell which guide to write next, or which word an existing one lacks.
 *
 * **One line for the same words**, with how many times they were searched : the same question, asked a thousand times, takes the place of
 * one. Neither their order, nor the capitals, the accents and the small words make another line.
 *
 * **Nothing tells who searched**, nor at what time : the day alone is kept. Somebody may type the name of a person by mistake, so
 *
 * - a line is shown from {@see self::SHOWN_FROM} searches on ;
 * - a search with an `@`, or with {@see self::NUMBER_FROM} digits or more, is not kept : it would be an address, a telephone or the
 *   number of a document.
 *
 * **It stays small.** A line is forgotten a number of days after its last search, by a TTL index on `expiresAt` that the application
 * sets. There are {@see self::MAX_LINES} at most : beyond, a new one takes the place of the least searched, the oldest first.
 *
 * ```php
 * $searches = new HelpUnansweredSearches( $model , $reader ) ;
 *
 * $searches->record( 'Comment refaire une facture ?' , 'fr' ) ; // true  : no guide has both words
 * $searches->record( 'facture à refaire'             , 'fr' ) ; // true  : the same line, searched twice
 * $searches->record( 'faire un devis'                , 'fr' ) ; // false : a guide answers
 *
 * $searches->all() ; // those searched three times at least, the most searched first
 * ```
 *
 * The application tells a search once the person stops typing. The list of the guides cannot do it : it is asked at each letter.
 *
 * @package oihana\api\help
 * @author  Marc Alcaraz
 */
class HelpUnansweredSearches
{
    /**
     * Creates the memory of the searches.
     *
     * @param Documents                         $searches The model of the searches : {@see HelpUnansweredSearch}.
     * @param HelpReader                        $reader   What searches the guides : it tells whether one answers.
     * @param int                               $days     How many days a search is kept after the last time it was made.
     * @param callable():DateTimeImmutable|null $clock    Returns the current date ; `null` to read the one of the system.
     */
    public function __construct
    (
        private readonly Documents  $searches ,
        private readonly HelpReader $reader ,
        private readonly int        $days  = self::DEFAULT_DAYS ,
        ?callable                   $clock = null
    )
    {
        $this->clock = $clock ;
    }

    /**
     * How many days a search is kept after the last time it was made, when nothing says otherwise.
     */
    public const int DEFAULT_DAYS = 90 ;

    /**
     * What is read of a search.
     */
    public const array FIELDS =
    [
        HelpUnansweredSearch::COUNT         => Filter::DEFAULT ,
        HelpUnansweredSearch::LAST_SEARCHED => Filter::DEFAULT ,
        HelpUnansweredSearch::SEARCH        => Filter::DEFAULT ,
        Schema::_KEY                        => Filter::DEFAULT ,
    ] ;

    /**
     * How many lines are kept at most.
     */
    public const int MAX_LINES = 1000 ;

    /**
     * From how many digits a search is taken for a number, and not kept.
     */
    public const int NUMBER_FROM = 4 ;

    /**
     * From how many searches a line is shown.
     */
    public const int SHOWN_FROM = 3 ;

    /**
     * The start of the bind variables.
     */
    private const string BIND = 'help_search_' ;

    /**
     * The injected clock, if any.
     *
     * @var callable():DateTimeImmutable|null
     */
    private $clock ;

    /**
     * Reads the searches made often enough to be shown, the most searched first, then the last ones.
     *
     * @return list<object>
     *
     * @throws Throwable When the base cannot be read.
     */
    public function all() :array
    {
        $binds = [] ;
        $from  = aqlBind( self::SHOWN_FROM , $binds , self::BIND . HelpUnansweredSearch::COUNT ) ;

        $searches = $this->searches->list
        ([
            Arango::BINDS        => $binds ,
            Arango::CONDITIONS   => [ greaterThanOrEqual( key( HelpUnansweredSearch::COUNT , AQL::DOC ) , $from ) ] ,
            Arango::QUERY_FIELDS => self::FIELDS ,
        ]) ;

        usort( $searches , static fn( object $a , object $b ) :int => self::placeOf( $b ) <=> self::placeOf( $a ) ) ;

        return $searches ;
    }

    /**
     * Counts a search, when no guide online has all its words.
     *
     * The guides are searched again, all those that are online : when one answers but the person may not open its page, there is no guide
     * to write.
     *
     * @param string      $search   What somebody typed.
     * @param string|null $language The language they read the guides in.
     *
     * @return bool Whether it was counted. It is for the program : the person is told the same in both cases.
     *
     * @throws Error400  When the search is too long.
     * @throws Throwable When the base cannot be read or written.
     */
    public function record( string $search , ?string $language = null ) :bool
    {
        if( self::isPrivate( $search ) )
        {
            return false ;
        }

        $words = $this->reader->unanswered( $search , $language ) ;

        if( $words === [] )
        {
            return false ;
        }

        $key  = self::keyOf( $words ) ;
        $line = $this->write( $key , implode( Char::SPACE , $words ) ) ;

        if( ( $line->{ HelpUnansweredSearch::COUNT } ?? null ) === 1 )
        {
            $this->makeRoom( $key ) ;
        }

        return true ;
    }

    /**
     * Removes a search, once its guide is written. It comes back when it is searched again without an answer.
     *
     * @param string $key The key of the search.
     *
     * @return void
     *
     * @throws Error404  When there is no such search.
     * @throws Throwable When the base cannot be written.
     */
    public function remove( string $key ) :void
    {
        if( $this->searches->delete( [ Arango::VALUE => $key ] ) === null )
        {
            throw new Error404( 'Not found' ) ;
        }
    }

    /**
     * Whether a search may hold an address, a telephone or the number of a document.
     *
     * @param string $search What somebody typed.
     *
     * @return bool
     */
    private static function isPrivate( string $search ) :bool
    {
        return str_contains( $search , Char::AT_SIGN ) || preg_match_all( '~\p{N}~u' , $search ) >= self::NUMBER_FROM ;
    }

    /**
     * Returns the key of the line of some words : the same whatever their order and their accents.
     *
     * @param list<string> $words The words, in small letters.
     *
     * @return string
     */
    private static function keyOf( array $words ) :string
    {
        $plain = array_unique( array_map( latinize( ... ) , $words ) ) ;

        sort( $plain , SORT_STRING ) ;

        return hash( HashAlgorithm::SHA256 , implode( Char::SPACE , $plain ) ) ;
    }

    /**
     * Removes what is over {@see self::MAX_LINES} : the least searched, the oldest first.
     *
     * @param string $key The key of the line just written, which stays.
     *
     * @return void
     *
     * @throws Throwable When the base cannot be read or written.
     */
    private function makeRoom( string $key ) :void
    {
        $over = $this->searches->count() - self::MAX_LINES ;

        if( $over <= 0 )
        {
            return ;
        }

        $lines = array_filter
        (
            $this->searches->list( [ Arango::QUERY_FIELDS => self::FIELDS ] ) ,
            static fn( object $line ) :bool => $line->{ Schema::_KEY } !== $key
        ) ;

        usort( $lines , static fn( object $a , object $b ) :int => self::placeOf( $a ) <=> self::placeOf( $b ) ) ;

        $this->searches->delete( [ Arango::VALUE => array_column( array_slice( $lines , 0 , $over ) , Schema::_KEY ) ] ) ;
    }

    /**
     * Returns what sorts a line among the others : how many times it was searched, then its last day. The keys settle a tie.
     *
     * @param object $line The line.
     *
     * @return array{int, string, string}
     */
    private static function placeOf( object $line ) :array
    {
        return
        [
            (int)    ( $line->{ HelpUnansweredSearch::COUNT         } ?? 0           ) ,
            (string) ( $line->{ HelpUnansweredSearch::LAST_SEARCHED } ?? Char::EMPTY ) ,
            (string) $line->{ Schema::_KEY } ,
        ] ;
    }

    /**
     * Writes a line : creates it, or counts one more search.
     *
     * The base adds the search itself, and the write is exclusive : two people who search the same at the same time count for two. The
     * dates every document has are left out, for they tell the time.
     *
     * @param string $key    The key of the line.
     * @param string $search Its words.
     *
     * @return object|null The line, as it is stored.
     *
     * @throws Throwable When the base cannot be written.
     */
    private function write( string $key , string $search ) :?object
    {
        $now    = $this->clock === null ? new DateTimeImmutable() : ( $this->clock )() ;
        $day    = $now->format( Iso8601Format::DATE ) ;
        $expiry = addDays( new DateTimeImmutable( $day , new DateTimeZone( Timezone::UTC ) ) , $this->days + 1 ) // the day of the search is not one of them
            ->format( Iso8601Format::DATE_TIME_ZULU ) ;

        $binds = [] ;
        $count = key( HelpUnansweredSearch::COUNT , Clause::OLD ) ;

        $line = $this->searches->upsert
        ([
            Arango::SEARCH => [ Schema::_KEY => $key ] ,
            Arango::INSERT =>
            [
                Schema::_KEY                        => $key ,
                HelpUnansweredSearch::COUNT         => 1 ,
                HelpUnansweredSearch::EXPIRES_AT    => $expiry ,
                HelpUnansweredSearch::LAST_SEARCHED => $day ,
                HelpUnansweredSearch::SEARCH        => $search ,
            ] ,
            Arango::UPDATE => aqlDocument
            ([
                keyValue( HelpUnansweredSearch::COUNT         , $count . ' + 1' ) ,
                keyValue( HelpUnansweredSearch::EXPIRES_AT    , aqlBind( $expiry , $binds , self::BIND . HelpUnansweredSearch::EXPIRES_AT    ) ) ,
                keyValue( HelpUnansweredSearch::LAST_SEARCHED , aqlBind( $day    , $binds , self::BIND . HelpUnansweredSearch::LAST_SEARCHED ) ) ,
            ]) ,
            Arango::BINDS   => $binds ,
            Arango::OPTIONS => [ UpsertOptions::EXCLUSIVE => true ] ,
            Arango::TOUCH   => false ,
        ]) ;

        return is_object( $line ) ? $line : null ;
    }
}
