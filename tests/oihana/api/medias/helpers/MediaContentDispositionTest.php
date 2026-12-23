<?php

namespace tests\oihana\api\medias\helpers ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaContentDisposition ;

/**
 * Tests of {@see mediaContentDisposition()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
final class MediaContentDispositionTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function dispositions() :array
    {
        return
        [
            'an image'  => [ 'image/png'       , 'inline'     ] ,
            'a video'   => [ 'video/mp4'       , 'inline'     ] ,
            'a sound'   => [ 'audio/mpeg'      , 'inline'     ] ,
            'a pdf'     => [ 'application/pdf' , 'inline'     ] ,
            'an archive'=> [ 'application/zip' , 'attachment' ] ,
            'a text'    => [ 'text/plain'      , 'attachment' ] ,
            'a Markdown'=> [ 'text/markdown'   , 'attachment' ] ,
        ] ;
    }

    #[DataProvider( 'dispositions' )]
    public function testWhatTheBrowserShowsAndWhatItSaves( string $mimeType , string $disposition ) :void
    {
        $this->assertStringStartsWith( $disposition . '; ' , mediaContentDisposition( $mimeType , 'file' , '1' ) ) ;
    }

    public function testTheNameIsWrittenInAsciiAndInUtf8() :void
    {
        $this->assertSame
        (
            'inline; filename="Fa_ade sud.png"; filename*=UTF-8\'\'Fa%C3%A7ade%20sud.png' ,
            mediaContentDisposition( 'image/png' , 'Façade sud' , '1048576' )
        ) ;
    }

    public function testTheExtensionOfTheTypeIsAddedOnlyWhenTheNameHasNone() :void
    {
        $this->assertStringContainsString( 'filename="photo.JPG"'  , mediaContentDisposition( 'image/jpeg' , 'photo.JPG' , '1' ) ) ;
        $this->assertStringContainsString( 'filename="photo.jpeg"' , mediaContentDisposition( 'image/jpeg' , 'photo'     , '1' ) ) ;
        $this->assertStringContainsString( 'filename="notes"'      , mediaContentDisposition( 'application/octet-stream' , 'notes' , '1' ) ) ;
    }

    public function testWhatAHeaderOrAPathCannotHoldIsRemoved() :void
    {
        $this->assertSame
        (
            'inline; filename="a b c d.pdf"; filename*=UTF-8\'\'a%20b%20c%20d.pdf' ,
            mediaContentDisposition( 'application/pdf' , "a\"b/c\\d\r\n" , '9' )
        ) ;
    }

    public function testThePercentSignIsNotLeftToTheOldClients() :void
    {
        $this->assertStringContainsString( 'filename="100_.png"; filename*=UTF-8\'\'100%25.png' , mediaContentDisposition( 'image/png' , '100%' , '1' ) ) ;
    }

    public function testAnEmptyOrUnreadableNameTakesTheFallback() :void
    {
        $this->assertStringContainsString( 'filename="1048576.zip"' , mediaContentDisposition( 'application/zip' , '  '       , '1048576' ) ) ;
        $this->assertStringContainsString( 'filename="7.png"'       , mediaContentDisposition( 'image/png'       , "\xff\xfe" , '7' ) ) ;
    }

    public function testTheContentShownIsSavedOnDemand() :void
    {
        $this->assertStringStartsWith( 'attachment;' , mediaContentDisposition( 'image/png' , 'Facade' , '1' , true ) ) ;
    }
}
