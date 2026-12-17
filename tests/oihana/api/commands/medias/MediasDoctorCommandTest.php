<?php

namespace tests\oihana\api\commands\medias ;

use InvalidArgumentException ;

use oihana\api\commands\medias\MediasDoctorCommand ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaDoctor ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaDoctorModel ;
use tests\oihana\api\medias\RoomStorage ;

use function oihana\files\deleteDirectory ;
use function oihana\files\storage\hashPath ;

/**
 * Tests of {@see MediasDoctorCommand} : the report, the failure that sends the alert, the prune.
 *
 * @package tests\oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasDoctorCommand::class )]
final class MediasDoctorCommandTest extends TestCase
{
    private string $directory ;

    private MediaDoctorModel $model ;

    private RoomStorage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-doctor-' . bin2hex( random_bytes( 6 ) ) ;
        $this->model     = new MediaDoctorModel() ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;

        $this->storage = new RoomStorage( new DiskStorage( $this->directory . '/storage' ) , free : 200 * 1024 ** 3 , total : 250 * 1024 ** 3 ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    private function store( string $content ) :string
    {
        $file = $this->directory . '/' . bin2hex( random_bytes( 4 ) ) . '.txt' ;
        file_put_contents( $file , $content ) ;

        $sha256 = hash( 'sha256' , $content ) ;
        $this->storage->put( $sha256 , $file ) ;

        return $sha256 ;
    }

    private function record( string $key , string $sha256 , int $size ) :void
    {
        $this->model->records[] =
        [
            Schema::_KEY         => $key ,
            Schema::CONTENT_SIZE => $size ,
            Schema::SHA256       => $sha256 ,
            MediaProp::CATALOGUE => 'posters' ,
            MediaProp::NATURE    => MediaNature::HOSTED ,
            MediaProp::STORAGE   => 'disk' ,
        ] ;
    }

    private function tester( ?int $alertFreeBytes = 25 * 1024 ** 3 ) :CommandTester
    {
        $doctor = new MediaDoctor
        (
            new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 1048576 , maxTotalBytes : 5 * 1024 ** 3 ) ] ) ,
            new Storages( [ 'disk' => $this->storage ] ) ,
            $this->model ,
            alertFreeBytes : $alertFreeBytes ,
            clock          : fn() :int => 1_800_000_000
        ) ;

        return new CommandTester
        (
            new MediasDoctorCommand
            (
                'command:medias:doctor' ,
                ControllerContainer::create( [ MediaDoctor::class => $doctor ] ) ,
                [ MediasDoctorCommand::DOCTOR => MediaDoctor::class ]
            )
        ) ;
    }

    public function testASoundLibraryEndsOnASuccessWithReadableSizes() :void
    {
        $this->record( '1' , $this->store( 'spring fair' ) , 11 ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;

        $display = $tester->getDisplay() ;

        $this->assertStringContainsString( '200 GB' , $display , 'the room left, readable' ) ;
        $this->assertStringContainsString( '250 GB' , $display ) ;
        $this->assertStringContainsString( '5 GB'   , $display , 'the room of the catalogue' ) ;
        $this->assertStringContainsString( 'The media library is sound.' , $display ) ;
    }

    public function testAStorageShortOfRoomEndsOnAFailure() :void
    {
        $this->storage->free = 20 * 1024 ** 3 ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'The storage "disk" has 20 GB left, under the 25 GB of the alert.' , preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ?? '' ) ;
    }

    public function testARecordWithoutItsFileEndsOnAFailure() :void
    {
        $this->record( '9' , hash( 'sha256' , 'gone' ) , 4 ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Records without their file : 1' , $tester->getDisplay() ) ;
    }

    public function testAFileNoRecordHoldsIsReportedWithoutAFailure() :void
    {
        $this->store( 'lost' ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'Files no record holds : 1 (4 B)' , $tester->getDisplay() ) ;
    }

    public function testThePruneIsADryRunWithoutYes() :void
    {
        $sha256 = $this->store( 'lost' ) ;

        touch( $this->directory . '/storage/' . hashPath( $sha256 ) , 1_700_000_000 ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true ] ) ) ;
        $this->assertStringContainsString( 'DRY-RUN' , $tester->getDisplay() ) ;
        $this->assertTrue( $this->storage->has( $sha256 ) ) ;

        $this->assertSame( 0 , $tester->execute( [ '--prune' => true , '--yes' => true ] ) ) ;
        $this->assertFalse( $this->storage->has( $sha256 ) ) ;
    }

    public function testYesAloneRemovesNothing() :void
    {
        $sha256 = $this->store( 'lost' ) ;

        touch( $this->directory . '/storage/' . hashPath( $sha256 ) , 1_700_000_000 ) ;

        $this->tester()->execute( [ '--yes' => true ] ) ;

        $this->assertTrue( $this->storage->has( $sha256 ) ) ;
    }

    public function testVerifyReadsEveryFileAgain() :void
    {
        $this->record( '1' , $this->store( 'spring fair' ) , 11 ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--verify' => true ] ) ) ;
        $this->assertStringContainsString( 'Files that no longer give their hash : 0' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'every file was read again' , $tester->getDisplay() ) ;
    }

    public function testTheDoctorIsRequired() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasDoctorCommand( 'command:medias:doctor' , ControllerContainer::create() , [] ) ;
    }
}
