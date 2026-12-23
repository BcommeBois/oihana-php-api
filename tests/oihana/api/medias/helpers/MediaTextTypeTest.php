<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use oihana\api\medias\MediaTypes ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaFamily ;
use oihana\api\medias\enums\MediaTypeField ;

use function oihana\api\medias\helpers\mediaTextType ;

/**
 * Tests of {@see mediaTextType()} : the type the name of a text tells, and when the type read stands.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaTextType' )]
final class MediaTextTypeTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string|null}>
     */
    public static function names() :array
    {
        return
        [
            'a Markdown'                       => [ 'text/plain'             , 'notes.md'        , 'text/markdown'    ] ,
            'a Markdown, by its long name'     => [ 'text/plain'             , 'notes.markdown'  , 'text/markdown'    ] ,
            'a Markdown, in capitals'          => [ 'text/plain'             , ' README.MD '     , 'text/markdown'    ] ,
            'a Markdown that holds a script'   => [ 'application/javascript' , 'README.md'       , 'text/markdown'    ] ,
            'a Markdown that holds a page'     => [ 'text/html'              , 'README.md'       , 'text/markdown'    ] ,
            'a Markdown that holds some C'     => [ 'text/x-c'               , 'README.md'       , 'text/markdown'    ] ,
            'a Markdown read as a table'       => [ 'text/csv'               , 'README.md'       , 'text/markdown'    ] ,
            'a note'                           => [ 'text/plain'             , 'notes.txt'       , 'text/plain'       ] ,
            'a note that holds a script'       => [ 'application/javascript' , 'notes.txt'       , 'text/plain'       ] ,
            'a note read as a table'           => [ 'text/csv'               , 'notes.txt'       , 'text/plain'       ] ,
            'a log of JSON lines'              => [ 'application/x-ndjson'   , 'server.log'      , 'text/plain'       ] ,
            'a CSV with semicolons'            => [ 'text/plain'             , 'cities.csv'      , 'text/csv'         ] ,
            'a CSV with commas'                => [ 'text/csv'               , 'cities.csv'      , null               ] ,
            'a page named as a CSV'            => [ 'text/html'              , 'cities.csv'      , null               ] ,
            'a large JSON'                     => [ 'text/plain'             , 'data.json'       , 'application/json' ] ,
            'a script named as a JSON'         => [ 'application/javascript' , 'data.json'       , null               ] ,
            'a page'                           => [ 'text/html'              , 'page.html'       , null               ] ,
            'a script'                         => [ 'application/javascript' , 'index.js'        , null               ] ,
            'a YAML'                           => [ 'text/plain'             , 'config.yaml'     , null               ] ,
            'a name without an extension'      => [ 'text/plain'             , 'README'          , null               ] ,
            'a name with two extensions'       => [ 'text/html'              , 'notes.md.html'   , null               ] ,
            'a PDF named as a Markdown'        => [ 'application/pdf'        , 'sheet.md'        , null               ] ,
            'an RTF named as a Markdown'       => [ 'text/rtf'               , 'letter.md'       , null               ] ,
            'a drawing named as a note'        => [ 'image/svg+xml'          , 'plan.txt'        , null               ] ,
            'an extra type named as a note'    => [ 'application/x-drawing'  , 'plan.txt'        , null               ] ,
        ] ;
    }

    #[DataProvider( 'names' )]
    public function testTheNameOfATextTellsItsType( string $mimeType , string $filename , ?string $expected ) :void
    {
        $types = MediaTypes::fromConfig
        (
            [
                MediaConfig::EXTRA_TYPES => [ [ MediaTypeField::MIME_TYPE => 'application/x-drawing' , MediaTypeField::FAMILY => MediaFamily::DOCUMENT , MediaTypeField::EXTENSIONS => [ 'drw' ] ] ] ,
            ] ,
            []
        ) ;

        $this->assertSame( $expected , mediaTextType( $mimeType , $filename , $types ) ) ;
    }

    /**
     * An instance that takes no PDF still knows one : its name does not make it a text.
     */
    public function testATypeTheInstanceDoesNotKeepStillStands() :void
    {
        $types = MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'text/markdown' ] ] , [] ) ;

        $this->assertNull( mediaTextType( 'application/pdf' , 'sheet.md' , $types ) ) ;
    }
}
