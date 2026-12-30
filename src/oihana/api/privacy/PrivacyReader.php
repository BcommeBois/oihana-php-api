<?php

namespace oihana\api\privacy ;

use Throwable ;

use oihana\api\enums\PrivacyField ;
use oihana\api\exceptions\PrivacyInvalidException ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\Logic ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\Char ;

use org\schema\constants\Schema ;

use function oihana\api\helpers\privacy\whereAnyValue ;
use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\db\functions\arrays\length ;
use function oihana\arango\db\functions\numerics\max ;
use function oihana\arango\db\functions\numerics\min ;
use function oihana\arango\db\functions\numerics\sum ;
use function oihana\arango\db\functions\strings\lower ;
use function oihana\arango\db\functions\strings\trim ;
use function oihana\arango\db\functions\toString ;
use function oihana\arango\db\helpers\joinConditions ;
use function oihana\arango\db\operations\aqlAsc ;
use function oihana\arango\db\operations\aqlDesc ;
use function oihana\arango\db\operators\equal ;
use function oihana\arango\db\operators\greaterThan ;
use function oihana\arango\db\operators\in ;
use function oihana\arango\db\operators\logicalNot ;
use function oihana\arango\db\operators\ternary ;
use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\key ;

/**
 * Finds a person, tells what is kept about them, and gives it.
 *
 * It goes in three times : a search proposes records, somebody chooses those that are really the person, then the report counts
 * and the export shows. Two people may share a name or an email address : nothing is ever gathered without that choice.
 *
 * It only reads, and it keeps nothing. It does not look at who asks : the routes do.
 *
 * ```php
 * $reader = new PrivacyReader( $registry ) ;
 *
 * $reader->searchByEmail( 'nadia@example.com' ) ;                       // the accounts, the contacts that have this address
 *
 * $nadia = new PrivacySubject( [ 'users' => [ '42' ] ] ) ;
 *
 * $reader->report( $nadia ) ;                                           // how many rows, where, since when
 * $reader->export( $nadia ) ;                                           // the same, with the rows
 * ```
 *
 * @package oihana\api\privacy
 * @author  Marc Alcaraz
 */
class PrivacyReader
{
    /**
     * Creates the reader.
     *
     * @param PrivacyRegistry $registry   Where the data of people are.
     * @param int             $maxRows    How many rows an export gives for each place, at most : the last ones.
     * @param int             $maxMatches How many records a search gives for each kind, at most.
     */
    public function __construct
    (
        public readonly PrivacyRegistry $registry ,
        protected readonly int          $maxRows    = self::MAX_ROWS ,
        protected readonly int          $maxMatches = self::MAX_MATCHES
    )
    {
    }

    /**
     * How many records a search gives for each kind, by default.
     */
    public const int MAX_MATCHES = 50 ;

    /**
     * How many rows an export gives for each place, by default.
     */
    public const int MAX_ROWS = 5000 ;

    /**
     * What the names of the bind variables start with.
     */
    private const string BIND = 'privacy' ;

    /**
     * Gives what is kept about a person : the {@see self::report()}, with the rows.
     *
     * The free texts are not in the rows : the keys of those that hold one are given beside, to be read by somebody.
     *
     * @param PrivacySubject $subject Who the data are about.
     *
     * @return list<array<string, mixed>> The places, each with {@see PrivacyField::ROWS} and {@see PrivacyField::REVIEW_KEYS}.
     *                                    The total tells when rows were left out.
     *
     * @throws PrivacyInvalidException When somebody chosen is not there.
     * @throws Throwable               When the base cannot be read.
     */
    public function export( PrivacySubject $subject ) :array
    {
        $values = $this->valuesOf( $subject ) ;
        $places = [] ;

        foreach( $this->registry->places as $place )
        {
            $entry  = $this->measure( $place , $values ) ;
            $shown  = $place->isListed() && $entry[ PrivacyField::TOTAL ] > 0 ;
            $toRead = $entry[ PrivacyField::REVIEW ] > 0 ;

            $places[] =
            [
                ...$entry ,
                PrivacyField::ROWS        => $shown  ? $this->rowsOf( $place , $values )       : [] ,
                PrivacyField::REVIEW_KEYS => $toRead ? $this->keysToReview( $place , $values ) : [] ,
            ] ;
        }

        return $places ;
    }

