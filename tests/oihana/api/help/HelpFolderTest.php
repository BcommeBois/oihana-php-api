<?php

namespace tests\oihana\api\help ;

use oihana\api\help\HelpFolder ;
use oihana\api\help\HelpFolderGuide ;
use oihana\files\exceptions\FileException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * A folder of help guides : what is written is read again, and what is not made as it should is refused.
 *
 * @package tests\oihana\api\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpFolder::class )]
#[CoversClass( HelpFolderGuide::class )]
final class HelpFolderTest extends TestCase
{
    private const string GUIDE = 'from-basket-to-quote' ;

    private string $directory ;

    private HelpFolder $folder ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/help-folder-' . bin2hex( random_bytes( 6 ) ) ;
        $this->folder    = new HelpFolder( $this->directory . '/help' ) ;

        mkdir( $this->directory , 0700 ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Writes a guide by hand.
     *
     * @param array<string, string> $files The contents, by path in the directory of the guide.
     */
    private function hand( array $files ) :void
    {
        foreach( [ 'guide.toml' => 'about = "selling"' , ...$files ] as $file => $content )
        {
            $path = $this->folder->directory . '/' . self::GUIDE . '/' . $file ;

            is_dir( dirname( $path ) ) || mkdir( dirname( $path ) , 0700 , true ) ;

            file_put_contents( $path , $content ) ;
        }
    }

    public function testAGuideIsReadAsItWasWritten() :void
    {
        $fields =
        [
            'about'         => 'selling' ,
            'color'         => '#22C55E' ,
            'position'      => 2 ,
            'places'        => [ 'customers.basket' , 'quotes' ] ,
            'alternateName' => [ 'en' => 'From the "basket" to the quote' , 'fr' => "Du panier\nau devis é \\" ] ,
            'description'   => [ 'fr' => "L'essentiel" ] ,
            'keywords'      => [ 'fr' => [ 'offre' , 'proposition' ] ] ,
            'text'          => [ 'en' => 'Open it.' , 'fr' => "## Ouvrez\n\n![Le panier](images/basket.png) ![Encore](images/basket.png)" ] ,
        ] ;

        $this->folder->write( new HelpFolderGuide( self::GUIDE , $fields ) , [ 'basket.png' => [ 'PN' , 'G' ] ] ) ;

        $guide = $this->folder->read( self::GUIDE ) ;

        $this->assertSame( [ self::GUIDE ] , $this->folder->names() ) ;
        $this->assertSame( self::GUIDE , $guide->name ) ;
        $this->assertSame( $fields , $guide->fields ) ;
        $this->assertSame( [ 'basket.png' ] , $guide->images() ) ;
        $this->assertStringEqualsFile( $this->folder->image( self::GUIDE , 'basket.png' ) , 'PNG' ) ;
    }

    public function testTheTextsArePlainMarkdownThatOnlyTheirWriterReads() :void
    {
        $this->folder->write( new HelpFolderGuide( self::GUIDE , [ 'about' => 'selling' , 'color' => null , 'places' => [] , 'text' => [ 'fr' => "Ouvrez.\n\n" ] ] ) , [ 'a.png' => [ 'A' ] ] ) ;

        $directory = $this->folder->directory . '/' . self::GUIDE ;

        $this->assertStringEqualsFile( $directory . '/fr.md' , "Ouvrez.\n" ) ;
        $this->assertStringEqualsFile( $directory . '/guide.toml' , "about = \"selling\"\n" ) ;

        foreach( [ '' => 0700 , '/images' => 0700 , '/fr.md' => 0600 , '/guide.toml' => 0600 , '/images/a.png' => 0600 ] as $path => $permissions )
        {
            $this->assertSame( $permissions , fileperms( $directory . $path ) & 0777 , $path ) ;
        }

        $this->assertSame( 0700 , fileperms( $this->folder->directory ) & 0777 ) ;
    }

    public function testAGuideWrittenByHandIsRead() :void
    {
        $this->hand( [ 'fr.md' => "Ouvrez.\r\n\r\nVoir https://example.org/medias/1\r\n" , 'notes.txt' => 'Mine' ] ) ;

        $guide = $this->folder->read( self::GUIDE ) ;

        $this->assertSame( [ 'about' => 'selling' , 'text' => [ 'fr' => "Ouvrez.\n\nVoir https://example.org/medias/1" ] ] , $guide->fields ) ;
        $this->assertSame( [] , $guide->images() ) ;
    }

    public function testAGuideMayHaveNoText() :void
    {
        $this->hand( [] ) ;

        $this->assertSame( [ 'about' => 'selling' ] , $this->folder->read( self::GUIDE )->fields ) ;
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function mistakes() :iterable
    {
        yield 'a setting misspelled'            => [ [ 'guide.toml' => 'colour = "#22C55E"' ]            , 'tells "colour", which is unknown' ] ;
        yield 'a text in the settings'          => [ [ 'guide.toml' => "[text]\nfr = \"Ouvrez\"" ]       , 'tells "text", which is unknown' ] ;
        yield 'settings that cannot be read'    => [ [ 'guide.toml' => 'about = ' ]                      , 'cannot be read' ] ;
        yield 'a text without a language'       => [ [ 'README.md' => 'Mine' ]                           , '"README.md" is not named by a language' ] ;
        yield 'an image that is not there'      => [ [ 'fr.md' => '![Le panier](images/basket.png)' ]    , 'The image "basket.png" is not beside the text.' ] ;
        yield 'an image told by its number'     => [ [ 'fr.md' => '![Le panier](/medias/100042)' ]       , '"fr.md" names "/medias/100042"' ] ;
        yield 'a link to a media by its number' => [ [ 'fr.md' => '[Le panier](/medias/100042)' ]        , '"fr.md" names "/medias/100042"' ] ;
        yield 'an icon that is not there'       => [ [ 'fr.md' => '[Panier](#icon-basket.svg)' ]         , 'The icon "basket.svg" is not beside the text.' ] ;
        yield 'an icon told by its number'      => [ [ 'fr.md' => '> [Livraison](#note-info-100042)' ]   , '"fr.md" names the icon "100042"' ] ;
    }

    /**
     * @param array<string, string> $files
     */
    #[DataProvider( 'mistakes' )]
    public function testAMistakeIsTold( array $files , string $message ) :void
    {
        $this->hand( $files ) ;

        $this->expectException( FileException::class ) ;
        $this->expectExceptionMessage( $message ) ;

        $this->folder->read( self::GUIDE ) ;
    }

    public function testAGuideWithoutItsSettingsIsRefused() :void
    {
        mkdir( $this->folder->directory . '/' . self::GUIDE , 0700 , true ) ;

        $this->expectException( FileException::class ) ;
        $this->expectExceptionMessage( 'It has no "guide.toml".' ) ;

        $this->folder->read( self::GUIDE ) ;
    }

    public function testNothingComesFromOutOfTheFolder() :void
    {
        file_put_contents( $this->directory . '/secret' , 'about = "selling"' ) ;

        foreach( [ 'fr.md' , 'images/basket.png' , 'guide.toml' ] as $file )
        {
            $this->hand( [ 'fr.md' => '![Le panier](images/basket.png)' , 'images/basket.png' => 'PNG' ] ) ;
            $this->assertCount( 1 , $this->folder->read( self::GUIDE )->images() ) ;

            $path = $this->folder->directory . '/' . self::GUIDE . '/' . $file ;

            unlink( $path ) ;
            symlink( $this->directory . '/secret' , $path ) ;

            try
            {
                $this->folder->read( self::GUIDE ) ;
                $this->fail( $file ) ;
            }
            catch( FileException )
            {
                unlink( $path ) ;
            }
        }
    }

    public function testANameThatLeadsElsewhereIsRefused() :void
    {
        foreach( [ '..' , '../help' , 'a/b' , '' , 'From basket' ] as $name )
        {
            foreach( [ fn() => $this->folder->read( $name ) , fn() => $this->folder->write( new HelpFolderGuide( $name , [] ) ) ] as $act )
            {
                try
                {
                    $act() ;
                    $this->fail( $name ) ;
                }
                catch( FileException $exception )
                {
                    $this->assertStringContainsString( 'is not the short name of a guide' , $exception->getMessage() ) ;
                }
            }
        }

        $this->expectException( FileException::class ) ;
        $this->expectExceptionMessage( '"../fr" is not a language.' ) ;

        $this->folder->write( new HelpFolderGuide( self::GUIDE , [ 'text' => [ '../fr' => 'Ouvrez' ] ] ) ) ;
    }
}
