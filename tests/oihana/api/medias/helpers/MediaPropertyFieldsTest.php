<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaPropertyFields ;

/**
 * Tests of {@see mediaPropertyFields()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaPropertyFieldsTest extends TestCase
{
    public function testTheFieldsOfAProperty() :void
    {
        $this->assertSame
        (
            [
                '_key' , 'url' , 'resource' , 'name' , 'alternateName' , 'description' ,
                'max' , 'catalogues' , 'mimeTypes' , 'maxBytes' , 'minWidth' , 'minHeight' , 'photoData' , 'active' , 'required' , 'onRemove' , 'system' ,
                'author' , 'created' , 'modified' ,
            ] ,
            array_keys( mediaPropertyFields( '/medias/properties' ) )
        ) ;
    }

    public function testTheAddressIsBuiltOnThePath() :void
    {
        $this->assertSame( [ Field::FILTER => Filter::URL , Field::PATH => '/medias/properties' ] , mediaPropertyFields( '/medias/properties' )[ 'url' ] ) ;
        $this->assertSame( Filter::DATETIME , mediaPropertyFields( '/medias/properties' )[ 'modified' ] ) ;
    }
}
