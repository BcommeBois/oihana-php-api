<?php

namespace tests\oihana\api\help ;

use Closure ;

use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\ConflictException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use function oihana\core\strings\latinize ;

/**
 * Guides, contents published, or subjects, kept in memory : a key is taken once, and a write asks the conditions of
 * {@see \oihana\api\help\HelpRegister} as the base does.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
final class HelpModel extends Documents
{
    /**
     * Creates the model.
     *
     * @param array<string, array<string, mixed>> $rows     The documents, by their key.
     * @param array<string, array<string, mixed>> $subjects The subjects that are joined, by their key.
     */
    public function __construct( public array $rows = [] , private readonly array $subjects = [] )
    {
        $this->queryId = 'help' ;
    }

    /**
     * What happens just before the next write, or the next page that is read : what somebody else does at the same moment, or a refusal.
     */
    public ?Closure $before = null ;

    /**
     * What the last list, or the last count of the facets, was asked.
     *
     * @var array<array-key, mixed>
     */
    public array $asked = [] ;

    /**
     * The keys a search finds when fewer words are enough, by how many are asked.
     *
     * @var array<int, list<string>>
     */
    public array $closest = [] ;

    /**
     * Whether the next removal meets a write of somebody else.
     */
    public bool $conflict = false ;

    /**
     * The error the next insertion meets, if any.
     */
    public ?int $error = null ;

    /**
     * The keys a search finds, the best one first.
     *
     * @var list<string>
     */
    public array $found = [] ;

    /**
     * The options of the last write.
     */
    public mixed $options = null ;

    /**
     * Whether the last write of several documents, or of a value they all hold, left their date as it was.
     */
    public bool $untouched = false ;

    /**
     * How many words each search asked for ; `null` for all of them.
     *
     * @var list<int|null>
     */
    public array $words = [] ;

    /**
     * How many writes were made : it gives the dates and the keys.
     */
    private int $writes = 0 ;

    /**
     * Takes a value out of the list every document holds.
     *
     * @param array<array-key, mixed> $init
     */
    public function arrayPurgeRef( array $init = [] ) :int
    {
        if( $this->error !== null )
        {
            throw new ArangoException( 'refused' , $this->error ) ;
        }

        $this->untouched = ( $init[ Arango::TOUCH ] ?? true ) === false ;

        $field = $init[ Arango::FIELD ] ;
        $held  = array_filter( $this->rows , static fn( array $row ) :bool => in_array( $init[ Arango::VALUE ] , $row[ $field ] ?? [] , true ) ) ;

        foreach( $held as $key => $row )
        {
            $this->rows[ $key ][ $field ] = array_values( array_diff( $row[ $field ] , [ $init[ Arango::VALUE ] ] ) ) ;
        }

        return count( $held ) ;
    }

    /**
     * Removes one document, or several.
     *
     * @param array<array-key, mixed> $init
     */
    public function delete( array $init = [] ) :?object
    {
        if( $this->conflict )
        {
            throw new ConflictException() ;
        }

        $removed = null ;

        foreach( (array) $init[ Arango::VALUE ] as $key )
        {
            $removed = isset( $this->rows[ $key ] ) ? (object) $this->rows[ $key ] : $removed ;

            unset( $this->rows[ $key ] ) ;
        }

        return $removed ;
    }

    /**
     * Counts nothing : it tells what it is asked.
     *
     * @param array<array-key, mixed> $init
     *
     * @return array<string, list<mixed>>
     */
    public function facetCounts( array $init = [] ) :array
    {
        $this->asked = $init ;

        return array_fill_keys( $init[ Arango::FACET_COUNTS ] , [] ) ;
    }

    /**
     * @param array<array-key, mixed> $init
     */
    public function get( array $init = [] ) :?object
    {
        $row = $this->find( $init ) ;

        return $row === null ? null : $this->read( $row , $init ) ;
    }

    /**
     * Tells which words answer a question, as {@see \oihana\api\search\SearchMatcher} asks it : without accents, by the start of the
     * word, a part of it or a typo.
     *
     * @param array<string, mixed> $bindVars
     * @param array<string, mixed> $options
     * @param array<string, mixed> $context
     *
     * @return list<array{string, list<string>}>
     */
    public function getResult( string $query , array $bindVars = [] , array $options = [] , bool $raw = false , mixed $schema = null , array $context = [] ) :array
    {
        $this->asked = $bindVars ;

        $answers = [] ;

        foreach( $bindVars[ 'words' ] as $word )
        {
            $plain = static fn( string $text ) :string => rtrim( latinize( $text ) , 's' ) ;
            $found = array_filter( $bindVars[ 'asked' ] , static fn( array $one ) :bool =>
                $plain( $word ) === $plain( $one[ 'word' ] )
                || ( $one[ 'part' ] && str_contains( $plain( $word ) , $plain( $one[ 'word' ] ) ) )
                || ( $one[ 'typo' ] && levenshtein( $plain( $word ) , $plain( $one[ 'word' ] ) ) <= 1 ) ) ;

            if( $found !== [] )
            {
                $answers[] = [ $word , array_column( $found , 'word' ) ] ;
            }
        }

        return $answers ;
    }

    /**
     * Keeps a document. As the base does, it leaves out what is null, and gives a key to one that has none.
     *
     * @param array<array-key, mixed> $init
     */
    public function insert( array $init = [] ) :object
    {
        $this->meanwhile() ;

        $row = $init[ Arango::DOC ] ;
        $key = $row[ Schema::_KEY ] ?? (string) ( 100 + $this->writes ) ;

        if( $this->error !== null || isset( $this->rows[ $key ] ) )
        {
            throw new ArangoException( 'refused' , $this->error ?? ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED ) ;
        }

        $this->options      = $init[ Arango::OPTIONS ] ?? null ;
        $this->rows[ $key ] =
        [
            ...array_filter( $row , static fn( mixed $value ) :bool => $value !== null ) ,
            Schema::_KEY     => $key ,
            Schema::MODIFIED => $this->date() ,
        ] ;

        return (object) $this->rows[ $key ] ;
    }

    /**
     * @param array<array-key, mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $rows = array_filter( $this->rows , static fn( array $row ) :bool => self::holds( $row , $init ) ) ;

        if( isset( $init[ Arango::SEARCH ] ) )
        {
            $this->words[] = $words = $init[ Arango::SEARCH_WORDS ] ?? null ;

            $found = array_flip( $words === null ? $this->found : $this->closest[ $words ] ?? [] ) ;
            $rows  = array_intersect_key( array_replace( $found , $rows ) , $found , $rows ) ;
        }

        if( array_key_exists( Arango::SEARCH , $init ) )
        {
            $this->asked = $init ;
            $this->meanwhile() ;
        }

        return array_values( array_map( fn( array $row ) :object => $this->read( $row , $init ) , $rows ) ) ;
    }

    /**
     * @param array<array-key, mixed> $init
     */
    public function update( array $init = [] ) :?object
    {
        $this->meanwhile() ;

        if( $this->find( $init ) === null )
        {
            return null ;
        }

        $key = $init[ Arango::VALUE ] ;

        $this->options      = $init[ Arango::OPTIONS ] ;
        $this->rows[ $key ] = [ ...$this->rows[ $key ] , ...$init[ Arango::DOC ] , Schema::MODIFIED => $this->date() ] ;

        return (object) $this->rows[ $key ] ;
    }

    /**
     * Changes several documents, all of them or none.
     *
     * @param array<array-key, mixed> $init
     *
     * @return list<object>
     */
    public function updateMany( array $init = [] ) :array
    {
        $this->meanwhile() ;

        if( $this->error !== null || array_diff_key( $init[ Arango::DOCUMENTS ] , $this->rows ) !== [] )
        {
            throw new ArangoException( 'refused' , $this->error ?? ErrorCode::ARANGO_DOCUMENT_NOT_FOUND ) ;
        }

        $this->untouched = ( $init[ Arango::TOUCH ] ?? true ) === false ;

        foreach( $init[ Arango::DOCUMENTS ] as $key => $patch )
        {
            $this->rows[ $key ] = [ ...$this->rows[ $key ] , ...$patch ] ;
        }

        return [] ;
    }

    /**
     * Returns another date each time.
     */
    private function date() :string
    {
        return sprintf( '2030-01-01T00:00:00.%03dZ' , ++$this->writes ) ;
    }

    /**
     * Returns the document of a key, when it holds what is asked.
     *
     * @param array<array-key, mixed> $init
     *
     * @return array<string, mixed>|null
     */
    private function find( array $init ) :?array
    {
        $row = $this->rows[ $init[ Arango::VALUE ] ] ?? null ;

        return $row !== null && self::holds( $row , $init ) ? $row : null ;
    }

    /**
     * Whether somebody the binds name reads a document, as {@see \oihana\api\helpers\audience\audienceCondition()} asks it.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $binds
     */
    private static function hasReader( array $row , string $condition , array $binds ) :bool
    {
        $profiles = $row[ 'profiles' ] ?? [] ;
        $roles    = $row[ 'roles'    ] ?? [] ;
        $users    = $row[ 'users'    ] ?? [] ;

        if( ( $row[ 'restricted' ] ?? null ) !== true && $profiles === [] && $roles === [] && $users === [] )
        {
            return true ;
        }

        $asked   = static fn( string $pattern ) :mixed => preg_match( $pattern , $condition , $found ) === 1 ? $binds[ $found[ 1 ] ] : null ;
        $profile = array_intersect( $profiles , $asked( '/doc\.profiles ANY IN @(\w+)/' ) ?? [] ) !== [] ;
        $role    = array_intersect( $roles , $asked( '/doc\.roles ANY IN @(\w+)/' ) ?? [] ) !== [] ;
        $user    = in_array( $asked( '/@(\w+) IN doc\.users/' ) , $users , true ) ;

        return $profile || $role || $user ;
    }

    /**
     * Whether a document holds what the conditions ask : each one is `doc.field == @value`, where the field may be `draft.modified`,
     * `doc.field IN @values`, or the one of its readers.
     *
     * @param array<string, mixed>    $row
     * @param array<array-key, mixed> $init
     */
    private static function holds( array $row , array $init ) :bool
    {
        foreach( $init[ Arango::CONDITIONS ] ?? [] as $condition )
        {
            if( str_contains( $condition , 'doc.restricted' ) )
            {
                if( !self::hasReader( $row , $condition , $init[ Arango::BINDS ] ) )
                {
                    return false ;
                }

                continue ;
            }

            $among = sscanf( $condition , 'doc.%s IN @%s' , $path , $bind ) === 2 ;

            if( !$among && sscanf( $condition , 'doc.%s == @%s' , $path , $bind ) !== 2 )
            {
                return false ;
            }

            $value = array_reduce( explode( '.' , $path ) , static fn( mixed $from , string $field ) :mixed => $from[ $field ] ?? null , $row ) ;

            if( !in_array( $value , $among ? $init[ Arango::BINDS ][ $bind ] : [ $init[ Arango::BINDS ][ $bind ] ] , true ) )
            {
                return false ;
            }
        }

        return true ;
    }

    /**
     * Lets somebody else write first, once.
     */
    private function meanwhile() :void
    {
        [ $before , $this->before ] = [ $this->before , null ] ;

        if( $before !== null )
        {
            $before() ;
        }
    }

    /**
     * Returns the fields that are asked, and them alone : null when the document does not hold one. A draft, a subject that is
     * joined and a list that is are tables, as the base gives them.
     *
     * @param array<string, mixed>    $row
     * @param array<array-key, mixed> $init
     */
    private function read( array $row , array $init ) :object
    {
        $fields = $init[ Arango::QUERY_FIELDS ] ;
        $read   = [ ...array_fill_keys( array_keys( $fields ) , null ) , ...array_intersect_key( $row , $fields ) ] ;

        if( is_array( $fields[ 'about' ] ?? null ) && isset( $this->subjects[ $read[ 'about' ] ] ) )
        {
            $read[ 'about' ] = $this->subjects[ $read[ 'about' ] ] ;
        }

        foreach( array_keys( $fields , Filter::JOINS , true ) as $list )
        {
            $joined = static fn( string $key ) :array => [ '_key' => $key , 'alternateName' => [ 'fr' => 'Nom ' . $key , 'en' => 'Name ' . $key ] ] ;

            $read[ $list ] = array_map( $joined , $read[ $list ] ?? [] ) ;
        }

        if( is_array( $read[ 'draft' ] ?? null ) )
        {
            $asked = $fields[ 'draft' ][ Field::FIELDS ] ?? $read[ 'draft' ] ;

            $read[ 'draft' ] = array_intersect_key( $read[ 'draft' ] , $asked ) ;
        }

        return (object) $read ;
    }
}
