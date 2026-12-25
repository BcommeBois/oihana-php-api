<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\models\interfaces\ListModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaExisting ;
use function oihana\api\medias\helpers\mediaTrashCondition ;

/**
 * Tests of {@see mediaExisting()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[ CoversFunction( 'oihana\api\medias\helpers\mediaExisting' ) ]
final class MediaExistingTest extends TestCase
{
    /**
     * The condition of the tests.
     */
    private const string CONDITION = 'doc.sha256 == @hash' ;

    /**
     * The bind variables of the tests.
     */
    private const array BINDS = [ 'hash' => 'a1' ] ;

    /**
     * The options of the list asked.
     *
     * @var array<mixed>
     */
    private array $asked = [] ;

    /**
     * Returns a model that answers the records given, and keeps what it is asked.
     */
    private function model( mixed ...$records ) :ListModel
    {
        $model = $this->createStub( ListModel::class ) ;

        $model->method( 'list' )->willReturnCallback( function( array $init = [] ) use ( $records ) :array
        {
            $this->asked = $init ;

            return $records ;
        } ) ;

        return $model ;
    }

    private static function record( string $key ) :object
    {
        return (object) [ Schema::_KEY => $key ] ;
    }

    public function testTheFirstRecordOutOfTheTrashIsReturned() :void
    {
        $first = self::record( '1' ) ;

        $this->assertSame( $first , mediaExisting( $this->model( $first ) , [ self::CONDITION ] , self::BINDS ) ) ;
        $this->assertSame( [ self::CONDITION , mediaTrashCondition() ] , $this->asked[ Arango::CONDITIONS ] ) ;
        $this->assertSame( self::BINDS , $this->asked[ Arango::BINDS ] ) ;
        $this->assertSame( 1 , $this->asked[ Arango::LIMIT ] , 'one is enough' ) ;
        $this->assertArrayNotHasKey( Arango::QUERY_FIELDS , $this->asked , 'the fields of the model' ) ;
    }

    public function testNoRecordIsNull() :void
    {
        $this->assertNull( mediaExisting( $this->model() , [ self::CONDITION ] , self::BINDS ) ) ;
        $this->assertNull( mediaExisting( $this->model() , [ self::CONDITION ] , self::BINDS , static fn( string $key ) :bool => true ) ) ;
    }

    public function testOnlyARecordThatMayBeReturnedIs() :void
    {
        $second = self::record( '2' ) ;
        $model  = $this->model( self::record( '1' ) , $second , self::record( '3' ) ) ;

        $this->assertSame( $second , mediaExisting( $model , [ self::CONDITION ] , self::BINDS , static fn( string $key ) :bool => $key !== '1' ) ) ;
        $this->assertArrayNotHasKey( Arango::LIMIT , $this->asked , 'the first may not be the one' ) ;
        $this->assertNull( mediaExisting( $model , [ self::CONDITION ] , self::BINDS , static fn( string $key ) :bool => false ) ) ;
    }

    public function testTheFieldsReadMayBeChosen() :void
    {
        $fields = [ Schema::_KEY => Filter::DEFAULT ] ;

        mediaExisting( $this->model() , [ self::CONDITION ] , self::BINDS , fields : $fields ) ;

        $this->assertSame( $fields , $this->asked[ Arango::QUERY_FIELDS ] ) ;
    }
}
