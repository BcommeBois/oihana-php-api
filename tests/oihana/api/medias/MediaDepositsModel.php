<?php

namespace tests\oihana\api\medias ;

use Closure ;
use RuntimeException ;

use oihana\api\medias\enums\MediaDepositField ;
use oihana\api\medias\MediaDeposits ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\DeleteModel ;
use oihana\models\interfaces\GetModel ;
use oihana\models\interfaces\InsertModel ;
use oihana\models\interfaces\ListModel ;
use oihana\models\interfaces\UpdateModel ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\medias\MediaDeposit ;

/**
 * An in-memory model of the files sent by the share links, for the tests of {@see MediaDeposits} : it knows the conditions the
 * waiting room asks, and no other.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
final class MediaDepositsModel implements DeleteModel , GetModel , InsertModel , ListModel , UpdateModel
{
    use ReadsDocuments ;

    /**
     * The files counted by folder.
     */
    private const array BY_FOLDER = [ AQL::ASSIGN => [ 'isPartOf' => 'doc.isPartOf' ] , AQL::WITH_COUNT => 'count' ] ;

    /**
     * What the deposits to examine hold.
     */
    private const string DUE = '(doc.examined == null || doc.examined < @mediaDepositsAgain || (doc.examined < @mediaDepositsStopped && doc.reason IN @mediaDepositsReasons))' ;

    /**
     * The class of the documents, as `AQL::SCHEMA` gives it to a model ; null : plain objects.
     *
     * @var class-string|null
     */
    public ?string $schema = MediaDeposit::class ;

    /**
     * What happens just before a deposit is inserted, once : another call, at the same instant.
     *
     * @var (Closure(string):void)|null
     */
    public ?Closure $before = null ;

    /**
     * The deposits, by key.
     *
     * @var array<array-key, array<string, mixed>>
     */
    public array $deposits = [] ;

    /**
     * The lists asked, one init array each.
     *
     * @var list<array<string, mixed>>
     */
    public array $lists = [] ;

    /**
     * Whether the base refuses to write.
     */
    public bool $fails = false ;

    /**
     * The date the deposits are written on.
     */
    public string $now = '2027-01-12T08:00:00.000Z' ;

    /**
     * @param array<string, mixed> $init
     */
    public function delete( array $init = [] ) :null
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        if ( is_string( $key ) )
        {
            unset( $this->deposits[ $key ] ) ;
        }

        return null ;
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

        return is_string( $key ) && isset( $this->deposits[ $key ] ) ? $this->document( $this->deposits[ $key ] ) : null ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function insert( array $init = [] ) :object
    {
        $deposit = [ Schema::CREATED => $this->now ] ;

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $deposit[ (string) $name ] = $value ;
        }

        $key    = is_string( $deposit[ Schema::_KEY ] ?? null ) ? $deposit[ Schema::_KEY ] : '' ;
        $before = $this->before ;

        $this->before = null ;

        if ( $before !== null )
        {
            $before( $key ) ;
        }

        if ( $this->fails || isset( $this->deposits[ $key ] ) )
        {
            throw new RuntimeException( 'unique constraint violated' ) ;
        }

        $this->deposits[ $key ] = $deposit ;

        return $this->document( $deposit ) ;
    }

    /**
     * @param array<string, mixed> $init
     *
     * @return list<object>
     */
    public function list( array $init = [] ) :array
    {
        $this->lists[] = $init ;

        $limit = $init[ Arango::LIMIT ] ?? null ;
        $found = array_values( array_filter( $this->deposits , fn( array $deposit ) :bool => self::holds( $deposit , $init ) ) ) ;

        if ( ( $init[ Arango::COLLECT ] ?? null ) === self::BY_FOLDER )
        {
            $counts = array_count_values( array_filter( array_column( $found , Schema::IS_PART_OF ) , is_string( ... ) ) ) ;

            return array_map( static fn( int|string $folder , int $count ) :object => (object) [ 'isPartOf' => (string) $folder , 'count' => $count ] , array_keys( $counts ) , $counts ) ;
        }

        $found = array_map( $this->document( ... ) , $found ) ;

        return is_int( $limit ) ? array_slice( $found , 0 , $limit ) : $found ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function update( array $init = [] ) :?object
    {
        $key = $init[ Arango::VALUE ] ?? null ;

        if ( !is_string( $key ) || !isset( $this->deposits[ $key ] ) || !self::holds( $this->deposits[ $key ] , $init ) )
        {
            return null ;
        }

        foreach ( (array) ( $init[ Arango::DOC ] ?? [] ) as $name => $value )
        {
            $this->deposits[ $key ][ (string) $name ] = $value ;
        }

        return $this->document( $this->deposits[ $key ] ) ;
    }

    /**
     * Whether a deposit holds all the conditions of a query.
     *
     * @param array<string, mixed> $deposit
     * @param array<string, mixed> $init
     */
    private static function holds( array $deposit , array $init ) :bool
    {
        $binds    = (array) ( $init[ Arango::BINDS ] ?? [] ) ;
        $examined = $deposit[ MediaDepositField::EXAMINED ] ?? null ;
        $reason   = $deposit[ MediaDepositField::REASON   ] ?? null ;

        foreach ( (array) ( $init[ Arango::CONDITIONS ] ?? [] ) as $condition )
        {
            $kept = match ( $condition )
            {
                'doc.status == @mediaDepositsStatus'     => ( $deposit[ MediaDepositField::STATUS ] ?? null ) === $binds[ MediaDeposits::BIND_STATUS ] ,
                'doc.status IN @mediaDepositsStatuses'   => in_array( $deposit[ MediaDepositField::STATUS ] ?? null , (array) $binds[ MediaDeposits::BIND_STATUSES ] , true ) ,
                'doc.isPartOf == @mediaDepositsFolder'   => ( $deposit[ Schema::IS_PART_OF ] ?? null ) === $binds[ MediaDeposits::BIND_FOLDER ] ,
                'doc.isPartOf IN @mediaDepositsFolders'  => in_array( $deposit[ Schema::IS_PART_OF ] ?? null , (array) $binds[ MediaDeposits::BIND_FOLDERS ] , true ) ,
                'doc.notified == null'                   => ( $deposit[ MediaDepositField::NOTIFIED ] ?? null ) === null ,
                'doc.examined == null'                   => $examined === null ,
                'doc.examined == @mediaDepositsExamined' => $examined === $binds[ MediaDeposits::BIND_EXAMINED ] ,
                'doc.purgeDate <= @mediaDepositsNow'     => ( $deposit[ MediaDepositField::PURGE_DATE ] ?? null ) <= $binds[ MediaDeposits::BIND_NOW ] ,
                self::DUE                                => $examined === null
                                                         || $examined < $binds[ MediaDeposits::BIND_AGAIN ]
                                                         || ( $examined < $binds[ MediaDeposits::BIND_STOPPED ] && in_array( $reason , (array) $binds[ MediaDeposits::BIND_REASONS ] , true ) ) ,
            } ;

            if ( !$kept )
            {
                return false ;
            }
        }

        return true ;
    }
}
