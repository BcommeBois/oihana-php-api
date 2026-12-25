<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaPath ;
use oihana\api\medias\enums\MediaProp ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\enums\filters\FilterLogic ;
use oihana\controllers\enums\Skin ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaFields ;
use function oihana\arango\db\helpers\aqlFields ;
use function oihana\arango\db\helpers\matchesSkin ;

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

    public function testWhoSentAMediaByAShareLinkIsTold() :void
    {
        $this->assertSame( Filter::DEFAULT , mediaFields( '/medias' )[ MediaProp::DEPOSITED_BY ] ) ;
    }

    public function testTheFilesKeptWithAMediaAreReadToBuildItsCopies() :void
    {
        $this->assertSame( Filter::DEFAULT , mediaFields( '/medias' )[ MediaProp::COMPANIONS ] ) ;
    }

    public function testTheAccountsAreJoins() :void
    {
        $fields = mediaFields( '/medias' ) ;

        $this->assertSame( Filter::JOIN  , $fields[ Schema::OWNER           ] ) ;
        $this->assertSame( Filter::JOIN  , $fields[ Schema::AUTHOR          ] ) ;
        $this->assertSame( Filter::JOINS , $fields[ Schema::CONTRIBUTOR     ] , 'a list' ) ;
        $this->assertSame( Filter::JOIN  , $fields[ MediaProp::SERVICE      ] ) ;
        $this->assertSame( Filter::JOIN  , $fields[ MediaProp::PUBLISHED_BY ] ) ;
        $this->assertSame( Filter::JOIN  , $fields[ MediaProp::TRASHED_BY   ] ) ;
    }

    public function testTheUrlIsBuiltOnThePathOfTheRoute() :void
    {
        $this->assertSame
        (
            [ Field::FILTER => Filter::URL , Field::PATH => '/library/files' ] ,
            mediaFields( '/library/files' )[ Schema::URL ]
        ) ;
    }

    public function testTheAddressOfTheFileOfAHostedMediaIsComputed() :void
    {
        $this->assertSame
        (
            [
                Field::FILTER => Filter::URL ,
                Field::PATH   => '/library/files' ,
                Field::SUFFIX => MediaPath::CONTENT ,
                Field::WHEN   => [ FilterLogic::OR , [ MediaProp::NATURE , MediaNature::HOSTED ] , [ MediaProp::NATURE , MediaNature::EMBEDDED ] ] ,
                Field::ELSE   => [ Field::PROPERTY => Schema::CONTENT_URL ] ,
            ] ,
            mediaFields( '/library/files' )[ Schema::CONTENT_URL ]
        ) ;
    }

    public function testTheAqlOfTheAddressOfTheFile() :void
    {
        $aql = aqlFields( [ Schema::CONTENT_URL => mediaFields( '/medias' )[ Schema::CONTENT_URL ] ] , 'doc' ) ;

        $this->assertIsString( $aql ) ;
        $this->assertStringContainsString
        (
            "contentUrl:(doc.nature == 'hosted' || doc.nature == 'embedded') ? CONCAT('/medias','/',doc._key,'/content') : doc.contentUrl" ,
            $aql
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

        $this->assertSame( Filter::DATETIME , $fields[ Schema::UPLOAD_DATE ] ) ;
    }

    /**
     * A size nobody knows is null, where a number alone would read `0` : a media of another site has no file here, and does
     * not weigh 0 bytes.
     */
    public function testASizeNobodyKnowsIsNull() :void
    {
        $fields = mediaFields( '/medias' ) ;

        foreach ( [ Schema::CONTENT_SIZE , Schema::WIDTH , Schema::HEIGHT ] as $field )
        {
            $this->assertSame( [ Field::FILTER => Filter::NUMBER , Field::NULLABLE => true ] , $fields[ $field ] ) ;
            $this->assertStringContainsString( 'null' , (string) aqlFields( [ $field => $fields[ $field ] ] , 'doc' ) ) ;
        }
    }

    /**
     * The waveform of a sound is read in the skin `full` only ; its duration and the pages of a PDF, in every one.
     */
    public function testTheWaveformIsReadInFullOnly() :void
    {
        $fields = mediaFields( '/medias' ) ;
        $peaks  = $fields[ MediaProp::PEAKS ] ?? null ;

        $this->assertIsArray( $peaks ) ;
        $this->assertTrue( matchesSkin( $peaks[ Field::SKINS ] ?? null , Skin::FULL ) ) ;
        $this->assertFalse( matchesSkin( $peaks[ Field::SKINS ] ?? null , Skin::DEFAULT ) ) ;
        $this->assertSame( Filter::DEFAULT , $fields[ Schema::DURATION        ] ) ;
        $this->assertSame( Filter::DEFAULT , $fields[ Schema::NUMBER_OF_PAGES ] ) ;
    }
}
