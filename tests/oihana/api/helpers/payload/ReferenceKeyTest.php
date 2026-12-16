<?php

namespace tests\oihana\api\helpers\payload ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use org\schema\constants\Schema ;

use function oihana\api\helpers\payload\referenceKey ;

/**
 * The lookup pair read from a reference to a thing in a request body.
 *
 * @package tests\oihana\api\helpers\payload
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\payload\referenceKey' )]
final class ReferenceKeyTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed}>
     */
    public static function referencesWithoutValue() :array
    {
        return
        [
            'null'                 => [ null                              ] ,
            'a float'              => [ 1.5                               ] ,
            'a boolean'            => [ true                              ] ,
            'an empty array'       => [ []                                ] ,
            'an unknown attribute' => [ [ 'name' => 'Oak plank' ]         ] ,
            'a key not a scalar'   => [ [ Schema::_KEY => [ '1' ] ]       ] ,
            'an id not a scalar'   => [ [ Schema::ID   => null ]          ] ,
        ] ;
    }

    public function testABareStringIsTheKey() :void
    {
        $this->assertSame( [ Schema::_KEY , '4821' ] , referenceKey( '4821' ) ) ;
    }

    public function testABareIntegerIsTheKeyAsAString() :void
    {
        $this->assertSame( [ Schema::_KEY , '4821' ] , referenceKey( 4821 ) ) ;
    }

    public function testAnArrayCarryingTheKeyIsReadByKey() :void
    {
        $this->assertSame( [ Schema::_KEY , '4821' ] , referenceKey( [ Schema::_KEY => 4821 ] ) ) ;
    }

    public function testAnArrayCarryingTheIdIsReadById() :void
    {
        $this->assertSame( [ Schema::ID , 'P-17' ] , referenceKey( [ Schema::ID => 'P-17' ] ) ) ;
    }

    public function testTheKeyWinsOverTheId() :void
    {
        $this->assertSame( [ Schema::_KEY , '4821' ] , referenceKey( [ Schema::ID => 'P-17' , Schema::_KEY => '4821' ] ) ) ;
    }

    public function testAKeyNotAScalarFallsBackOnTheId() :void
    {
        $this->assertSame( [ Schema::ID , 'P-17' ] , referenceKey( [ Schema::_KEY => null , Schema::ID => 'P-17' ] ) ) ;
    }

    #[DataProvider( 'referencesWithoutValue' )]
    public function testAReferenceCarryingNeitherGivesANullKey( mixed $reference ) :void
    {
        $this->assertSame( [ Schema::_KEY , null ] , referenceKey( $reference ) ) ;
    }
}
