<?php

namespace tests\oihana\api\controllers\traits ;

use stdClass ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\TestCase ;

use oihana\api\controllers\traits\EditedDocumentTrait ;
use oihana\arango\enums\Arango ;
use oihana\exceptions\http\Error400 ;

/**
 * A host of the trait : a model answering from a fixed set of documents, and counting its reads.
 */
final class EditedDocumentHost
{
    use EditedDocumentTrait ;

    /**
     * @param array<string, object> $documents The documents of the base, by `_key`.
     */
    public function __construct( array $documents )
    {
        $this->model = new class( $documents )
        {
            public int $reads = 0 ;

            /**
             * @param array<string, object> $documents
             */
            public function __construct( private readonly array $documents ) {}

            /**
             * @param array<string, mixed> $init
             */
            public function get( array $init ) :?object
            {
                $this->reads++ ;

                $key = $init[ Arango::VALUE ] ?? null ;

                return is_string( $key ) ? ( $this->documents[ $key ] ?? null ) : null ;
            }
        } ;
    }

    public object $model ;

    /**
     * @param array<string, mixed> $init
     */
    public function document( array $init ) :?object
    {
        return $this->editedDocument( $init , 'one document only' ) ;
    }

    /**
     * @param array<array-key, mixed> $new
     *
     * @return array<array-key, mixed>
     */
    public function replace( array $new , mixed $old ) :array
    {
        return $this->replacing( $new , $old ) ;
    }

    /**
     * @param array<string, mixed> $init
     */
    public function slot( array $init , string $field ) :mixed
    {
        return $this->editedSlot( $init , $field , 'one document only' ) ;
    }
}

/**
 * The document an edit targets, read once, and a frozen slot replaced whole.
 *
 * @package tests\oihana\api\controllers\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( EditedDocumentTrait::class )]
final class EditedDocumentTraitTest extends TestCase
{
    public function testTheTargetedDocumentIsReadOnce() :void
    {
        $document = (object) [ '_key' => 'D1' ] ;
        $host     = new EditedDocumentHost( [ 'D1' => $document ] ) ;

        $this->assertSame( $document , $host->document( [ Arango::VALUE => 'D1' ] ) ) ;
        $this->assertSame( $document , $host->document( [ Arango::VALUE => [ 'D1' ] ] ) ) ;
        $this->assertSame( 1 , $host->model->reads ) ;
    }

    public function testADocumentThatCannotBeReadIsNullAndRemembered() :void
    {
        $host = new EditedDocumentHost( [] ) ;

        $this->assertNull( $host->document( [ Arango::VALUE => 'D9' ] ) ) ;
        $this->assertNull( $host->document( [ Arango::VALUE => 'D9' ] ) ) ;
        $this->assertSame( 1 , $host->model->reads ) ;
    }

    public function testAnEditNamingSeveralDocumentsIsRefused() :void
    {
        $this->expectException( Error400::class ) ;
        $this->expectExceptionMessage( 'one document only' ) ;

        new EditedDocumentHost( [] )->document( [ Arango::VALUE => [ 'D1' , 'D2' ] ] ) ;
    }

    public function testAnEditNamingNoDocumentIsRefused() :void
    {
        $this->expectException( Error400::class ) ;

        new EditedDocumentHost( [] )->document( [] ) ;
    }

    public function testASlotIsReadFromTheTargetedDocument() :void
    {
        $host = new EditedDocumentHost( [ 'D1' => (object) [ 'place' => (object) [ '_key' => 'P1' ] ] ] ) ;

        $this->assertEquals( (object) [ '_key' => 'P1' ] , $host->slot( [ Arango::VALUE => 'D1' ] , 'place' ) ) ;
        $this->assertNull( $host->slot( [ Arango::VALUE => 'D9' ] , 'place' ) , 'no document, no slot' ) ;
    }

    public function testWhatTheNewValueDoesNotSayIsEmptied() :void
    {
        $old = (object) [ '_key' => 'P1' , 'name' => 'North site' , 'email' => 'north@example.com' ] ;

        $this->assertSame
        (
            [ '_key' => 'P2' , 'name' => 'South site' , 'email' => null ] ,
            new EditedDocumentHost( [] )->replace( [ '_key' => 'P2' , 'name' => 'South site' ] , $old )
        ) ;
    }

    public function testASubObjectIsReplacedWholeOneLevelDown() :void
    {
        $old = [ 'address' => (object) [ 'street' => '1 Main St' , 'city' => 'Lyon' ] , 'tags' => [ 'a' , 'b' ] ] ;
        $new = [ 'address' => [ 'city' => 'Nantes' ] , 'tags' => [ 'c' ] ] ;

        $this->assertSame
        (
            [ 'address' => [ 'city' => 'Nantes' , 'street' => null ] , 'tags' => [ 'c' ] ] ,
            new EditedDocumentHost( [] )->replace( $new , $old )
        ) ;
    }

    public function testANewObjectReplacingAScalarIsKeptAsItIs() :void
    {
        $this->assertSame
        (
            [ 'address' => [ 'city' => 'Nantes' ] ] ,
            new EditedDocumentHost( [] )->replace( [ 'address' => [ 'city' => 'Nantes' ] ] , [ 'address' => 'unknown' ] )
        ) ;
    }

    public function testAScalarReplacingAnObjectIsKeptAsItIs() :void
    {
        $this->assertSame
        (
            [ 'address' => null ] ,
            new EditedDocumentHost( [] )->replace( [ 'address' => null ] , [ 'address' => new stdClass() ] )
        ) ;
    }

    public function testNothingStoredLeavesTheNewValueAsItIs() :void
    {
        $this->assertSame( [ 'name' => 'South site' ] , new EditedDocumentHost( [] )->replace( [ 'name' => 'South site' ] , null ) ) ;
    }
}