    /**
     * Tells what is kept about a person, without showing it.
     *
     * @param PrivacySubject $subject Who the data are about.
     *
     * @return list<array<string, mixed>> The places, in the order of the registry, those that hold nothing included : their name,
     *                                    title, retention, total, first and last dates, and how many rows hold a free text to read.
     *
     * @throws PrivacyInvalidException When somebody chosen is not there.
     * @throws Throwable               When the base cannot be read.
     */
    public function report( PrivacySubject $subject ) :array
    {
        $values = $this->valuesOf( $subject ) ;

        return array_map( fn( PrivacyPlace $place ) :array => $this->measure( $place , $values ) , $this->registry->places ) ;
    }

    /**
     * Looks for the records that have an email address : the whole address, whatever its case.
     *
     * @param string $email The address.
     *
     * @return array<string, array<string, mixed>> For each kind, {@see PrivacyField::ROWS} and {@see PrivacyField::MORE}.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function searchByEmail( string $email ) :array
    {
        $email = PrivacySubject::normalize( $email ) ;

        return $this->search( static function( PrivacyKind $kind , array &$binds ) use ( $email ) :?string
        {
            if( $email === null || $kind->emails === [] )
            {
                return null ;
            }

            $bind = aqlBind( $email , $binds , self::BIND ) ;

            return self::either( array_map
            (
                static fn( string $path ) :string => self::whereEmail( $path , $bind ) ,
                $kind->emails
            )) ;
        }) ;
    }

    /**
     * Looks for the records that have a name, as a list searched on it does.
     *
     * @param string $name The name, or a part of it.
     *
     * @return array<string, array<string, mixed>> For each kind, {@see PrivacyField::ROWS} and {@see PrivacyField::MORE}.
     *
     * @throws Throwable When the base cannot be read.
     */
    public function searchByName( string $name ) :array
    {
        return $this->search( static function( PrivacyKind $kind , array &$binds ) use ( $name ) :?string
        {
            return $kind->model->prepareSearch( $name , $binds , $kind->searchable ) ;
        }) ;
    }

    /**
     * Writes the conditions that a row is about the person.
     *
     * @param PrivacyPlace               $place  The place.
     * @param array<string, list<mixed>> $values The values of each source.
     * @param array<string, mixed>       $binds  The bind variables, completed.
     *
     * @return list<string>|null `null` when nothing the place is looked for in was given : it holds nothing to tell.
     *
     * @throws Throwable When a path or a bind variable is refused.
     */
    private function conditionsOf( PrivacyPlace $place , array $values , array &$binds ) :?array
    {
        $matches = $this->matches( $place->match , $values , $binds ) ;

        if( $matches === [] )
        {
            return null ;
        }

        $others = $this->matches( $place->except , $values , $binds ) ;

        return
        [
            self::either( $matches ) ,
            ...array_map( static fn( string $condition ) :string => logicalNot( $condition , true ) , $others ) ,
            ...$place->conditions ,
        ] ;
    }

    /**
     * Tells a date as text.
     *
     * @param mixed $value What dates a row : a date, or a year, that a base may hold as a number.
     *
     * @return string|null The date or the year ; `null` when it is neither.
     */
    private static function dateOf( mixed $value ) :?string
    {
        return is_string( $value ) || is_int( $value ) ? (string) $value : null ;
    }

    /**
     * Writes the condition that one of several conditions holds.
     *
     * @param list<string> $conditions The conditions, one at least.
     *
     * @return string Between parentheses, so that it stands beside others.
     */
    private static function either( array $conditions ) :string
    {
        return betweenParentheses( (string) joinConditions( $conditions , Logic::OR ) , trim : false ) ;
    }

    /**
     * Reads the keys of the rows that hold a free text. Some do : the rows were counted.
     *
     * @param PrivacyPlace               $place  The place.
     * @param array<string, list<mixed>> $values The values of each source.
     *
     * @return list<string> The last ones first, as many as the rows of an export at most.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function keysToReview( PrivacyPlace $place , array $values ) :array
    {
        $binds      = [] ;
        $conditions = $this->conditionsOf( $place , $values , $binds ) ?? [] ;

        return array_column( $place->model->list
        ([
            Arango::CONDITIONS   => [ ...$conditions , self::whereText( $place->review ) ] ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => $this->maxRows ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
            Arango::SORT         => self::lastFirst( $place ) ,
        ]) , Schema::_KEY ) ;
    }

    /**
     * Writes the order of the rows of a place.
     *
     * @param PrivacyPlace $place The place.
     *
     * @return list<string> The last ones first, then their key.
     */
    private static function lastFirst( PrivacyPlace $place ) :array
    {
        return array_map
        (
            static fn( string $attribute ) :string => aqlDesc( key( $attribute , AQL::DOC ) ) ,
            array_values( array_filter( [ $place->date , Schema::_KEY ] ) )
        ) ;
    }

