<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\enums\MediaPropertyIssue ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaPropertyIssues ;

/**
 * Tests of {@see mediaPropertyIssues()} : what goes wrong with a property, from the catalogues it names.
 *
 * The catalogue `sheets` is active, `drafts` and `archive` are archived ; `posters` cannot be read.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaPropertyIssues' )]
final class MediaPropertyIssuesTest extends TestCase
{
    private static function catalogues() :Catalogues
    {
        return new Catalogues
        (
            [
                new Catalogue( 'sheets'  , 'Sheets'  , [ 'application/pdf' ] , 4096 ) ,
                new Catalogue( 'drafts'  , 'Drafts'  , [ 'application/pdf' ] , 4096 , active : false ) ,
                new Catalogue( 'archive' , 'Archive' , [ 'application/pdf' ] , 4096 , active : false ) ,
            ] ,
            [ 'posters' => 'The catalogue "posters" takes images : it needs its maxPixels.' ]
        ) ;
    }

    public function testNothingGoesWrongWhenOneCatalogueIsActive() :void
    {
        $this->assertSame( [] , mediaPropertyIssues( [ 'sheets' ] , self::catalogues() ) ) ;
        $this->assertSame( [] , mediaPropertyIssues( [ 'drafts' , 'sheets' ] , self::catalogues() ) ) ;
    }

    public function testEveryCatalogueArchived() :void
    {
        $this->assertSame( [ MediaPropertyIssue::ARCHIVED_CATALOGUES ] , mediaPropertyIssues( [ 'drafts' , 'archive' ] , self::catalogues() ) ) ;
    }

    public function testACatalogueUnknownOrUnreadable() :void
    {
        $this->assertSame( [ MediaPropertyIssue::UNKNOWN_CATALOGUE ] , mediaPropertyIssues( [ 'sheets' , 'invoices' ] , self::catalogues() ) ) ;
        $this->assertSame( [ MediaPropertyIssue::UNKNOWN_CATALOGUE ] , mediaPropertyIssues( [ 'posters' ] , self::catalogues() ) ) ;
        $this->assertSame( [ MediaPropertyIssue::UNKNOWN_CATALOGUE ] , mediaPropertyIssues( [ 42 ] , self::catalogues() ) ) ;
    }

    public function testBothAtOnce() :void
    {
        $this->assertSame( [ MediaPropertyIssue::ARCHIVED_CATALOGUES , MediaPropertyIssue::UNKNOWN_CATALOGUE ] , mediaPropertyIssues( [ 'drafts' , 'invoices' ] , self::catalogues() ) ) ;
    }
}
