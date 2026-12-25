<?php

namespace tests\oihana\api\medias ;

use InvalidArgumentException ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaStorageMove ;
use oihana\api\medias\MediaStorageMover ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaNature ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaStorageRefusal ;
use oihana\api\medias\exceptions\MediaStorageRefusedException ;
use oihana\arango\enums\Arango ;
use oihana\files\storage\DiskStorage ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaStorageMover} : what a move of the files of a storage would do, and the move itself — the files
 * copied and checked, the records changed without their `modified`, the files of the source erased, a move taken up
 * again, the room of the target.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaStorageMover::class )]
#[CoversClass( MediaStorageMove::class  )]
final class MediaStorageMoverTest extends TestCase
{
    /**
     * The records, in memory.
     */
    private MediaStorageMoverModel $model ;

    /**
     * The temporary directory of the test.
     */
    private string $root ;

    /**
     * The storage the files leave.
     */
    private DiskStorage $source ;

    /**
     * The storage they go to, its room set by the test.
     */
    private RoomStorage $target ;

    protected function setUp() :void
    {
        $this->root   = sys_get_temp_dir() . '/media-storage-mover-' . bin2hex( random_bytes( 6 ) ) ;
        $this->model  = new MediaStorageMoverModel() ;

        mkdir( $this->root . '/disk'    , 0700 , true ) ;
        mkdir( $this->root . '/archive' , 0700 , true ) ;

        $this->source = new DiskStorage( $this->root . '/disk' ) ;
        $this->target = new RoomStorage( new DiskStorage( $this->root . '/archive' ) ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->root ) ;
    }

    /**
     * Stores a content in a storage, and returns its hash.
     */
    private function file( DiskStorage|RoomStorage $storage , string $content , ?string $sha256 = null ) :string
    {
        $file = $this->root . '/' . bin2hex( random_bytes( 4 ) ) . '.tmp' ;

        file_put_contents( $file , $content ) ;

        $sha256 ??= (string) hash_file( 'sha256' , $file ) ;

        $storage->put( $sha256 , $file ) ;

        unlink( $file ) ;

        return $sha256 ;
    }

    /**
     * Writes a record of the source that holds a content, stored there, and returns its hash.
     */
    private function hosted( string $key , string $catalogue , string $content , ?string $trashed = null ) :string
    {
        $sha256 = $this->file( $this->source , $content ) ;

        $this->record( $key , $catalogue , $sha256 , $trashed ) ;

        return $sha256 ;
    }

