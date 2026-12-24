<?php

namespace tests\oihana\api\medias\helpers ;

use ZipArchive ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaIsLocked ;

/**
 * Tests of {@see mediaIsLocked()} : the documents that open with a password, and those that only look like it.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaIsLocked' )]
final class MediaIsLockedTest extends TestCase
{
    /**
     * The file of the test.
     */
    private string $file ;

    protected function setUp() :void
    {
        $this->file = sys_get_temp_dir() . '/media-is-locked-' . bin2hex( random_bytes( 6 ) ) ;
    }

    protected function tearDown() :void
    {
        if ( is_file( $this->file ) )
        {
            unlink( $this->file ) ;
        }
    }

    /**
     * An office container of one sector, then what it holds.
     */
    private static function container( string $content ) :string
    {
        return str_pad( "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" , 512 , "\0" ) . $content ;
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function documents() :array
    {
        $wide  = static fn( string $name ) :string => implode( "\0" , str_split( $name ) ) . "\0" ;
        $word  = static fn( string $flags ) :string => "\xEC\xA5\xC1\x00" . str_repeat( "\0" , 6 ) . $flags ;
        $book  = "\x09\x08\x10\x00\x00\x06\x05\x00" . str_repeat( "\x11" , 12 ) ;
        $older = "\x09\x08\x08\x00\x00\x05\x05\x00" . str_repeat( "\x11" , 4 ) ;
        $pass  = "\x2F\x00\x36\x00" ;

        return
        [
            'a recent document with a password'      => [ self::container( $wide( 'EncryptedPackage' ) )           , true  ] ,
            'a slide show with a password'           => [ self::container( $wide( 'EncryptedSummary' ) )           , true  ] ,
            'a text with a password'                 => [ self::container( $word( "\x00\x01" ) )                   , true  ] ,
            'a text without one'                     => [ self::container( $word( "\x00\x12" ) )                   , false ] ,
            'a text that is not at its place'        => [ self::container( 'x' . $word( "\x00\x01" ) )             , false ] ,
            'a book with a password'                 => [ self::container( $book . $pass )                         , true  ] ,
            'a book protected, with a password'      => [ self::container( $book . "\x86\x00\x00\x00" . $pass )    , true  ] ,
            'an older book with a password'          => [ self::container( $older . $pass )                        , true  ] ,
            'a book without one'                     => [ self::container( $book . "\xE1\x00\x02\x00\xB0\x04" )    , false ] ,
            'a container that holds nothing'         => [ self::container( '' )                                    , false ] ,
            'a note that names the package'          => [ $wide( 'EncryptedPackage' )                              , false ] ,
            'an archive cut short'                   => [ "PK\x03\x04 encryption-data"                             , false ] ,
            'an empty file'                          => [ ''                                                       , false ] ,
        ] ;
    }

    #[DataProvider( 'documents' )]
    public function testADocumentWithAPasswordIsTold( string $content , bool $locked ) :void
    {
        file_put_contents( $this->file , $content ) ;

        $this->assertSame( $locked , mediaIsLocked( $this->file ) ) ;
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function archives() :array
    {
        return
        [
            'an OpenDocument with a password'         => [ 'META-INF/manifest.xml' , '<manifest:file-entry><manifest:encryption-data/></manifest:file-entry>' , true  ] ,
            'an OpenDocument without one'             => [ 'META-INF/manifest.xml' , '<manifest:file-entry/>'                                                 , false ] ,
            'an archive that speaks of it elsewhere'  => [ 'notes.xml'             , 'encryption-data'                                                        , false ] ,
        ] ;
    }

    #[DataProvider( 'archives' )]
    public function testAnOpenDocumentSaysItInItsManifest( string $entry , string $content , bool $locked ) :void
    {
        $zip = new ZipArchive() ;

        $zip->open( $this->file , ZipArchive::CREATE ) ;
        $zip->addFromString( $entry , $content ) ;
        $zip->close() ;

        $this->assertSame( $locked , mediaIsLocked( $this->file ) ) ;
    }

    public function testAMissingFileIsNotLocked() :void
    {
        $this->assertFalse( mediaIsLocked( $this->file ) ) ;
    }
}
