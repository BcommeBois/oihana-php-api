<?php

namespace tests\oihana\api\medias\helpers ;

use ZipArchive ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaZipEntry ;

/**
 * Tests of {@see mediaZipEntry()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaZipEntry' )]
final class MediaZipEntryTest extends TestCase
{
    private string $file = '' ;

    protected function setUp() :void
    {
        $this->file = (string) tempnam( sys_get_temp_dir() , 'media-zip-' ) ;
    }

    protected function tearDown() :void
    {
        unlink( $this->file ) ;
    }

    /**
     * Opens the bytes of an archive.
     */
    private function open( string $bytes ) :ZipArchive
    {
        $zip = new ZipArchive() ;

        file_put_contents( $this->file , $bytes ) ;

        $this->assertTrue( $zip->open( $this->file , ZipArchive::CHECKCONS ) ) ;

        return $zip ;
    }

    public function testAnArchiveIsOpened() :void
    {
        $zip = $this->open( mediaZipEntry( 'note.txt' , 'Hello' ) ) ;

        $this->assertSame( [ 1 , 'Hello' ] , [ $zip->numFiles , $zip->getFromName( 'note.txt' ) ] ) ;
    }

    public function testAnArchiveSaysItsContentIsEncrypted() :void
    {
        $zip  = $this->open( mediaZipEntry( 'note.txt' , str_repeat( 'x' , 32 ) , true ) ) ;
        $stat = $zip->statIndex( 0 ) ;

        $this->assertIsArray( $stat ) ;
        $this->assertSame( ZipArchive::EM_TRAD_PKWARE , $stat[ 'encryption_method' ] ) ;
        $this->assertFalse( @$zip->getFromName( 'note.txt' ) ) ;
    }

    public function testAnArchiveCompressesItsContent() :void
    {
        $long  = str_repeat( 'Hello ' , 10000 ) ;
        $bytes = mediaZipEntry( 'note.txt' , $long , deflated : true ) ;
        $zip   = $this->open( $bytes ) ;
        $stat  = $zip->statIndex( 0 ) ;

        $this->assertIsArray( $stat ) ;
        $this->assertSame( [ ZipArchive::CM_DEFLATE , 60000 , $long ] , [ $stat[ 'comp_method' ] , $stat[ 'size' ] , $zip->getFromName( 'note.txt' ) ] ) ;
        $this->assertLessThan( 1000 , strlen( $bytes ) ) ;
    }

    public function testAnArchiveHoldsAnother() :void
    {
        $zip = $this->open( mediaZipEntry( 'archive.zip' , mediaZipEntry( 'note.txt' , 'Hello' ) ) ) ;

        $this->assertSame( 'Hello' , $this->open( (string) $zip->getFromName( 'archive.zip' ) )->getFromName( 'note.txt' ) ) ;
    }
}
