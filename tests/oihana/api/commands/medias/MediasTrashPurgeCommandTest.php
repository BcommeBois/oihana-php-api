<?php

namespace tests\oihana\api\commands\medias ;

use InvalidArgumentException ;

use oihana\api\commands\medias\MediasTrashPurgeCommand ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaDeposits ;
use oihana\api\medias\MediaPurger ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShares ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaDepositsFixtureTrait ;
use tests\oihana\api\medias\MediaRecordsModel ;
use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaSharesModel ;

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
    use MediaDepositsFixtureTrait ;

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

    /**
     * The shares : one ended on 2027-01-01, purged after thirty days ; one ended on 2027-02-20, kept.
     */
    private function shares( MediaSharesModel $edges ) :MediaShares
    {
        $edges->edges[ '9001' ] = [ '_key' => '9001' , '_from' => 'medias_folders/200' , '_to' => 'users/4711' , 'expires' => '2027-01-01T00:00:00Z' ] ;
        $edges->edges[ '9002' ] = [ '_key' => '9002' , '_from' => 'medias_folders/200' , '_to' => 'users/4713' , 'expires' => '2027-02-20T00:00:00Z' ] ;

        $ends = new MediaShareEndsModel() ;

        return new MediaShares
        (
            $edges ,
            [ 'folder' => $ends , 'media' => $ends , 'user' => $ends , 'role' => $ends ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            $ends ,
            static fn() :string => '2027-03-01T08:00:00.000Z'
        ) ;
    }

    private function tester( ?MediaShares $shares = null , ?MediaShareLinks $links = null , ?MediaDeposits $deposits = null ) :CommandTester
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
                [
                    MediasTrashPurgeCommand::DEPOSITS => $deposits ,
                    MediasTrashPurgeCommand::LINKS    => $links ,
                    MediasTrashPurgeCommand::PURGER   => MediaPurger::class ,
                    MediasTrashPurgeCommand::SHARES   => $shares ,
                ]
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

    public function testADryRunListsTheExpiredSharesToo() :void
    {
        $edges  = new MediaSharesModel() ;
        $tester = $this->tester( $this->shares( $edges ) ) ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'share 9001 · medias_folders/200 → users/4711' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 shares would be purged' , $tester->getDisplay() ) ;
        $this->assertCount( 2 , $edges->edges ) ;
    }

    public function testYesPurgesTheExpiredSharesToo() :void
    {
        $edges  = new MediaSharesModel() ;
        $tester = $this->tester( $this->shares( $edges ) ) ;

        $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '1 shares purged' , $tester->getDisplay() ) ;
        $this->assertSame( [ '9002' ] , array_map( strval( ... ) , array_keys( $edges->edges ) ) ) ;
    }

    public function testWithoutTheSharesNoShareIsRead() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringNotContainsString( 'share' , $tester->getDisplay() ) ;
    }

    public function testTheCommandNeedsTheWayOut() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasTrashPurgeCommand( 'command:medias:trash:purge' , ControllerContainer::create() , [] ) ;
    }

    public function testTheExpiredShareLinksArePurgedToo() :void
    {
        $this->openLinks() ;
        $this->link( fields : [ 'expires' => '2027-01-20T08:00:00Z' ] ) ;
        $this->link( 'media' , '100042' ) ;

        $this->now = '2027-03-01T08:00:00Z' ;

        $tester = $this->tester( links : $this->links ) ;

        $this->assertSame( 0 , $tester->execute( [] ) ) ;
        $this->assertStringContainsString( 'share link 9001 · folder → 200 · ended on 2027-01-20T08:00:00Z' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 share links would be purged' , $tester->getDisplay() ) ;
        $this->assertCount( 2 , $this->records->links ) ;

        $tester = $this->tester( links : $this->links ) ;

        $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '1 share links purged' , $tester->getDisplay() ) ;
        $this->assertSame( [ '9002' ] , array_map( strval( ... ) , array_keys( $this->records->links ) ) , 'kept thirty days after its end' ) ;
    }

    public function testTheFilesReceivedLeaveAfterTheirDaysWithThoseNoRecordHolds() :void
    {
        $this->openRoom() ;

        try
        {
            $deposit = $this->send() ;
            $stray   = str_repeat( 'a' , 64 ) ;

            $this->yard->put( $stray , $this->picture( 'red' ) ) ;

            foreach ( [ (string) $deposit->_key , $stray ] as $key )
            {
                touch( (string) $this->yard->path( $key ) , (int) strtotime( $this->now ) ) ;
            }

            clearstatcache() ;

            $this->now = '2027-02-11T08:00:00Z' ;

            $tester = $this->tester( deposits : $this->room() ) ;

            $this->assertSame( 0 , $tester->execute( [] ) ) ;
            $this->assertStringContainsString( 'received file ' . (string) $deposit->_key , $tester->getDisplay() ) ;
            $this->assertStringContainsString( '1 received files would be purged' , $tester->getDisplay() ) ;
            $this->assertStringContainsString( '1 files without a record would be erased' , $tester->getDisplay() ) ;
            $this->assertCount( 2 , [ ...$this->yard->keys() ] ) ;

            $tester = $this->tester( deposits : $this->room() ) ;

            $this->assertSame( 0 , $tester->execute( [ '--yes' => true ] ) ) ;
            $this->assertStringContainsString( '1 received files purged' , $tester->getDisplay() ) ;
            $this->assertStringContainsString( '1 files without a record erased' , $tester->getDisplay() ) ;
            $this->assertSame( [ [] , [] ] , [ $this->waiting->deposits , [ ...$this->yard->keys() ] ] ) ;
        }
        finally
        {
            deleteDirectory( $this->files ) ;
        }
    }
}
