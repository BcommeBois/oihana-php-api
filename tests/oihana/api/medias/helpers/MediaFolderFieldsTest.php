<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaFolderFields ;

/**
 * Tests of {@see mediaFolderFields()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaFolderFieldsTest extends TestCase
{
    public function testTheFieldsOfAFolder() :void
    {
        $this->assertSame
        (
            [ '_key' , 'url' , 'name' , 'description' , 'color' , 'catalogue' , 'isPartOf' , 'ancestors' , 'closed' , 'closedIn' , 'author' , 'service' , 'created' , 'modified' ] ,
            array_keys( mediaFolderFields( '/medias/folders' ) )
        ) ;
    }

    public function testTheAddressIsBuiltOnThePath() :void
    {
        $this->assertSame( [ Field::FILTER => Filter::URL , Field::PATH => '/medias/folders' ] , mediaFolderFields( '/medias/folders' )[ 'url' ] ) ;
        $this->assertSame( Filter::DATETIME , mediaFolderFields( '/medias/folders' )[ 'created' ] ) ;
    }

    public function testTheAccountsAreJoins() :void
    {
        $this->assertSame( Filter::JOIN , mediaFolderFields( '/medias/folders' )[ 'author'  ] ) ;
        $this->assertSame( Filter::JOIN , mediaFolderFields( '/medias/folders' )[ 'service' ] ) ;
    }
}
