<?php

namespace tests\oihana\api\commands\tests\traits;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use oihana\api\commands\tests\traits\ApiTestReadersTrait;

/**
 * The readers of the live test commands, on the shapes the API and the database
 * really answer.
 *
 * 🚨 **These exist because of a defect that cost four live runs.** The database hands
 * its rows back as **objects** while the HTTP envelopes come back as associative
 * arrays, and the accessor read only arrays : forty candidate articles were found and
 * not one of their fields could be read. The run reported « nothing to exercise » and
 * exited green, on a catalogue full of candidates and without raising a thing.
 *
 * 🚨 **An error envelope once passed for four lines.** The reader of the lines fell
 * back on the whole answer when it carried no `documentLines` — meant to accept the
 * bare list a read of the sub-resource answers — and a refusal passed the same way.
 *
 * Nothing here reaches the network or the database : the readers alone, fed each
 * shape on purpose.
 *
 * @package tests\oihana\api\commands\tests\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait(ApiTestReadersTrait::class)]
final class ApiTestReadersTraitTest extends TestCase
{
    // =================================================== fieldOf

    public function testAFieldIsReadOnAnObjectRow() :void
    {
        $row = (object) [ 'unit' => 'MTQ' , 'services' => [ '79096' ] ] ;

        $this->assertSame( 'MTQ' , $this->host()->field( $row , 'unit' ) ) ;
        $this->assertSame( [ '79096' ] , $this->host()->field( $row , 'services' ) ) ;
    }

    public function testAFieldIsReadOnAnArrayRow() :void
    {
        $row = [ 'unit' => 'MTK' , 'services' => [ '80320' ] ] ;

        $this->assertSame( 'MTK' , $this->host()->field( $row , 'unit' ) ) ;
        $this->assertSame( [ '80320' ] , $this->host()->field( $row , 'services' ) ) ;
    }

    public function testAnAbsentFieldAnswersNull() :void
    {
        $this->assertNull( $this->host()->field( (object) [ 'unit' => 'MTQ' ] , 'services' ) ) ;
        $this->assertNull( $this->host()->field( [ 'unit' => 'MTQ' ] , 'services' ) ) ;
    }

    public function testAValueThatIsNeitherCarriesNoField() :void
    {
        $this->assertNull( $this->host()->field( 'a string' , 'unit' ) ) ;
        $this->assertNull( $this->host()->field( 42 , 'unit' ) ) ;
        $this->assertNull( $this->host()->field( null , 'unit' ) ) ;
    }

    public function testAFalsyValueIsNotMistakenForAnAbsentOne() :void
    {
        $this->assertSame( 0 , $this->host()->field( [ 'price' => 0 ] , 'price' ) ) ;
        $this->assertSame( '' , $this->host()->field( (object) [ 'name' => '' ] , 'name' ) ) ;
        $this->assertFalse( $this->host()->field( [ 'isGift' => false ] , 'isGift' ) ) ;
    }

    // =================================================== linesOf

    public function testTheLinesAreFishedOutOfBothShapes() :void
    {
        $line = [ 'identifier' => 'D1:aaa' ] ;

        $this->assertSame( [ $line ] , $this->host()->lines( (object) [ 'documentLines' => [ $line ] ] ) ) ;
        $this->assertSame( [ $line ] , $this->host()->lines( [ 'documentLines' => [ $line ] ] ) ) ;
    }

    public function testABareListOfLinesIsTakenAsItIs() :void
    {
        $line = [ 'identifier' => 'D1:aaa' ] ;

        $this->assertSame( [ $line ] , $this->host()->lines( [ $line ] ) ) ;
        $this->assertSame( [] , $this->host()->lines( [] ) ) ;
    }

    public function testNothingThatIsLinesGivesNone() :void
    {
        $this->assertSame( [] , $this->host()->lines( null ) ) ;
        $this->assertSame( [] , $this->host()->lines( [ 'documentLines' => [] ] ) ) ;
        $this->assertSame( [] , $this->host()->lines( [ 'documentLines' => null ] ) ) ;
        $this->assertSame( [] , $this->host()->lines( [ 'name' => 'Quote 42' , 'total' => 12.5 ] ) ) ;
    }

    public function testAnErrorEnvelopeIsNotMistakenForLines() :void
    {
        $refusal =
        [
            'status'  => 'error' ,
            'code'    => 400 ,
            'message' => 'Bad Request' ,
            'details' => 'This service is not offered by that product' ,
        ] ;

        $this->assertSame( [] , $this->host()->lines( $refusal ) ) ;
        $this->assertSame( [] , $this->host()->lines( (object) $refusal ) ) ;
    }

    public function testTheLinesAreNumberedFromZero() :void
    {
        $line = [ 'identifier' => 'D1:aaa' ] ;

        $this->assertSame( [ $line ] , $this->host()->lines( [ 'documentLines' => [ 3 => $line ] ] ) ) ;
    }

    // =================================================== numberOf, textOf

    public function testANumberIsNarrowedRatherThanCast() :void
    {
        $this->assertSame( 12.5 , $this->host()->number( '12.5' ) ) ;
        $this->assertSame( 4.0  , $this->host()->number( 4 ) ) ;
        $this->assertSame( 0.0  , $this->host()->number( 0 ) ) ;
        $this->assertNull( $this->host()->number( 'nope' ) ) ;
        $this->assertNull( $this->host()->number( null ) ) ;
    }

    public function testATextIsNarrowedRatherThanCast() :void
    {
        $this->assertSame( '79096' , $this->host()->text( '79096' ) ) ;
        $this->assertSame( '1'     , $this->host()->text( 1 ) ) ;
        $this->assertSame( ''      , $this->host()->text( [ 'id' => 1 ] ) ) ;
        $this->assertSame( ''      , $this->host()->text( null ) ) ;
        $this->assertSame( ''      , $this->host()->text( 1.5 ) ) ;
    }

    // =================================================== numericKey

    public function testANumericKeyStandsWellAboveTheRealOnes() :void
    {
        $key = $this->host()->key() ;

        $this->assertMatchesRegularExpression( '/^\d{12}$/' , $key ) ;
        $this->assertGreaterThanOrEqual( 900000000000 , (int) $key ) ;
    }

    // =================================================== host

    /**
     * A host exposing the protected readers.
     *
     * @return object
     */
    private function host() :object
    {
        return new class
        {
            use ApiTestReadersTrait ;

            public function field( mixed $row , string $field ) :mixed
            {
                return $this->fieldOf( $row , $field ) ;
            }

            public function key() :string
            {
                return $this->numericKey() ;
            }

            /**
             * @return array<int,mixed>
             */
            public function lines( mixed $answer ) :array
            {
                return $this->linesOf( $answer ) ;
            }

            public function number( mixed $value ) :?float
            {
                return $this->numberOf( $value ) ;
            }

            public function text( mixed $value ) :string
            {
                return $this->textOf( $value ) ;
            }
        } ;
    }
}
