<?php

namespace tests\oihana\api\help ;

use Closure ;

use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\ConflictException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Field ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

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
     * Whether the last write of several documents left their date as it was.
     */
    public bool $untouched = false ;

    /**
     * How many writes were made : it gives the dates and the keys.
     */
    private int $writes = 0 ;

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
     * @param array<array-key, mixed> $init
     */
    public function get( array $init = [] ) :?object
    {
        $row = $this->find( $init ) ;

        return $row === null ? null : $this->read( $row , $init ) ;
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
     * Whether a document holds what the conditions ask : each one is `doc.field == @value`, where the field may be `draft.modified`,
     * or `doc.field IN @values`.
     *
     * @param array<string, mixed>    $row
     * @param array<array-key, mixed> $init
     */
    private static function holds( array $row , array $init ) :bool
    {
        foreach( $init[ Arango::CONDITIONS ] ?? [] as $condition )
        {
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
     * Returns the fields that are asked, and them alone : null when the document does not hold one. A draft and a subject
     * that is joined are tables, as the base gives them.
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

        if( is_array( $read[ 'draft' ] ?? null ) )
        {
            $asked = $fields[ 'draft' ][ Field::FIELDS ] ?? $read[ 'draft' ] ;

            $read[ 'draft' ] = array_intersect_key( $read[ 'draft' ] , $asked ) ;
        }

        return (object) $read ;
    }
}
