<?php

namespace tests\oihana\api\legal ;

use Closure ;

use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\ConflictException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

/**
 * Texts, versions, or answers, kept in memory : a key is taken once, and a write asks the condition of
 * {@see \oihana\api\legal\LegalRegister} as the base does.
 *
 * @package tests\oihana\api\legal
 * @author  Marc Alcaraz
 */
final class LegalModel extends Documents
{
    /**
     * Creates the model.
     */
    public function __construct()
    {
        $this->queryId = 'texts' ;
    }

    /**
     * What happens just before the next write : what somebody else does at the same moment.
     */
    public ?Closure $before = null ;

    /**
     * Whether the next removal meets a write of somebody else.
     */
    public bool $conflict = false ;

    /**
     * The error the next insertion meets, if any.
     */
    public ?int $error = null ;

    /**
     * The options of the last write.
     */
    public mixed $options = null ;

    /**
     * The documents, by their key.
     *
     * @var array<string, array<string, mixed>>
     */
    public array $rows = [] ;

    /**
     * What was searched : the key of each document read, with the words.
     *
     * @var list<array{ 0 : string , 1 : string }>
     */
    public array $searches = [] ;

    /**
     * How many writes were made : it gives the dates.
     */
    private int $writes = 0 ;

    /**
     * @param array<array-key, mixed> $init
     */
    public function delete( array $init = [] ) :?object
    {
        if( $this->conflict )
        {
            throw new ConflictException() ;
        }

        if( isset( $init[ Arango::KEY ] ) )
        {
            $this->rows = array_filter( $this->rows , static fn( array $row ) :bool => ( $row[ $init[ Arango::KEY ] ] ?? null ) !== $init[ Arango::VALUE ] ) ;

            return null ;
        }

        $row = $this->find( $init ) ;

        if( $row !== null )
        {
            unset( $this->rows[ $init[ Arango::VALUE ] ] ) ;
        }

        return $row ;
    }

    /**
     * @param array<array-key, mixed> $init
     */
    public function get( array $init = [] ) :?object
    {
        $found = $this->find( $init ) ;

        return $found === null ? null : self::read( (array) $found , $init ) ;
    }

    /**
     * @param array<array-key, mixed> $init
     */
    public function insert( array $init = [] ) :object
    {
        $this->meanwhile() ;

        $row = $init[ Arango::DOC ] ;
        $key = $row[ Schema::_KEY ] ;

        if( $this->error !== null || isset( $this->rows[ $key ] ) )
        {
            throw new ArangoException( 'refused' , $this->error ?? ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED ) ;
        }

        $this->options      = $init[ Arango::OPTIONS ] ;
        $this->rows[ $key ] = [ ...array_filter( $row , static fn( mixed $value ) :bool => $value !== null ) , Schema::MODIFIED => $this->date() ] ;

        return (object) $this->rows[ $key ] ;
    }

    /**
     * @param array<array-key, mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        return array_values( array_map( static fn( array $row ) :object => self::read( $row , $init ) , array_filter( $this->rows , fn( array $row ) :bool => $this->holds( $row , $init ) ) ) ) ;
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
     */
    private function find( array $init ) :?object
    {
        $row = $this->rows[ $init[ Arango::VALUE ] ] ?? null ;

        return $row !== null && $this->holds( $row , $init ) ? (object) $row : null ;
    }

    /**
     * Whether a document holds what the conditions ask : each one is `doc.field == @value`, or `doc.field IN @values`. A search is
     * a text found in one of {@see Documents::$searchable} : `text.fr` is the French of `text`. Without one, everything holds it, as
     * with the library.
     *
     * @param array<string, mixed>    $row
     * @param array<array-key, mixed> $init
     */
    private function holds( array $row , array $init ) :bool
    {
        foreach( $init[ Arango::CONDITIONS ] ?? [] as $condition )
        {
            if( sscanf( $condition , 'doc.%s %s @%s' , $field , $operator , $bind ) !== 3 )
            {
                return false ;
            }

            $value = $row[ $field ] ?? null ;
            $asked = $init[ Arango::BINDS ][ $bind ] ;

            if( $operator === 'IN' ? !in_array( $value , $asked , true ) : $value !== $asked )
            {
                return false ;
            }
        }

        $search = $init[ Arango::SEARCH ] ?? null ;

        if( $search === null || $this->searchable === [] )
        {
            return true ;
        }

        $this->searches[] = [ $row[ Schema::_KEY ] , $search ] ;

        return array_any( $this->searchable , static function( string $path ) use ( $row , $search ) :bool
        {
            [ $field , $language ] = [ ...explode( '.' , $path ) , null ] ;

            $text = $language === null ? $row[ $field ] ?? '' : $row[ $field ][ $language ] ?? '' ;

            return str_contains( $text , $search ) ;
        }) ;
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
     * Returns the fields that are asked, and them alone : null when the document does not hold one.
     *
     * @param array<string, mixed>    $row
     * @param array<array-key, mixed> $init
     */
    private static function read( array $row , array $init ) :object
    {
        $fields = $init[ Arango::QUERY_FIELDS ] ?? null ;

        return (object) ( $fields === null ? $row : [ ...array_fill_keys( array_keys( $fields ) , null ) , ...array_intersect_key( $row , $fields ) ] ) ;
    }
}
