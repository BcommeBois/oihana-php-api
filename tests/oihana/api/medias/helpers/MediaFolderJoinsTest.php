<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaProp ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaFields ;
use function oihana\api\medias\helpers\mediaFolderFields ;
use function oihana\api\medias\helpers\mediaFolderJoins ;

/**
 * Tests of {@see mediaFolderJoins()} : the path of a record, joined to its folders.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaFolderJoinsTest extends TestCase
{
    public function testTheFoldersOfThePathAreJoinedByTheirKeyWithTheirNameOnly() :void
    {
        $join = mediaFolderJoins( 'folders.model' )[ MediaProp::ANCESTORS ] ;

        $this->assertSame( Schema::_KEY    , $join[ AQL::KEY   ] ) ;
        $this->assertSame( 'folders.model' , $join[ AQL::MODEL ] ) ;
        $this->assertSame( [ Schema::_KEY => Filter::DEFAULT , Schema::NAME => Filter::DEFAULT ] , $join[ AQL::FIELDS ] ) ;
    }

    public function testThePathOfAMediaAndOfAFolderKeepsItsOrderAndWhatItCannotJoin() :void
    {
        $expected = [ Field::FILTER => Filter::JOINS , Field::ELSE => true ] ;

        $this->assertSame( $expected , mediaFields( '/medias' )[ MediaProp::ANCESTORS ] , 'a list read element by element keeps its order' ) ;
        $this->assertSame( $expected , mediaFolderFields( '/medias/folders' )[ MediaProp::ANCESTORS ] ) ;
    }
}
