<?php

namespace tests\oihana\api\medias\helpers ;

use InvalidArgumentException ;

use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaPropertyField ;

/**
 * The field of a media property in the fields of a model : one media or a list, the capabilities of an ordinary
 * field, and never the place of a field the model declares — unless the option says so.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaPropertyField' )]
final class MediaPropertyFieldTest extends TestCase
{
    private const array FIELDS = [ '_key' => [] , 'name' => [] , 'image' => [ Field::FILTER => Filter::DEFAULT ] ] ;

    public function testAPropertyOfOneMediaIsOneRelatedDocument() :void
    {
        $this->assertSame( [ ...self::FIELDS , 'cover' => [ Field::FILTER => Filter::EDGE ] ] , mediaPropertyField( self::FIELDS , 'cover' , false ) ) ;
    }

    public function testAPropertyOfAListIsAListOfRelatedDocuments() :void
    {
        $this->assertSame( [ Field::FILTER => Filter::EDGES ] , mediaPropertyField( self::FIELDS , 'photos' , true )[ 'photos' ] ) ;
    }

    public function testItKeepsTheCapabilitiesOfAnOrdinaryField() :void
    {
        $this->assertSame
        (
            [ Field::FILTER => Filter::EDGES , Field::SKINS => [ 'full' ] , Field::REQUIRES => 'shops:photos' ] ,
            mediaPropertyField( self::FIELDS , 'photos' , true , options : [ Field::SKINS => [ 'full' ] , Field::REQUIRES => 'shops:photos' ] )[ 'photos' ]
        ) ;
    }

    public function testItNeverTakesThePlaceOfAFieldByDefault() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'already declares a field "image"' ) ;

        mediaPropertyField( self::FIELDS , 'image' , false ) ;
    }

    public function testTheOptionToOverrideGivesItThePlaceOfTheField() :void
    {
        $fields = mediaPropertyField( self::FIELDS , 'image' , false , override : true ) ;

        $this->assertSame( [ '_key' , 'name' , 'image' ] , array_keys( $fields ) ) ;
        $this->assertSame( [ Field::FILTER => Filter::EDGE ] , $fields[ 'image' ] ) ;
    }

    public function testItTakesNoFilter() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        mediaPropertyField( self::FIELDS , 'photos' , true , options : [ Field::FILTER => Filter::DEFAULT ] ) ;
    }

    public function testItsNameIsOneAPropertyMayHave() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        mediaPropertyField( self::FIELDS , 'Photos' , true ) ;
    }
}
