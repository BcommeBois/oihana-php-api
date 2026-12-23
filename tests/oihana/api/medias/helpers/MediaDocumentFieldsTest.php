<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use xyz\oihana\schema\medias\MediaCatalogue ;

use function oihana\api\medias\helpers\mediaDocumentFields ;

/**
 * Tests of {@see mediaDocumentFields()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaDocumentFields' )]
final class MediaDocumentFieldsTest extends TestCase
{
    private const array POSTERS =
    [
        '_key'          => 'posters' ,
        'alternateName' => [ 'en' => 'Posters' , 'fr' => 'Affiches' ] ,
        'color'         => null ,
        'mimeTypes'     => [ 'image/*' , 'application/pdf' ] ,
        'sizes'         => [ [ 'name' => 'thumb' , 'width' => 160 ] ] ,
    ] ;

    /**
     * @return array<string, array{0: array<string, mixed>|object}>
     */
    public static function documents() :array
    {
        return
        [
            'an array'                => [ self::POSTERS ] ,
            'a plain object'          => [ (object) self::POSTERS ] ,
            'an object in the object' => [ (object) [ ...self::POSTERS , 'alternateName' => (object) self::POSTERS[ 'alternateName' ] , 'sizes' => [ (object) self::POSTERS[ 'sizes' ][ 0 ] ] ] ] ,
            'an object of its class'  => [ new MediaCatalogue( self::POSTERS ) ] ,
        ] ;
    }

    /**
     * @param array<string, mixed>|object $document
     */
    #[DataProvider( 'documents' )]
    public function testTheFieldsAreTheSameWhateverTheModelReads( array|object $document ) :void
    {
        $fields = mediaDocumentFields( $document ) ;

        ksort( $fields ) ;

        $this->assertSame( self::POSTERS , $fields ) ;
    }

    public function testADocumentWithoutFieldGivesNone() :void
    {
        $this->assertSame( [] , mediaDocumentFields( [] ) ) ;
        $this->assertSame( [] , mediaDocumentFields( (object) [] ) ) ;
        $this->assertSame( [] , mediaDocumentFields( new MediaCatalogue() ) , 'neither its type, nor what it does not hold' ) ;
    }
}
