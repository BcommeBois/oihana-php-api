<?php

namespace tests\oihana\api\medias\helpers ;

use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\Storages ;
use oihana\files\enums\SvgThreat ;
use oihana\files\storage\DiskStorage ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\medias\helpers\mediaAssertSafeRecord ;
use function oihana\files\deleteDirectory ;

/**
 * The refusal of a media of the library whose file is a SVG that does more than draw.
 *
 * @package tests\oihana\api\medias\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\medias\helpers\mediaAssertSafeRecord' )]
final class MediaAssertSafeRecordTest extends TestCase
{
    /**
     * A SVG that runs a script.
     */
    private const string UNSAFE = '<svg xmlns="http://www.w3.org/2000/svg"><script/></svg>' ;

    /**
     * The files of the test.
     */
    private string $directory ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-safe-record-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Checks a record whose file holds a content.
     *
     * @param array<string, mixed> $changes What differs from a SVG kept by the API.
     */
    private function check( string $content , array $changes = [] ) :void
    {
        $file    = $this->directory . '/drawing.svg' ;
        $sha256  = hash( 'sha256' , $content ) ;
        $storage = new DiskStorage( $this->directory . '/storage' ) ;

        file_put_contents( $file , $content ) ;

        $storage->put( $sha256 , $file ) ;

        $media = (object) [ 'nature' => 'hosted' , 'encodingFormat' => 'image/svg+xml' , 'storage' => 'disk' , 'sha256' => $sha256 , ...$changes ] ;

        mediaAssertSafeRecord( 'icons' , $media , new Storages( [ 'disk' => $storage ] ) ) ;
    }

    /**
     * Checks that a record is refused, and returns what was found.
     *
     * @param array<string, mixed> $changes
     */
    private function threats( array $changes = [] ) :mixed
    {
        try
        {
            $this->check( self::UNSAFE , $changes ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( [ MediaRejection::UNSAFE_SVG , 'icons' ] , [ $rejection->reason , $rejection->catalogue ] ) ;
            return $rejection->details[ 'threats' ] ?? null ;
        }

        $this->fail( 'The SVG should be refused.' ) ;
    }

    public function testASvgThatOnlyDrawsPasses() :void
    {
        $this->expectNotToPerformAssertions() ;

        $this->check( '<svg xmlns="http://www.w3.org/2000/svg"><path d="M0 0h4"/></svg>' ) ;
    }

    public function testASvgThatRunsCodeIsRefusedWithWhatWasFound() :void
    {
        $this->assertSame( [ SvgThreat::SCRIPT ] , $this->threats() ) ;
    }

    public function testASvgThatCannotBeReadIsNotSafe() :void
    {
        $this->assertSame( [ SvgThreat::UNREADABLE ] , $this->threats( [ 'storage' => 'gone' ] ) , 'a storage no longer declared' ) ;
        $this->assertSame( [ SvgThreat::UNREADABLE ] , $this->threats( [ 'storage' => null   ] ) ) ;
    }

    public function testAnotherTypeOrAMediaWithoutItsFileIsNotRead() :void
    {
        $this->expectNotToPerformAssertions() ;

        $this->check( self::UNSAFE , [ 'encodingFormat' => 'image/png' ] ) ;
        $this->check( self::UNSAFE , [ 'nature'         => 'embedded'  ] ) ;
    }
}
