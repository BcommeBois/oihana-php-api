<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaFields ;

/**
 * Tests of {@see mediaFields()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaFieldsTest extends TestCase
{
    public function testTheFieldsTheRuleOfReadingRestsOn() :void
    {
        $fields = mediaFields( '/medias' ) ;

        $this->assertSame( Filter::DEFAULT , $fields[ MediaProp::CATALOGUE ] ) ;
        $this->assertSame( Filter::DEFAULT , $fields[ MediaProp::NATURE    ] ) ;
        $this->assertSame( Filter::DEFAULT , $fields[ MediaProp::SOURCE    ] ) ;
        $this->assertSame( Filter::DEFAULT , $fields[ Schema::SHA256       ] ) ;
    }

    public function testTheUrlIsBuiltOnThePathOfTheRoute() :void
    {
        $this->assertSame
        (
            [ Field::FILTER => Filter::URL , Field::PATH => '/library/files' ] ,
            mediaFields( '/library/files' )[ Schema::URL ]
        ) ;
    }

    public function testTheFieldsOfASchemaOrgMediaObject() :void
    {
        $fields = mediaFields( '/medias' ) ;

        foreach
        (
            [
                Schema::_KEY , Schema::ADDITIONAL_TYPE , Schema::NAME , Schema::CAPTION , Schema::ENCODING_FORMAT ,
                Schema::CONTENT_SIZE , Schema::WIDTH , Schema::HEIGHT , Schema::UPLOAD_DATE , Schema::CONTENT_URL ,
                Schema::EMBED_URL , Schema::OWNER , Schema::AUTHOR , Schema::LICENSE , Schema::CREATED , Schema::MODIFIED ,
            ]
            as $field
        )
        {
            $this->assertArrayHasKey( $field , $fields ) ;
        }

        $this->assertSame( Filter::NUMBER   , $fields[ Schema::WIDTH       ] ) ;
        $this->assertSame( Filter::DATETIME , $fields[ Schema::UPLOAD_DATE ] ) ;
    }
}
