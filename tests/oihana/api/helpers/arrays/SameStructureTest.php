<?php

namespace tests\oihana\api\helpers\arrays;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use function oihana\api\helpers\arrays\sameStructure;

/**
 * The comparison a drift check needs : blind to the order of the keys, strict on
 * what the leaves hold.
 */
#[CoversFunction( 'oihana\api\helpers\arrays\sameStructure' )]
final class SameStructureTest extends TestCase
{
    /**
     * 🚨 The reason this helper exists, found on a live database.
     *
     * A document read back from ArangoDB carried the same attributes in another
     * order than the derivation produced them. A strict comparison called it a
     * drift, the doctor repaired it, and the next pass announced it again — it
     * never settled.
     */
    public function testKeyOrderIsIrrelevant() :void
    {
        $this->assertTrue( sameStructure
        (
            [ 'patch' => [ 'color' => [ 'type' => 'string' ] ] , 'post' => [] ] ,
            [ 'post'  => [] , 'patch' => [ 'color' => [ 'type' => 'string' ] ] ]
        )) ;
    }

    /**
     * What loose equality would have thrown away : a boolean default is not the
     * integer one, and a drift on it must still be seen.
     */
    public function testLeafTypesStillCount() :void
    {
        $this->assertFalse( sameStructure( [ 'default' => true ] , [ 'default' => 1   ] ) ) ;
        $this->assertFalse( sameStructure( [ 'type'    => '0'  ] , [ 'type'    => 0   ] ) ) ;
        $this->assertFalse( sameStructure( [ 'erasable' => true ] , [ 'erasable' => 'true' ] ) ) ;
    }

    public function testNestedDifferencesAreSeenAtAnyDepth() :void
    {
        $this->assertFalse( sameStructure
        (
            [ 'patch' => [ 'color' => [ 'type' => 'string' , 'erasable' => true ] ] ] ,
            [ 'patch' => [ 'color' => [ 'type' => 'string' ] ] ]
        )) ;
    }

    public function testAMissingKeyIsADifference() :void
    {
        $this->assertFalse( sameStructure( [ 'a' => 1 , 'b' => 2 ] , [ 'a' => 1 ] ) ) ;
        $this->assertFalse( sameStructure( [ 'a' => 1 ] , [ 'b' => 1 ] ) ) ;
    }

    /**
     * The positions of a list are its keys, so their order does count — only the
     * naming of an object's attributes is free.
     */
    public function testTheOrderOfAListStillCounts() :void
    {
        $this->assertFalse( sameStructure( [ 'a' , 'b' ] , [ 'b' , 'a' ] ) ) ;
        $this->assertTrue ( sameStructure( [ 'a' , 'b' ] , [ 'a' , 'b' ] ) ) ;
    }

    public function testTwoEmptyMapsMatchAndANullIsNotAMap() :void
    {
        $this->assertTrue ( sameStructure( [] , [] ) ) ;
        $this->assertFalse( sameStructure( null , [] ) ) ;
        $this->assertTrue ( sameStructure( null , null ) ) ;
    }
}
