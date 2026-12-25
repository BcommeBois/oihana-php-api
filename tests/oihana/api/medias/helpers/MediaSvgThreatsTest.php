<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\files\enums\SvgThreat ;
use oihana\files\storage\DiskStorage ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\TestWith ;
use PHPUnit\Framework\TestCase ;

use tests\oihana\api\medias\RoomStorage ;

use function oihana\api\medias\helpers\mediaSvgThreats ;
use function oihana\files\deleteDirectory ;

/**
 * What makes a SVG of a storage unsafe.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaSvgThreats' )]
final class MediaSvgThreatsTest extends TestCase
{
    /**
     * The files of the test.
     */
    private string $directory ;

    /**
     * The storage, with or without the path of its files.
     */
    private RoomStorage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-threats-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;

        $this->storage = new RoomStorage( new DiskStorage( $this->directory . '/storage' ) ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Stores a content, and gives its hash.
     */
    private function store( string $content ) :string
    {
        $file   = $this->directory . '/' . bin2hex( random_bytes( 4 ) ) . '.svg' ;
        $sha256 = hash( 'sha256' , $content ) ;

        file_put_contents( $file , $content ) ;

        $this->storage->put( $sha256 , $file ) ;

        return $sha256 ;
    }

    /**
     * On a disk, then on a storage that keeps no local file.
     */
    #[TestWith( [ true  ] )]
    #[TestWith( [ false ] )]
    public function testItTellsWhatIsFoundAndLeavesNoTemporaryFile( bool $local ) :void
    {
        $this->storage->local = $local ;

        $before = glob( sys_get_temp_dir() . '/media-svg-*' ) ;

        $this->assertSame( [ SvgThreat::EVENT , SvgThreat::SCRIPT ] , mediaSvgThreats( $this->storage , $this->store( '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script/></svg>' ) ) ) ;
        $this->assertSame( [] , mediaSvgThreats( $this->storage , $this->store( '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h4"/></svg>' ) ) ) ;
        $this->assertSame( $before , glob( sys_get_temp_dir() . '/media-svg-*' ) ) ;
    }

    public function testASvgThatIsNotThereIsNotSafe() :void
    {
        $sha256 = hash( 'sha256' , 'gone' ) ;

        $this->assertSame( [ SvgThreat::UNREADABLE ] , mediaSvgThreats( $this->storage , $sha256 ) , 'no file' ) ;
        $this->assertSame( [ SvgThreat::UNREADABLE ] , mediaSvgThreats( null             , $sha256 ) , 'a storage no longer declared' ) ;
    }
}
