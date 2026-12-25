<?php

namespace tests\oihana\api\medias\helpers ;

use PharData ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaTar ;

/**
 * Tests of {@see mediaTar()}.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaTar' )]
final class MediaTarTest extends TestCase
{
    private string $file = '' ;

    protected function setUp() :void
    {
        $this->file = sys_get_temp_dir() . '/media-tar-' . bin2hex( random_bytes( 6 ) ) . '.tar' ;
    }

    protected function tearDown() :void
    {
        if ( is_file( $this->file ) )
        {
            unlink( $this->file ) ;
        }
    }

    public function testAnArchiveIsOpened() :void
    {
        $files = [ 'note.txt' => 'Hello' , 'block.txt' => str_repeat( 'x' , 512 ) , 'long.txt' => str_repeat( 'y' , 1300 ) ] ;

        file_put_contents( $this->file , mediaTar( $files ) ) ;

        $this->assertCount( 3 , new PharData( $this->file ) ) ;

        foreach ( $files as $name => $content )
        {
            $this->assertSame( $content , file_get_contents( 'phar://' . $this->file . '/' . $name ) , $name ) ;
        }
    }

    public function testAnArchiveIsWrittenByBlocks() :void
    {
        $this->assertSame( str_repeat( "\0" , 1024 ) , mediaTar( [] ) ) ;
        $this->assertSame( 512 + 512 + 1024 , strlen( mediaTar( [ 'note.txt' => 'Hello' ] ) ) , 'a header, a full block, the end' ) ;
        $this->assertSame( 512 + 512 + 1024 , strlen( mediaTar( [ 'block.txt' => str_repeat( 'x' , 512 ) ] ) ) , 'no empty block after a full one' ) ;
        $this->assertSame( 512 + 1024 , strlen( mediaTar( [ 'empty.txt' => '' ] ) ) ) ;
    }
}
