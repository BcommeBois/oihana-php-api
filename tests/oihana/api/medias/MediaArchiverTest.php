<?php

namespace tests\oihana\api\medias ;

use Imagick ;
use ImagickPixel ;
use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaArchiver ;
use oihana\api\medias\MediaCopier ;
use oihana\api\medias\MediaSize ;
use oihana\api\medias\Storages ;
use oihana\files\storage\DiskStorage ;
use oihana\models\interfaces\StreamModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaArchiver} : what an archive would be, what it lacks, and what it holds.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaArchiver::class )]
final class MediaArchiverTest extends TestCase
{
    private string $directory ;

    private DiskStorage $disk ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/media-archiver-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/storage' , recursive : true ) ;
        mkdir( $this->directory . '/copies' ) ;

        $this->disk = new DiskStorage( $this->directory . '/storage' ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    private function archiver( int $maxBytes = 1000 , int $maxFiles = 3 ) :MediaArchiver
    {
        return new MediaArchiver( self::catalogues() , $this->storages() , $this->copier() , $maxBytes , $maxFiles ) ;
    }

    private static function catalogues() :Catalogues
    {
        $sizes = [ new MediaSize( 'thumb' , 10 ) , new MediaSize( 'large' , 20 ) ] ;

        return new Catalogues
        ([
            new Catalogue( 'posters'  , 'Posters'  , [ 'image/*' ]         , 1048576 , maxPixels : 1000000 , copies : 'demand' , sizes : $sizes ) ,
            new Catalogue( 'leaflets' , 'Leaflets' , [ 'application/pdf' ] , 1048576 ) ,
        ]) ;
    }

    private function copier() :MediaCopier
    {
        return new MediaCopier( self::catalogues() , $this->storages() , $this->createStub( StreamModel::class ) , $this->directory ) ;
    }

    /**
     * A document kept in the storage.
     *
     * @param list<string> $ancestors
     */
    private function leaflet( string $key , string $name , array $ancestors , string $contents = 'pdf' ) :object
    {
        $path = $this->directory . '/' . $key ;

        file_put_contents( $path , $contents ) ;

        $sha256 = (string) hash_file( 'sha256' , $path ) ;

        $this->disk->put( $sha256 , $path ) ;

        return (object)
        [
            '_key'           => $key ,
            'name'           => $name ,
            'catalogue'      => 'leaflets' ,
            'encodingFormat' => 'application/pdf' ,
            'contentSize'    => strlen( $contents ) ,
            'storage'        => 'disk' ,
            'sha256'         => $sha256 ,
            'ancestors'      => $ancestors ,
        ] ;
    }

    /**
     * An image of 40 × 20 kept in the storage : its largest copy is 20 × 10.
     */
    private function poster( string $key , string $color ) :object
    {
        $image = new Imagick() ;
        $image->newImage( 40 , 20 , new ImagickPixel( $color ) ) ;
        $image->setImageFormat( 'jpeg' ) ;

        $blob = $image->getImageBlob() ;
        $path = $this->directory . '/' . $key ;

        file_put_contents( $path , $blob ) ;

        $sha256 = (string) hash_file( 'sha256' , $path ) ;

        $this->disk->put( $sha256 , $path ) ;

        return (object)
        [
            '_key'           => $key ,
            'name'           => $key ,
            'catalogue'      => 'posters' ,
            'encodingFormat' => 'image/jpeg' ,
            'contentSize'    => strlen( $blob ) ,
            'width'          => 40 ,
            'height'         => 20 ,
            'storage'        => 'disk' ,
            'sha256'         => $sha256 ,
            'ancestors'      => [] ,
        ] ;
    }

    private function storages() :Storages
    {
        return new Storages( [ 'disk' => $this->disk ] , [ 'disk' => new DiskStorage( $this->directory . '/copies' ) ] ) ;
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function limits() :array
    {
        return
        [
            'no byte'                       => [ 0          , 1     ] ,
            'no file'                       => [ 1          , 0     ] ,
            'more bytes than a zip can say' => [ 4294967296 , 1     ] ,
            'more files than a zip can say' => [ 1          , 65536 ] ,
        ] ;
    }

    #[DataProvider( 'limits' )]
    public function testALimitAnArchiveCannotHoldIsRefused( int $maxBytes , int $maxFiles ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->archiver( $maxBytes , $maxFiles ) ;
    }

    public function testSaysWhatAnArchiveWouldWeigh() :void
    {
        $leaflet = (object) [ 'catalogue' => 'leaflets' , 'encodingFormat' => 'application/pdf' , 'contentSize' => 900 ] ;
        $photo   = (object) [ 'catalogue' => 'posters'  , 'encodingFormat' => 'image/jpeg' , 'contentSize' => 5000 , 'width' => 40 , 'height' => 20 ] ;
        $light   = (object) [ ...(array) $photo , 'contentSize' => 60 ] ;

        $this->assertSame( [ 'files' => 1 , 'bytes' => 900  , 'allowed' => true  ] , $this->archiver()->measure( [ $leaflet ] , 1 ) ) ;
        $this->assertSame( [ 'files' => 1 , 'bytes' => 200  , 'allowed' => true  ] , $this->archiver()->measure( [ $photo ] , 1 ) , 'a byte by pixel of its largest copy' ) ;
        $this->assertSame( [ 'files' => 1 , 'bytes' => 60   , 'allowed' => true  ] , $this->archiver()->measure( [ $light ] , 1 ) , 'its original when it is lighter' ) ;
        $this->assertSame( [ 'files' => 2 , 'bytes' => 1100 , 'allowed' => false ] , $this->archiver()->measure( [ $leaflet , $photo ] , 2 ) ) ;
        $this->assertSame( [ 'files' => 9 , 'bytes' => null , 'allowed' => false ] , $this->archiver()->measure( [ $light ] , 9 ) , 'more files than it holds' ) ;
        $this->assertSame( [ 'files' => 0 , 'bytes' => 0    , 'allowed' => false ] , $this->archiver()->measure( [] , 0 ) ) ;
    }

    public function testAnImageCountsForItsCopyOnceItIsMade() :void
    {
        $red   = $this->poster( '1' , 'red'  ) ;
        $blue  = $this->poster( '2' , 'blue' ) ;
        $made  = $this->copier()->copy( self::catalogues()->get( 'posters' ) ?? $this->fail() , 'disk' , $red->sha256 , 'image/jpeg' , 'large' ) ;
        $bytes = $made->path === null ? null : filesize( $made->path ) ;

        $this->assertIsInt( $bytes ) ;
        $this->assertLessThan( 200 , $bytes , 'a copy weighs less than a byte by pixel' ) ;
        $this->assertSame( [ 'files' => 2 , 'bytes' => $bytes + 200 , 'allowed' => true ] , $this->archiver()->measure( [ $red , $blue ] , 2 ) , 'the copy made, and the estimate of the other' ) ;
    }

    public function testAnArchiveRefusedOnItsEstimateIsAllowedOnceItsCopiesAreMade() :void
    {
        $red  = $this->poster( '1' , 'red'  ) ;
        $blue = $this->poster( '2' , 'blue' ) ;

        $this->assertFalse( $this->archiver( 300 )->measure( [ $red , $blue ] , 2 )[ 'allowed' ] , '2 × 200 estimated' ) ;

        $sum = 0 ;

        foreach ( [ $red , $blue ] as $poster )
        {
            $path = $this->copier()->copy( self::catalogues()->get( 'posters' ) ?? $this->fail() , 'disk' , $poster->sha256 , 'image/jpeg' , 'large' )->path ;
            $sum += $path === null ? 0 : (int) filesize( $path ) ;
        }

        $this->assertLessThanOrEqual( 300 , $sum ) ;
        $this->assertSame( [ 'files' => 2 , 'bytes' => $sum , 'allowed' => true ] , $this->archiver( 300 )->measure( [ $red , $blue ] , 2 ) ) ;
    }

    public function testFindsTheFileThatIsNotThere() :void
    {
        $there = $this->leaflet( '1' , 'Oak' , [ '200' ] ) ;
        $gone  = (object) [ ...(array) $there , '_key' => '2' , 'sha256' => str_repeat( 'a' , 64 ) ] ;
        $away  = (object) [ ...(array) $there , '_key' => '3' , 'storage' => 'cloud' ] ;

        $this->assertNull( $this->archiver()->missing( [ $there ] ) ) ;
        $this->assertSame( $gone , $this->archiver()->missing( [ $there , $gone , $away ] ) ) ;
        $this->assertSame( $away , $this->archiver()->missing( [ $there , $away ] ) , 'its storage is not declared' ) ;
    }

    public function testEachFileLiesInItsFolders() :void
    {
        $folders =
        [
            (object) [ '_key' => '210' , 'name' => 'Oak'   , 'ancestors' => [ '200' ]         ] ,
            (object) [ '_key' => '211' , 'name' => 'North' , 'ancestors' => [ '200' , '210' ] ] ,
        ] ;

        $medias =
        [
            $this->leaflet( '1' , 'Plan'     , [ '100' , '200' ]                 , 'one'   ) ,
            $this->leaflet( '2' , 'plan.pdf' , [ '100' , '200' ]                 , 'two'   ) ,
            $this->leaflet( '3' , 'Plan'     , [ '100' , '200' , '210' , '211' ] , 'three' ) ,
            $this->leaflet( '4' , 'Plan'     , [ '100' , '200' , '220' ]         , 'four'  ) ,
        ] ;

        $zip  = $this->archiver()->zip( '200' , $folders , $medias ) ;
        $body = implode( '' , iterator_to_array( $zip->chunks() , false ) ) ;

        $this->assertCount( 3 , $zip , 'a file whose folder is not given is left out' ) ;
        $this->assertSame( strlen( $body ) , $zip->size() ) ;

        foreach ( [ 'Plan.pdf' , 'plan (2).pdf' , 'Oak/North/Plan.pdf' ] as $path )
        {
            $this->assertStringContainsString( $path , $body ) ;
        }
    }
}
