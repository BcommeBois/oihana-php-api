<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\enums\MediaShareLinkField ;
use oihana\api\medias\MediaShareLinks ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaShareLink ;

/**
 * An in-memory model of the share links, for the tests of {@see MediaShareLinks} : a query keeps what its bind variables
 * name.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
final class MediaShareLinksModel implements DeleteModel , GetModel , InsertModel , ListModel , UpdateModel
{
    use ReadsDocuments ;

    /**
     * The class of the documents, as `AQL::SCHEMA` gives it to a model ; null : plain objects.
     *
     * @var class-string|null
     */
    public ?string $schema = MediaShareLink::class ;

    /**
     * The links, by key.
     *
     * @var array<array-key, array<string, mixed>>
     */
    public array $links = [] ;

    /**
     * Whether each update touched the date of change.
     *
     * @var list<bool>
     */
    public array $touches = [] ;

    /**
     * The key of the next link.
     */
    private int $next = 9001 ;

    /**
     * @param array<string, mixed> $init
     *
     * @return list<object>
     */
    public function delete( array $init = [] ) :array
    {
        $removed = [] ;

        foreach ( (array) ( $init[ Arango::VALUE ] ?? [] ) as $key )
        {
            if ( is_string( $key ) && isset( $this->links[ $key ] ) )
            {
                $removed[] = $this->document( $this->links[ $key ] ) ;
                unset( $this->links[ $key ] ) ;
            }
        }

        return $removed ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function exist( array $init = [] ) :bool
    {
        return $this->get( $init ) !== null ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function get( array $init = [] ) :?object
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        return is_string( $key ) && isset( $this->links[ $key ] ) ? $this->document( $this->links[ $key ] ) : null ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function insert( array $init = [] ) :object
    {
        $key  = (string) $this->next++ ;
        $link = [ Schema::_KEY => $key , Schema::CREATED => '2027-01-12T08:00:00.' . $key . 'Z' ] ;

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $link[ (string) $name ] = $value ;
        }

        $this->links[ $key ] = $link ;

        return $this->document( $link ) ;
    }

    /**
     * @param array<string, mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $binds  = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $limit  = $init[ Arango::LIMIT ] ?? null ;
        $before = $binds[ MediaShareLinks::BIND_BEFORE ] ?? null ;
        $found  = [] ;

        foreach ( $this->links as $link )
        {
            $kept = match ( true )
            {
                isset( $binds[ MediaShareLinks::BIND_AUTHOR ] ) && ( $link[ Schema::AUTHOR ] ?? null ) !== $binds[ MediaShareLinks::BIND_AUTHOR ]                                    => false ,
                isset( $binds[ MediaShareLinks::BIND_OBJECT ] ) && !in_array( $link[ MediaShareLinkField::OBJECT ] ?? null , (array) $binds[ MediaShareLinks::BIND_OBJECT ] , true ) => false ,
                isset( $binds[ MediaShareLinks::BIND_TYPE   ] ) && ( $link[ Schema::ADDITIONAL_TYPE ] ?? null ) !== $binds[ MediaShareLinks::BIND_TYPE ]                            => false ,
                $before !== null && ( $link[ MediaShareLinkField::EXPIRES ] ?? null ) >= $before                                                                                     => false ,
                default                                                                                                                                                              => true ,
            } ;

            if ( $kept )
            {
                $found[] = $this->document( $link ) ;
            }
        }

        return is_int( $limit ) ? array_slice( $found , 0 , $limit ) : $found ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function update( array $init = [] ) :?object
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        if ( !is_string( $key ) || !isset( $this->links[ $key ] ) )
        {
            return null ;
        }

        $doc = $init[ Arango::DOC ] ?? [] ;

        if ( is_string( $doc ) )
        {
            return $this->count( $key , $doc , (array) ( $init[ Arango::CONDITIONS ] ?? [] ) ) ;
        }

        $this->touches[] = ( $init[ Arango::TOUCH ] ?? true ) === true ;

        foreach ( (array) $doc as $name => $value )
        {
            $this->links[ $key ][ (string) $name ] = $value ;
        }

        return $this->document( $this->links[ $key ] ) ;
    }

    /**
     * Counts a download or a file taken, or gives one back, as the base does with these expressions and no other.
     *
     * @param array<mixed> $conditions
     */
    private function count( string $key , string $doc , array $conditions ) :?object
    {
        if ( preg_match( '/^\{files:doc\.files ([+-]) 1,bytes:doc\.bytes \1 (\d+)\}$/' , str_replace( ', ' , ',' , $doc ) , $file ) === 1 )
        {
            return $this->countFile( $key , $file[ 1 ] , (int) $file[ 2 ] , array_values( $conditions ) ) ;
        }

        $downloads = $this->links[ $key ][ MediaShareLinkField::DOWNLOADS     ] ?? null ;
        $downloads = is_int( $downloads ) ? $downloads : 0 ;
        $most      = $this->links[ $key ][ MediaShareLinkField::MAX_DOWNLOADS ] ?? null ;

        [ $step , $holds ] = match ( [ $doc , ...array_values( $conditions ) ] )
        {
            [ '{downloads:doc.downloads + 1}' , '(doc.maxDownloads == null || doc.downloads < doc.maxDownloads)' ] => [  1 , $most === null || $downloads < $most ] ,
            [ '{downloads:doc.downloads - 1}' , 'doc.downloads > 0'                                              ] => [ -1 , $downloads > 0                       ] ,
        } ;

        if ( !$holds )
        {
            return null ;
        }

        $this->touches[] = false ;

        $this->links[ $key ][ MediaShareLinkField::DOWNLOADS ] = $downloads + $step ;

        return $this->document( $this->links[ $key ] ) ;
    }

    /**
     * Counts a file taken, or gives one back.
     *
     * @param list<mixed> $conditions
     */
    private function countFile( string $key , string $sign , int $size , array $conditions ) :?object
    {
        [ $files , $bytes , $maxFiles , $maxBytes ] = array_map
        (
            fn( string $field ) :int => is_int( $this->links[ $key ][ $field ] ?? null ) ? $this->links[ $key ][ $field ] : 0 ,
            [ MediaShareLinkField::FILES , MediaShareLinkField::BYTES , MediaShareLinkField::MAX_FILES , MediaShareLinkField::MAX_TOTAL_BYTES ]
        ) ;

        $holds = match ( [ $sign , ...$conditions ] )
        {
            [ '+' , 'doc.files < doc.maxFiles' , "doc.bytes + $size <= doc.maxTotalBytes" ] => $files < $maxFiles && $bytes + $size <= $maxBytes ,
            [ '-' , 'doc.files > 0'            , "doc.bytes >= $size"                     ] => $files > 0 && $bytes >= $size ,
        } ;

        if ( !$holds )
        {
            return null ;
        }

        $step = $sign === '+' ? 1 : -1 ;

        $this->touches[] = false ;

        $this->links[ $key ][ MediaShareLinkField::FILES ] = $files + $step ;
        $this->links[ $key ][ MediaShareLinkField::BYTES ] = $bytes + $step * $size ;

        return $this->document( $this->links[ $key ] ) ;
    }
}
