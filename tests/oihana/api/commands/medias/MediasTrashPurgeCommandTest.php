<?php

namespace tests\oihana\api\commands\medias ;

use InvalidArgumentException ;

use oihana\api\commands\medias\MediasTrashPurgeCommand ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaRecordsModel ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediasTrashPurgeCommand} : a dry run by default, the purge with `--yes`.
 *
 * @package tests\oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasTrashPurgeCommand::class )]
final class MediasTrashPurgeCommandTest extends TestCase
{
    /**
     * The records, in memory.
     */
    private MediaRecordsModel $model ;

    /**
     * The root of the disk storage.
     */
    private string $root ;

    protected function setUp() :void
    {
        $this->root  = sys_get_temp_dir() . '/medias-trash-purge-' . bin2hex( random_bytes( 6 ) ) ;
        $this->model = new MediaRecordsModel() ;

        mkdir( $this->root , 0700 , true ) ;

        $this->model->records[] =
        [
            Schema::_KEY         => '7' ,
            Schema::NAME         => 'Old poster' ,
            Schema::SHA256       => str_repeat( 'a' , 64 ) ,
            MediaProp::CATALOGUE => 'posters' ,
            MediaProp::NATURE    => MediaNature::REMOTE ,
            MediaProp::TRASHED   => '2027-01-01T00:00:00.000Z' ,
        ] ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->root ) ;
    }

    private function tester() :CommandTester
    {
        $purger = new MediaPurger
        (
            new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 1048576 ) ] ) ,
            new Storages( [ 'disk' => new DiskStorage( $this->root ) ] ) ,
            $this->model ,
            fn() :string => '2027-03-01T08:00:00.000Z'
        ) ;

        return new CommandTester
        (
            new MediasTrashPurgeCommand
            (
                'command:medias:trash:purge' ,
                ControllerContainer::create( [ MediaPurger::class => $purger ] ) ,
                [ MediasTrashPurgeCommand::PURGER => MediaPurger::class ]
            )
        ) ;
    }

    public function testADryRunListsAndRemovesNothing() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( '7 · posters · Old poster' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 media would be purged' , $tester->getDisplay() ) ;
        $this->assertCount( 1 , $this->model->records ) ;
    }

    public function testYesPurges() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '1 media purged' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->model->records ) ;
    }

    public function testNothingToPurge() :void
    {
        $this->model->records = [] ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'No media to purge' , $tester->getDisplay() ) ;
    }

    public function testTheCommandNeedsTheWayOut() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasTrashPurgeCommand( 'command:medias:trash:purge' , ControllerContainer::create() , [] ) ;
    }
}
