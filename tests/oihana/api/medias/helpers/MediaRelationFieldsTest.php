<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\arango\enums\Scope ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaFields ;
use function oihana\api\medias\helpers\mediaRelationFields ;

/**
 * The fields of a media shown in the record of a resource : what a reader needs to show it, and its place.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaRelationFields' )]
final class MediaRelationFieldsTest extends TestCase
{
    public function testAMediaShowsWhatAReaderNeedsAndItsPlace() :void
    {
        $this->assertSame
        (
            [ '_key' , 'additionalType' , 'name' , 'caption' , 'catalogue' , 'companions' , 'nature' , 'encodingFormat' , 'sha256' , 'width' , 'height' , 'contentUrl' , 'embedUrl' , 'expires' , 'datePublished' , 'position' ] ,
            array_keys( mediaRelationFields( '/medias' ) )
        ) ;
    }

    public function testItsFieldsAreReadAsTheMediaLibraryReadsThem() :void
    {
        $fields = mediaRelationFields( '/medias' ) ;

        $this->assertSame( array_intersect_key( mediaFields( '/medias' ) , $fields ) , array_diff_key( $fields , [ 'position' => null ] ) ) ;
    }

    public function testItsPlaceIsReadOnTheLink() :void
    {
        $this->assertSame( [ Field::FILTER => Filter::NUMBER , Field::SCOPE => Scope::EDGE ] , mediaRelationFields( '/medias' )[ 'position' ] ) ;
    }

    public function testThePositionOfAPhotoAndItsLicenseAreNotRead() :void
    {
        $fields = mediaRelationFields( '/medias' ) ;

        foreach ( [ 'contentLocation' , 'exifData' , 'license' , 'trashed' ] as $name )
        {
            $this->assertArrayNotHasKey( $name , $fields ) ;
        }
    }
}