    /**
     * Writes a condition for each path that has something to be looked for.
     *
     * @param array<string, string|list<string>> $paths  The paths, with their source or their sources.
     * @param array<string, list<mixed>>         $values The values of each source.
     * @param array<string, mixed>               $binds  The bind variables, completed.
     *
     * @return list<string>
     *
     * @throws Throwable When a path or a bind variable is refused.
     */
    private function matches( array $paths , array $values , array &$binds ) :array
    {
        $conditions = [] ;

        foreach( $paths as $path => $sources )
        {
            foreach( (array) $sources as $source )
            {
                $found = $values[ $source ] ?? [] ;

                if( $found === [] )
                {
                    continue ;
                }

                $isGiven = $source === PrivacyPlace::EMAIL ;
                $isEmail = $this->registry->isEmail( $source ) ;
                $bind    = aqlBind( $isGiven ? $found[ 0 ] : $found , $binds , self::BIND . count( $binds ) ) ;

                $conditions[] = $isGiven
                              ? self::whereEmail( $path , $bind )
                              : whereAnyValue
                                (
                                    $path ,
                                    static fn( string $value ) :string => in( $isEmail ? lower( $value ) : $value , $bind ) ,
                                ) ;
            }
        }

        return $conditions ;
    }

    /**
     * Counts what a place holds about the person, and dates it.
     *
     * @param PrivacyPlace               $place  The place.
     * @param array<string, list<mixed>> $values The values of each source.
     *
     * @return array<string, mixed> What the {@see self::report()} tells of it.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function measure( PrivacyPlace $place , array $values ) :array
    {
        $binds      = [] ;
        $conditions = $this->conditionsOf( $place , $values , $binds ) ;
        $row        = null ;

        if( $conditions !== null )
        {
            $aggregate = [ PrivacyField::TOTAL => length( 1 ) ] ;

            if( $place->date !== null )
            {
                $date = key( $place->date , AQL::DOC ) ;

                $aggregate[ PrivacyField::FROM ] = min( $date ) ;
                $aggregate[ PrivacyField::TO   ] = max( $date ) ;
            }

            if( $place->review !== [] )
            {
                $aggregate[ PrivacyField::REVIEW ] = sum( ternary( self::whereText( $place->review ) , 1 , 0 ) ) ;
            }

            $row = $place->model->list
            ([
                Arango::CONDITIONS => $conditions ,
                Arango::BINDS      => $binds ,
                Arango::COLLECT    => [ AQL::AGGREGATE => $aggregate ] ,
            ])
            [ 0 ] ?? null ;
        }

        return
        [
            PrivacyField::NAME      => $place->name ,
            PrivacyField::TITLE     => $place->title ,
            PrivacyField::RETENTION => $place->retention ,
            PrivacyField::LISTED    => $place->isListed() ,
            PrivacyField::TOTAL     => (int) ( $row->{ PrivacyField::TOTAL } ?? 0 ) ,
            PrivacyField::FROM      => self::dateOf( $row->{ PrivacyField::FROM } ?? null ) ,
            PrivacyField::TO        => self::dateOf( $row->{ PrivacyField::TO   } ?? null ) ,
            PrivacyField::REVIEW    => (int) ( $row->{ PrivacyField::REVIEW } ?? 0 ) ,
        ] ;
    }

    /**
     * Reads the rows of a place, as they are shown.
     *
     * @param PrivacyPlace               $place  The place.
     * @param array<string, list<mixed>> $values The values of each source.
     *
     * @return list<mixed> The last ones first.
     *
     * @throws Throwable When the base cannot be read.
     */
    private function rowsOf( PrivacyPlace $place , array $values ) :array
    {
        $binds = [] ;

        $rows = $place->model->list
        ([
            Arango::CONDITIONS   => $this->conditionsOf( $place , $values , $binds ) ?? [] ,
            Arango::BINDS        => $binds ,
            Arango::LIMIT        => $this->maxRows ,
            Arango::QUERY_FIELDS => $place->fields ,
            Arango::SORT         => self::lastFirst( $place ) ,
        ]) ;

        return $place->shape === null
             ? $rows
             : array_map( static fn( object $row ) :mixed => ( $place->shape )( $row , $values ) , $rows ) ;
    }