    private function mover( array $archived = [] , ?int $minFree = null , ?string $posters = 'archive' ) :MediaStorageMover
    {
        return new MediaStorageMover
        (
            new Catalogues
            ([
                new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 1048576 , storage : $posters ) ,
                new Catalogue( 'sheets'  , 'Sheets'  , [ 'text/plain' ] , 1048576 , storage : 'disk'   ) ,
            ]) ,
            new Storages
            (
                storages     : [ 'disk' => $this->source , 'archive' => $this->target ] ,
                minFreeBytes : $minFree === null ? [] : [ 'archive' => $minFree ] ,
                archived     : $archived
            ) ,
            $this->model
        ) ;
    }

    /**
     * Stores a picture in the source, names it in a record, and returns its hash.
     */
    private function picture( string $key , string $content ) :string
    {
        $sha256 = $this->file( $this->source , $content ) ;

        $this->model->records[ $key ][ MediaProp::COMPANIONS ] = [ [ MediaCompanion::ROLE => MediaCompanionRole::THUMBNAIL , Schema::SHA256 => $sha256 ] ] ;

        return $sha256 ;
    }

    /**
     * Writes a record of the source.
     */
    private function record( string $key , string $catalogue , string $sha256 , ?string $trashed = null , string $nature = MediaNature::HOSTED ) :void
    {
        $this->model->records[ $key ] =
        [
            Schema::SHA256       => $sha256 ,
            MediaProp::CATALOGUE => $catalogue ,
            MediaProp::NATURE    => $nature ,
            MediaProp::STORAGE   => 'disk' ,
            MediaProp::TRASHED   => $trashed ,
            Schema::MODIFIED     => '2026-01-01T00:00:00.000Z' ,
        ] ;
    }

    public function testThePlanTellsWhatWouldMoveAndWritesNothing() :void
    {
        $one    = $this->hosted( 'p1' , 'posters' , 'one'   ) ;
        $shared = $this->hosted( 'p2' , 'posters' , 'two'   ) ;
        $this->record( 's1' , 'sheets' , $shared ) ;
        $there  = $this->hosted( 'p3' , 'posters' , 'three' ) ;
        $this->file( $this->target , 'three' ) ;
        $this->record( 'p4' , 'posters' , str_repeat( 'a' , 64 ) ) ;
        $this->record( 'p5' , 'posters' , str_repeat( 'b' , 64 ) , nature : 'linked' ) ;

        $this->target->free = 1000 ;

        $plan = $this->mover( minFree : 100 )->plan( 'disk' , 'archive' , [ 'posters' ] ) ;

        $this->assertSame( 4 , $plan->records ) ;
        $this->assertSame( 4 , $plan->files ) ;
        $this->assertSame( 3 + 3 + 5 , $plan->bytes ) ;
        $this->assertSame( 1 , $plan->present ) ;
        $this->assertSame( 1 , $plan->shared ) ;
        $this->assertSame( 3 + 3 , $plan->needed ) ;
        $this->assertSame( [ str_repeat( 'a' , 64 ) ] , $plan->missing ) ;
        $this->assertSame( 1000 , $plan->free ) ;
        $this->assertSame( 100 , $plan->minFree ) ;
        $this->assertTrue( $plan->fits() ) ;
        $this->assertSame( [] , $plan->senders ) ;

        $this->assertSame( [] , $this->model->updates ) ;
        $this->assertTrue( $this->source->has( $one ) ) ;
        $this->assertFalse( $this->target->has( $one ) ) ;
        $this->assertTrue( $this->target->has( $there ) ) ;
    }

    public function testTheMoveCopiesTheFilesChangesTheRecordsAndErasesTheSource() :void
    {
        $one   = $this->hosted( 'p1' , 'posters' , 'one' ) ;
        $two   = $this->hosted( 'p2' , 'posters' , 'two' , trashed : '2026-12-01T00:00:00.000Z' ) ;
        $files = [] ;

        $done = $this->mover()->move( 'disk' , 'archive' , [ 'posters' ] , progress : function( string $sha256 ) use ( &$files ) :void { $files[] = $sha256 ; } ) ;

        $this->assertSame( 2 , $done->moved ) ;
        $this->assertSame( 2 , $done->changed ) ;
        $this->assertSame( 2 , $done->erased ) ;
        $this->assertSame( [] , $done->failures ) ;
        $this->assertFalse( $done->stopped ) ;
        $this->assertSame( [ $one , $two ] , $files ) ;

        $this->assertSame( 'one' , (string) file_get_contents( (string) $this->target->path( $one ) ) ) ;
        $this->assertTrue( $this->target->has( $two ) ) ;
        $this->assertFalse( $this->source->has( $one ) ) ;
        $this->assertFalse( $this->source->has( $two ) ) ;

        foreach ( [ 'p1' , 'p2' ] as $key )
        {
            $this->assertSame( 'archive' , $this->model->records[ $key ][ MediaProp::STORAGE ] ) ;
            $this->assertSame( '2026-01-01T00:00:00.000Z' , $this->model->records[ $key ][ Schema::MODIFIED ] ) ;
        }

        foreach ( $this->model->updates as $update )
        {
            $this->assertSame( [ MediaProp::STORAGE => 'archive' ] , $update[ Arango::DOC ] ) ;
            $this->assertFalse( $update[ Arango::TOUCH ] ) ;
        }
    }

    public function testARecordGoesWithTheFilesKeptWithIt() :void
    {
        $pdf     = $this->hosted( 'p1' , 'posters' , 'pdf' ) ;
        $picture = $this->picture( 'p1' , 'first page' ) ;

        $plan = $this->mover()->plan( 'disk' , 'archive' ) ;

        $this->assertSame( 1  , $plan->records , 'one record, whatever its files' ) ;
        $this->assertSame( 2  , $plan->files   ) ;
        $this->assertSame( 13 , $plan->needed  ) ;
        $this->assertSame( 0  , $plan->shared  ) ;

        $done = $this->mover()->move( 'disk' , 'archive' ) ;

        $this->assertSame( [ 2 , 1 , 2 ] , [ $done->moved , $done->changed , $done->erased ] ) ;
        $this->assertCount( 1 , $this->model->updates ) ;
        $this->assertSame( 'archive' , $this->model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;

        foreach ( [ $pdf , $picture ] as $sha256 )
        {
            $this->assertTrue ( $this->target->has( $sha256 ) ) ;
            $this->assertFalse( $this->source->has( $sha256 ) ) ;
        }
    }

    public function testARecordStaysWhileAFileKeptWithItIsNotCopied() :void
    {
        $pdf     = $this->hosted( 'p1' , 'posters' , 'pdf' ) ;
        $picture = $this->picture( 'p1' , 'first page' ) ;

        $this->target->free = 1000 ;

        $target = $this->target ;
        $done   = $this->mover( minFree : 100 )->move( 'disk' , 'archive' , progress : function() use ( $target ) :void { $target->free = 101 ; } ) ;

        $this->assertTrue( $done->stopped ) ;
        $this->assertSame( [ 0 , 0 ] , [ $done->changed , $done->erased ] ) ;
        $this->assertSame( 'disk' , $this->model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;
        $this->assertTrue( $this->source->has( $pdf     ) , 'its record still reads it there' ) ;
        $this->assertTrue( $this->source->has( $picture ) ) ;

        $this->target->free = 1000 ;

        $again = $this->mover( minFree : 100 )->move( 'disk' , 'archive' ) ;

        $this->assertSame( [ 1 , 1 , 2 ] , [ $again->present , $again->changed , $again->erased ] , 'the move is taken up again' ) ;
    }

    public function testARecordWhosePictureIsLostStaysWhole() :void
    {
        $pdf     = $this->hosted( 'p1' , 'posters' , 'pdf' ) ;
        $picture = $this->picture( 'p1' , 'first page' ) ;

        $this->source->delete( $picture ) ;

        $done = $this->mover()->move( 'disk' , 'archive' ) ;

        $this->assertSame( [ $picture ] , $done->missing ) ;
        $this->assertSame( [ $picture . ' : the source does not hold it.' ] , $done->failures ) ;
        $this->assertSame( 0 , $done->changed ) ;
        $this->assertTrue( $this->source->has( $pdf ) ) ;
    }

    public function testAMediaOfAnotherSiteGoesWithItsPicture() :void
    {
        $this->record( 'v1' , 'posters' , '' , nature : MediaNature::EMBEDDED ) ;

        $picture = $this->picture( 'v1' , 'an image of the film' ) ;

        $done = $this->mover()->move( 'disk' , 'archive' ) ;

        $this->assertSame( [ 1 , 1 , 1 , 1 ] , [ $done->files , $done->moved , $done->changed , $done->erased ] ) ;
        $this->assertSame( 'archive' , $this->model->records[ 'v1' ][ MediaProp::STORAGE ] ) ;
        $this->assertTrue ( $this->target->has( $picture ) ) ;
        $this->assertFalse( $this->source->has( $picture ) ) ;
    }

    public function testAFileARecordNamesTwiceCountsOnce() :void
    {
        $this->hosted( 'p1' , 'posters' , 'one' ) ;
        $this->picture( 'p1' , 'one' ) ;

        $done = $this->mover()->move( 'disk' , 'archive' ) ;

        $this->assertSame( [ 1 , 0 , 1 , 1 , 1 ] , [ $done->files , $done->shared , $done->moved , $done->changed , $done->erased ] ) ;
    }

    public function testAPictureTwoRecordsHoldLeavesTheSourceWithTheLastOne() :void
    {
        $one = $this->hosted( 'p1' , 'posters' , 'one' ) ;
        $two = $this->hosted( 's1' , 'sheets'  , 'two' ) ;

        $picture = $this->picture( 'p1' , 'same page' ) ;
        $this->picture( 's1' , 'same page' ) ;

        $done = $this->mover()->move( 'disk' , 'archive' , [ 'posters' ] ) ;

        $this->assertSame( [ 1 , 1 , 1 ] , [ $done->shared , $done->changed , $done->erased ] ) ;
        $this->assertFalse( $this->source->has( $one ) ) ;
        $this->assertTrue( $this->source->has( $picture ) , 'the other record still holds it' ) ;

        $done = $this->mover()->move( 'disk' , 'archive' , [ 'sheets' ] ) ;

        $this->assertSame( [ 1 , 2 ] , [ $done->changed , $done->erased ] ) ;
        $this->assertFalse( $this->source->has( $two     ) ) ;
        $this->assertFalse( $this->source->has( $picture ) ) ;
    }

    public function testWithoutCataloguesEveryRecordOfTheSourceMoves() :void
    {
        $this->hosted( 'p1' , 'posters' , 'one' ) ;
        $this->hosted( 's1' , 'sheets'  , 'two' ) ;

        $done = $this->mover()->move( 'disk' , 'archive' ) ;

        $this->assertSame( 2 , $done->changed ) ;
        $this->assertSame( [ 'sheets' ] , $done->senders ) ;
        $this->assertSame( 'archive' , $this->model->records[ 's1' ][ MediaProp::STORAGE ] ) ;
    }

    public function testAFileSharedWithARecordThatDoesNotMoveStaysInTheSource() :void
    {
        $sha256 = $this->hosted( 'p1' , 'posters' , 'one' ) ;
        $this->record( 's1' , 'sheets' , $sha256 ) ;

        $done = $this->mover()->move( 'disk' , 'archive' , [ 'posters' ] ) ;

        $this->assertSame( 1 , $done->moved ) ;
        $this->assertSame( 0 , $done->erased ) ;
        $this->assertSame( 1 , $done->shared ) ;
        $this->assertTrue( $this->source->has( $sha256 ) ) ;
        $this->assertTrue( $this->target->has( $sha256 ) ) ;
        $this->assertSame( 'archive' , $this->model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;
        $this->assertSame( 'disk'    , $this->model->records[ 's1' ][ MediaProp::STORAGE ] ) ;
    }

    public function testKeepLeavesTheFilesInTheSource() :void
    {
        $sha256 = $this->hosted( 'p1' , 'posters' , 'one' ) ;

        $done = $this->mover()->move( 'disk' , 'archive' , [ 'posters' ] , keep : true ) ;

        $this->assertSame( 1 , $done->changed ) ;
        $this->assertSame( 0 , $done->erased ) ;
        $this->assertTrue( $this->source->has( $sha256 ) ) ;
        $this->assertTrue( $this->target->has( $sha256 ) ) ;
    }

    public function testAMoveRunAgainTakesUpWhereItStopped() :void
    {
        $one = $this->hosted( 'p1' , 'posters' , 'one' ) ;
        $two = $this->hosted( 'p2' , 'posters' , 'two' ) ;

        // A first run stopped after its copy : the file is in the target, its record still names the source.
        $this->file( $this->target , 'one' ) ;
        $this->model->records[ 'p2' ][ MediaProp::STORAGE ] = 'archive' ;
        $this->file( $this->target , 'two' ) ;

        $plan = $this->mover()->plan( 'disk' , 'archive' ) ;

        $this->assertSame( 1 , $plan->records ) ;
        $this->assertSame( 1 , $plan->present ) ;
        $this->assertSame( 0 , $plan->needed ) ;

        $done = $this->mover()->move( 'disk' , 'archive' ) ;

        $this->assertSame( 1 , $done->moved ) ;
        $this->assertSame( 'archive' , $this->model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;
        $this->assertFalse( $this->source->has( $one ) ) ;

        // The file of the record moved before still waits in the source : no record holds it, the prune erases it.
        $this->assertTrue( $this->source->has( $two ) ) ;

        $again = $this->mover()->move( 'disk' , 'archive' ) ;

        $this->assertSame( 0 , $again->records ) ;
        $this->assertSame( 0 , $again->moved ) ;
    }

    public function testACopyThatDoesNotGiveItsHashLeavesItsRecords() :void
    {
        $sha256 = $this->hosted( 'p1' , 'posters' , 'one' ) ;
        $this->file( $this->target , 'not one' , $sha256 ) ;

        $done = $this->mover()->move( 'disk' , 'archive' ) ;

        $this->assertSame( 0 , $done->moved ) ;
        $this->assertSame( 0 , $done->changed ) ;
        $this->assertCount( 1 , $done->failures ) ;
        $this->assertStringContainsString( 'does not give its hash' , $done->failures[ 0 ] ) ;
        $this->assertSame( 'disk' , $this->model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;
        $this->assertTrue( $this->source->has( $sha256 ) ) ;

        // The file was not written by the move : it stays, for whoever placed it.
        $this->assertTrue( $this->target->has( $sha256 ) ) ;
    }

    public function testAFileTheSourceLacksIsAFailureAndItsRecordStays() :void
    {
        $this->record( 'p1' , 'posters' , str_repeat( 'a' , 64 ) ) ;
        $this->hosted( 'p2' , 'posters' , 'two' ) ;

        $done = $this->mover()->move( 'disk' , 'archive' ) ;

        $this->assertSame( 1 , $done->moved ) ;
        $this->assertCount( 1 , $done->failures ) ;
        $this->assertStringContainsString( 'the source does not hold it' , $done->failures[ 0 ] ) ;
        $this->assertSame( 'disk' , $this->model->records[ 'p1' ][ MediaProp::STORAGE ] ) ;
    }

    public function testFilesThatDoNotFitAreRefusedBeforeAnyCopy() :void
    {
        $sha256 = $this->hosted( 'p1' , 'posters' , 'one' ) ;

        $this->target->free = 102 ;

        $plan = $this->mover( minFree : 100 )->plan( 'disk' , 'archive' ) ;

        $this->assertFalse( $plan->fits() ) ;

        try
        {
            $this->mover( minFree : 100 )->move( 'disk' , 'archive' ) ;
            $this->fail( 'The move should be refused.' ) ;
        }
        catch ( MediaStorageRefusedException $refusal )
        {
            $this->assertSame( MediaStorageRefusal::NO_ROOM , $refusal->reason ) ;
            $this->assertSame( 'archive' , $refusal->storage ) ;
        }

        $this->assertFalse( $this->target->has( $sha256 ) ) ;
        $this->assertSame( [] , $this->model->updates ) ;
    }

    public function testTheMoveStopsAtTheFirstFileThatNoLongerFits() :void
    {
        $one = $this->hosted( 'p1' , 'posters' , 'one' ) ;
        $two = $this->hosted( 'p2' , 'posters' , 'two' ) ;

        $this->target->free = 1000 ;

        $target = $this->target ;
        $done   = $this->mover( minFree : 100 )->move( 'disk' , 'archive' , progress : function() use ( $target ) :void { $target->free = 101 ; } ) ;

        $this->assertTrue( $done->stopped ) ;
        $this->assertSame( 1 , $done->moved ) ;
        $this->assertTrue( $this->target->has( $one ) ) ;
        $this->assertFalse( $this->target->has( $two ) ) ;
        $this->assertSame( 'disk' , $this->model->records[ 'p2' ][ MediaProp::STORAGE ] ) ;
    }

    public function testTheStoragesOfAMoveMustBeUsable() :void
    {
        $cases =
        [
            [ 'disk'    , 'disk'    , [] , [] ] ,
            [ 'nowhere' , 'archive' , [] , [] ] ,
            [ 'disk'    , 'nowhere' , [] , [] ] ,
            [ 'disk'    , 'archive' , [] , [ 'archive' ] ] ,
            [ 'disk'    , 'archive' , [ 'unknown' ] , [] ] ,
        ] ;

        foreach ( $cases as [ $source , $target , $catalogues , $archived ] )
        {
            try
            {
                $this->mover( $archived )->plan( $source , $target , $catalogues ) ;
                $this->fail( sprintf( 'The move of "%s" to "%s" should be refused.' , $source , $target ) ) ;
            }
            catch ( InvalidArgumentException $exception )
            {
                $this->assertNotSame( '' , $exception->getMessage() ) ;
            }
        }
    }

    public function testAnArchivedSourceGivesItsFiles() :void
    {
        $this->hosted( 'p1' , 'posters' , 'one' ) ;

        $done = $this->mover( [ 'disk' ] )->move( 'disk' , 'archive' ) ;

        $this->assertSame( 1 , $done->changed ) ;
    }

    public function testTheCataloguesChosenThatStillSendToTheSourceAreNamed() :void
    {
        $plan = $this->mover( posters : 'disk' )->plan( 'disk' , 'archive' , [ 'posters' ] ) ;

        $this->assertSame( [ 'posters' ] , $plan->senders ) ;
    }

    public function testFitsKeepsTheGuard() :void
    {
        $this->assertTrue ( new MediaStorageMove( 'a' , 'b' , needed : 900 )->fits() ) ;
        $this->assertTrue ( new MediaStorageMove( 'a' , 'b' , needed : 900 , free : 1000 , minFree : 100 )->fits() ) ;
        $this->assertFalse( new MediaStorageMove( 'a' , 'b' , needed : 901 , free : 1000 , minFree : 100 )->fits() ) ;
        $this->assertFalse( new MediaStorageMove( 'a' , 'b' , needed : 1001 , free : 1000 )->fits() ) ;
    }
}