    /**
     * Looks for records in each kind.
     *
     * @param callable( PrivacyKind , array<string, mixed> ): (string|null) $where Writes the condition of a kind and completes its
     *                                                                            bind variables. With `null`, the kind gives
     *                                                                            nobody, never everybody.
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws Throwable When the base cannot be read.
     */
    private function search( callable $where ) :array
    {
        $found = [] ;

        foreach( $this->registry->kinds as $name => $kind )
        {
            $binds     = [] ;
            $condition = $where( $kind , $binds ) ;

            $rows = $condition === null ? [] : $kind->model->list
            ([
                Arango::CONDITIONS   => [ $condition , ...$kind->conditions ] ,
                Arango::BINDS        => $binds ,
                Arango::LIMIT        => $this->maxMatches + 1 , // one more, to know whether there are others
                Arango::QUERY_FIELDS => $kind->fields ,
                Arango::SORT         => array_map
                (
                    static fn( string $attribute ) :string => aqlAsc( key( $attribute , AQL::DOC ) ) ,
                    [ ...$kind->sort , Schema::_KEY ]
                ) ,
            ]) ;

            $found[ $name ] =
            [
                PrivacyField::ROWS => array_slice( $rows , 0 , $this->maxMatches ) ,
                PrivacyField::MORE => count( $rows ) > $this->maxMatches ,
            ] ;
        }

        return $found ;
    }

    /**
     * Reads the records chosen, and gives the values of each source.
     *
     * @param PrivacySubject $subject Who the data are about.
     *
     * @return array<string, list<mixed>> `[ 'users' => [ '42' ] , 'users.identifier' => [ 'abc' ] , 'email' => [ … ] ]`.
     *
     * @throws PrivacyInvalidException When a kind or a record is unknown.
     * @throws Throwable               When the base cannot be read.
     */
    private function valuesOf( PrivacySubject $subject ) :array
    {
        $errors = [] ;
        $values = $subject->email === null ? [] : [ PrivacyPlace::EMAIL => [ $subject->email ] ] ;

        foreach( $subject->keys as $name => $keys )
        {
            $kind = $this->registry->kinds[ $name ] ?? null ;

            if( $kind === null )
            {
                $errors[ $name ] = sprintf( '%s is unknown' , $name ) ;

                continue ;
            }

            $attributes = $this->registry->attributesOf( $name ) ;
            $binds      = [] ;
            $isChosen   = in( key( Schema::_KEY , AQL::DOC ) , aqlBind( $keys , $binds , self::BIND ) ) ;

            $records = $kind->model->list
            ([
                Arango::CONDITIONS   => [ $isChosen , ...$kind->conditions ] ,
                Arango::BINDS        => $binds ,
                Arango::QUERY_FIELDS => array_fill_keys( [ Schema::_KEY , ...$attributes ] , Filter::DEFAULT ) ,
            ]) ;

            foreach( array_diff( $keys , array_column( $records , Schema::_KEY ) ) as $key )
            {
                $path = $name . Char::DOT . $key ;

                $errors[ $path ] = sprintf( '%s is unknown' , $path ) ;
            }

            $values[ $name ] = $keys ;

            foreach( $attributes as $attribute )
            {
                $read   = array_map( static fn( object $record ) :mixed => $record->{ $attribute } ?? null , $records ) ;
                $source = $name . Char::DOT . $attribute ;

                if( $this->registry->isEmail( $source ) )
                {
                    $read = array_map
                    (
                        static fn( mixed $value ) :?string => is_string( $value ) ? PrivacySubject::normalize( $value ) : null ,
                        $read
                    ) ;
                }

                $values[ $source ] = array_values( array_filter( $read , static fn( mixed $value ) :bool => $value !== null ) ) ;
            }
        }

        if( $errors !== [] )
        {
            throw new PrivacyInvalidException( $errors ) ;
        }

        return $values ;
    }

    /**
     * Writes the condition that a path holds an email address, whatever its case.
     *
     * @param string $path The path.
     * @param string $bind The bind variable of the address, in lower case.
     *
     * @return string
     *
     * @throws Throwable When the path is refused.
     */
    private static function whereEmail( string $path , string $bind ) :string
    {
        return whereAnyValue( $path , static fn( string $value ) :string => equal( lower( $value ) , $bind ) ) ;
    }

    /**
     * Writes the condition that one of several paths holds a text.
     *
     * @param list<string> $paths The paths, one at least.
     *
     * @return string
     *
     * @throws Throwable When a path is refused.
     */
    private static function whereText( array $paths ) :string
    {
        $isText = static fn( string $value ) :string => greaterThan( length( trim( toString( $value ) ) ) , 0 ) ;

        return self::either( array_map( static fn( string $path ) :string => whereAnyValue( $path , $isText ) , $paths ) ) ;
    }
}
