<?php

namespace tests\oihana\api\medias ;

use Closure ;
use InvalidArgumentException ;
use RuntimeException ;

use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\MediaDeposits ;
use oihana\api\medias\MediaSecurity ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaDeposits} : what a link receives, what waits, and what leaves.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaDeposits::class )]
final class MediaDepositsTest extends TestCase
{
    use MediaDepositsFixtureTrait ;

    protected function setUp() :void
    {
        $this->openRoom() ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->files ) ;
    }

    /**
     * Why a file is refused.
     *
     * @param Closure():mixed $receive
     */
    private function refusal( Closure $receive ) :?string
    {
        try
        {
            $receive() ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertStringNotContainsString( 'posters' , $rejection->getMessage() , 'a visitor reads it' ) ;

            return $rejection->reason ;
        }

        return null ;
    }

    public function testAFileReceivedWaits() :void
    {
        $file = $this->picture() ;
        $size = filesize( $file ) ;
        $hash = hash_file( 'sha256' , $file ) ;

        $deposit = $this->send( $file ) ;
        $this->assertSame
        (
            [
                'created'        => '2027-01-12T08:00:00.000Z' ,
                '_key'           => hash( 'sha256' , '9001:' . $hash ) ,
                'name'           => 'plan.png' ,
                'encodingFormat' => 'image/png' ,
                'contentSize'    => $size ,
                'sha256'         => $hash ,
                'isPartOf'       => '200' ,
                'owner'          => '73005' ,
                'catalogue'      => 'posters' ,
                'depositedBy'    => 'jane.doe@example.org' ,
                'link'           => '9001' ,
                'purgeDate'      => '2027-02-11T08:00:00Z' ,
                'status'         => 'pending' ,
            ] ,
            $this->waiting->deposits[ (string) $deposit->_key ] ?? null
        ) ;
        $this->assertSame( [ 1 , $size ] , $this->taken() ) ;
        $this->assertFileExists( $file , 'the file given stays' ) ;
        $this->assertFileEquals( $file , (string) $this->room()->fileOf( $deposit ) ) ;
        $this->assertSame( [] , $this->library->records , 'nothing is in the library' ) ;
    }

    public function testTheSameFileSentAgainIsTheSameDeposit() :void
    {
        $file = $this->picture() ;

        $first = $this->send( $file ) ;

        $this->assertFalse( $this->room()->receive( $this->door , $file , 'other-name.png' )[ 1 ] ) ;
        $this->assertSame( $first->_key , $this->send( $file , 'other-name.png' )->_key ) ;
        $this->assertSame( [ 1 , filesize( $file ) ] , $this->taken() , 'counted once' ) ;
        $this->assertCount( 1 , $this->waiting->deposits ) ;

        $this->door = $this->depositLink( [ 'email' => 'john.roe@example.org' ] ) ;

        $this->send( $file ) ;

        $this->assertCount( 2 , $this->waiting->deposits , 'another link sends its own' ) ;
    }

    public function testTheSameFileSentTwiceAtTheSameInstantIsCountedOnce() :void
    {
        $file = $this->picture() ;

        $this->waiting->before = function( string $key ) :void
        {
            $this->waiting->deposits[ $key ] = [ '_key' => $key , 'name' => 'first.png' , 'status' => 'pending' ] ;
        } ;

        $this->records->links[ '9001' ][ 'files' ] = 1 ;
        $this->records->links[ '9001' ][ 'bytes' ] = filesize( $file ) ;

        $this->assertSame( 'first.png' , $this->send( $file , 'second.png' )->name , 'the other one is kept' ) ;
        $this->assertSame( [ 1 , filesize( $file ) ] , $this->taken() ) ;
    }

    public function testAFileThatCannotBeWrittenIsNotCounted() :void
    {
        $this->waiting->fails = true ;

        try
        {
            $this->send() ;
            $this->fail( 'The base refuses.' ) ;
        }
        catch ( RuntimeException $error )
        {
            $this->assertStringContainsString( 'unique constraint' , $error->getMessage() ) ;
        }

        $this->assertSame( [ 0 , 0 ] , $this->taken() ) ;
    }

    public function testWhatALinkDoesNotTakeIsRefused() :void
    {
        $empty = $this->files . '/empty.png' ;
        $heavy = $this->files . '/heavy.png' ;
        $text  = $this->files . '/fake.png' ;

        touch( $empty ) ;
        file_put_contents( $heavy , file_get_contents( $this->picture() ) . str_repeat( 'x' , 524288 ) ) ;
        file_put_contents( $text , 'not an image' ) ;

        $this->assertSame( 'empty'          , $this->refusal( fn() => $this->send( $empty ) ) ) ;
        $this->assertSame( 'tooLarge'       , $this->refusal( fn() => $this->send( $heavy ) ) ) ;
        $this->assertSame( 'typeNotAllowed' , $this->refusal( fn() => $this->send( $text ) ) , 'its content tells it, not its name' ) ;

        $this->yard->free = MediaDeposits::MIN_FREE_BYTES ;

        $this->assertSame( 'storageFull' , $this->refusal( fn() => $this->send() ) ) ;
        $this->assertSame( [ 0 , 0 ] , $this->taken() ) ;

        $this->yard->free = null ;

        $this->records->links[ '9001' ][ 'files' ] = 20 ;

        $this->assertSame( 'linkFull' , $this->refusal( fn() => $this->send() ) ) ;
        $this->assertSame( [] , $this->waiting->deposits ) ;
        $this->assertSame( [] , [ ...$this->yard->keys() ] ) ;
    }

    public function testACatalogueThatTakesNoFileAnyLongerReceivesNone() :void
    {
        $this->deposits = null ;
        $this->secure( new MediaSecurity( [ 'closed' ] ) ) ;

        $this->assertSame( 'archivedCatalogue' , $this->refusal( fn() => $this->send() ) ) ;
    }

    /**
     * @return array<string, array{string|null, string}>
     */
    public static function names() :array
    {
        return
        [
            'a name'                         => [ 'plan.png'                          , 'plan.png'                       ] ,
            'none'                           => [ null                                , 'file'                           ] ,
            'an empty one'                   => [ ' '                                 , 'file'                           ] ,
            'a path'                         => [ '../../etc/plan.png'                , 'plan.png'                       ] ,
            'a path of Windows'              => [ 'C:\\Users\\jane\\plan.png'          , 'plan.png'                       ] ,
            'a path that ends on nothing'    => [ 'plans/'                            , 'file'                           ] ,
            'a name turned round'            => [ "plan\u{202E}gpj.exe"               , 'plangpj.exe'                    ] ,
            'lines and controls'             => [ "pl\r\nan\0.png"                    , 'plan.png'                       ] ,
            'an accent'                      => [ 'été.png'                           , 'été.png'                        ] ,
            'an accent that starts the name' => [ 'plans/été.png'                     , 'été.png'                        ] ,
            'a broken accent'                => [ "\xE9t\xE9.png"                     , '?t?.png'                        ] ,
            'a long one keeps its end'       => [ str_repeat( 'é' , 300 ) . '.png'    , str_repeat( 'é' , 196 ) . '.png' ] ,
            'a long end is not one'          => [ 'a.' . str_repeat( 'b' , 300 )      , 'a.' . str_repeat( 'b' , 198 )   ] ,
        ] ;
    }

    #[DataProvider( 'names' )]
    public function testTheNameOfAFileIsCleaned( ?string $name , string $expected ) :void
    {
        $this->assertSame( $expected , $this->send( name : $name )->name ) ;
    }

    public function testADepositIsTakenByOneOnly() :void
    {
        $deposit = $this->send() ;

        $this->assertNotNull( $this->room()->claim( $deposit ) ) ;
        $this->assertNull( $this->room()->claim( $deposit ) , 'another one has it' ) ;
        $this->assertSame( [ 'pending' , 'examining' , '2027-01-12T08:00:00Z' ] , $this->told( 'status' , 'reason' , 'examined' ) ) ;

        $this->assertNotNull( $this->room()->release( $deposit ) ) ;
        $this->assertSame( [ null , null ] , $this->told( 'reason' , 'examined' ) , 'it waits as before' ) ;
        $this->assertNotNull( $this->room()->claim( $deposit ) ) ;

        $this->waiting->deposits[ (string) $deposit->_key ][ 'status' ] = 'held' ;

        $this->assertNull( $this->room()->claim( $this->room()->get( (string) $deposit->_key ) ?? $deposit ) , 'it no longer waits' ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, bool}>
     */
    public static function waits() :array
    {
        return
        [
            'never examined'                   => [ []                                                                           , true  ] ,
            'being examined'                   => [ [ 'examined' => '2027-01-12T07:50:00Z' , 'reason' => 'examining'         ] , false ] ,
            'an examination broken off'        => [ [ 'examined' => '2027-01-12T07:49:59Z' , 'reason' => 'examining'         ] , true  ] ,
            'the second one, broken off too'   => [ [ 'examined' => '2027-01-12T07:49:59Z' , 'reason' => 'examinationFailed' ] , true  ] ,
            'no room, less than an hour ago'   => [ [ 'examined' => '2027-01-12T07:00:00Z' , 'reason' => 'catalogueFull'     ] , false ] ,
            'no room, more than an hour ago'   => [ [ 'examined' => '2027-01-12T06:59:59Z' , 'reason' => 'catalogueFull'     ] , true  ] ,
            'already in its folder'            => [ [ 'status' => 'admitted'                                                 ] , false ] ,
            'held'                             => [ [ 'status' => 'held'                                                     ] , false ] ,
            'refused'                          => [ [ 'status' => 'refused'                                                  ] , false ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider( 'waits' )]
    public function testTheDepositsToExamine( array $fields , bool $due ) :void
    {
        $key = (string) $this->send()->_key ;

        $this->waiting->deposits[ $key ] = [ ...$this->waiting->deposits[ $key ] ?? [] , ...$fields ] ;

        $this->assertCount( $due ? 1 : 0 , $this->room()->due() ) ;
    }

    public function testTheOldestIsExaminedFirst() :void
    {
        $this->waiting->now = '2027-01-12T07:59:00.000Z' ;
        $this->send( $this->picture( 'red' ) , 'second.png' ) ;

        $this->waiting->now = '2027-01-12T07:58:00.000Z' ;
        $this->send( $this->picture( 'blue' ) , 'first.png' ) ;

        $this->assertSame( [ 'first.png' , 'second.png' ] , array_map( static fn( object $deposit ) :mixed => $deposit->name ?? null , $this->room()->due() ) ) ;
    }

    public function testADepositLeavesWithItsFileOnItsDay() :void
    {
        $deposit = $this->send() ;

        $this->now = '2027-02-11T07:59:59Z' ;

        $this->assertSame( [] , $this->room()->expired() ) ;

        $this->now = '2027-02-11T08:00:00Z' ;

        $this->assertCount( 1 , $this->room()->expired( 10 ) ) ;
        $this->assertSame( 1 , $this->room()->remove( [ (string) $deposit->_key ] ) ) ;
        $this->assertSame( [ [] , [] ] , [ $this->waiting->deposits , [ ...$this->yard->keys() ] ] ) ;
        $this->assertSame( 1 , $this->room()->remove( [ (string) $deposit->_key ] ) , 'what is gone already does not stop a purge' ) ;
    }

    public function testAFileWithoutARecordIsAStrayTheNextDay() :void
    {
        $kept  = (string) $this->send()->_key ;
        $stray = str_repeat( 'a' , 64 ) ;

        $this->yard->put( $stray , $this->picture( 'red' ) ) ;

        foreach ( [ $kept , $stray ] as $key )
        {
            touch( (string) $this->yard->path( $key ) , (int) strtotime( '2027-01-11T08:00:00Z' ) ) ;
        }

        clearstatcache() ;

        $this->assertSame( [] , $this->room()->strays() , 'it may be being received' ) ;

        $this->now = '2027-01-12T08:00:01Z' ;

        $this->assertSame( [ $stray ] , $this->room()->strays() ) ;
    }

    public function testAFileChangedIsNotTheOneReceived() :void
    {
        $deposit = $this->send() ;
        $path    = (string) $this->yard->path( (string) $deposit->_key ) ;

        chmod( $path , 0600 ) ;
        file_put_contents( $path , 'something else' ) ;

        $this->assertNull( $this->room()->fileOf( $deposit ) ) ;
        $this->assertTrue ( $this->room()->erase( $deposit ) ) ;
        $this->assertFalse( $this->room()->erase( $deposit ) ) ;
        $this->assertNull( $this->room()->fileOf( $deposit ) , 'nor is one that is gone' ) ;
    }

    public function testTheSettingsAreChecked() :void
    {
        $this->assertNull( $this->room()->get( '' ) ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $this->room( 0 ) ;
    }

    public function testAFolderTellsWhatIsNotInIt() :void
    {
        $this->send( name : 'waits.png' ) ;

        $this->waiting->deposits[ 'in' ]      = [ '_key' => 'in'      , 'isPartOf' => '200' , 'status' => 'admitted' , 'created' => '2027-01-10T08:00:00Z' ] ;
        $this->waiting->deposits[ 'refused' ] = [ '_key' => 'refused' , 'isPartOf' => '200' , 'status' => 'refused'  , 'created' => '2027-01-10T08:00:00Z' , 'name' => 'refused.png' ] ;
        $this->waiting->deposits[ 'held' ]    = [ '_key' => 'held'    , 'isPartOf' => '200' , 'status' => 'held'     , 'created' => '2027-01-11T08:00:00Z' , 'name' => 'held.png' ] ;
        $this->waiting->deposits[ 'under' ]   = [ '_key' => 'under'   , 'isPartOf' => '210' , 'status' => 'held'     , 'created' => '2027-01-11T08:00:00Z' ] ;

        $this->assertSame( [ 'refused.png' , 'held.png' , 'waits.png' ] , array_map( static fn( object $deposit ) :mixed => $deposit->name ?? null , $this->room()->ofFolder( '200' ) ) ) ;
    }

    public function testWhatWaitsIsCountedByFolderInOneReading() :void
    {
        $this->send( name : 'waits.png' ) ;

        foreach ( [ [ '200' , 'held' ] , [ '200' , 'refused' ] , [ '200' , 'admitted' ] , [ '210' , 'pending' ] , [ '220' , 'refused' ] , [ '230' , 'held' ] ] as $i => [ $folder , $status ] )
        {
            $this->waiting->deposits[ 'd' . $i ] = [ '_key' => 'd' . $i , 'isPartOf' => $folder , 'status' => $status ] ;
        }

        $this->waiting->lists = [] ;

        $this->assertSame( [ 200 => 2 , 210 => 1 ] , $this->room()->waiting( [ '200' , '210' , '220' , '999' ] ) , 'one refused, or let in, waits no more ; 230 was not asked' ) ;
        $this->assertCount( 1 , $this->waiting->lists ) ;

        $this->assertSame( [] , $this->room()->waiting( [] ) ) ;
        $this->assertCount( 1 , $this->waiting->lists , 'no folder asks nothing of the base' ) ;
    }

    public function testADepositHeldIsTakenByOneOnly() :void
    {
        $this->send() ;

        $key = (string) array_key_first( $this->waiting->deposits ) ;

        $this->waiting->deposits[ $key ] = [ ...$this->waiting->deposits[ $key ] , 'status' => 'held' , 'reason' => 'unexamined' , 'examined' => '2027-01-12T07:00:00Z' ] ;

        $held = $this->room()->get( $key ) ?? (object) [] ;

        $this->assertNull( $this->room()->claim( $held ) , 'it does not wait' ) ;
        $this->assertNotNull( $this->room()->claim( $held , status : 'held' ) ) ;
        $this->assertSame( [ 'pending' , 'examining' , '2027-01-12T08:00:00Z' ] , $this->told( 'status' , 'reason' , 'examined' ) , 'when all stops here, it is examined again' ) ;
        $this->assertNull( $this->room()->claim( $held , status : 'held' ) ) ;
    }

    public function testAFileIsNotRemovedWhileItIsExamined() :void
    {
        $deposit = $this->room()->claim( $this->send() ) ?? (object) [] ;

        $this->assertTrue( $this->room()->isExamined( $deposit ) ) ;
        $this->assertFalse( $this->room()->discard( $deposit ) ) ;
        $this->assertCount( 1 , $this->waiting->deposits ) ;

        $this->now = '2027-01-12T08:10:01Z' ;

        $this->assertFalse( $this->room()->isExamined( $deposit ) , 'the examination broke off' ) ;
        $this->assertTrue( $this->room()->discard( $deposit ) ) ;
        $this->assertSame( [ [] , [] ] , [ $this->waiting->deposits , [ ...$this->yard->keys() ] ] ) ;
        $this->assertSame( 1 , $this->taken()[ 0 ] , 'the link counts it still' ) ;
    }

    public function testAFileAnExaminationJustTookIsNotRemoved() :void
    {
        $seen = $this->send() ;

        $this->room()->claim( $seen ) ;

        $this->assertFalse( $this->room()->discard( $seen ) , 'read before it was taken' ) ;
        $this->assertCount( 1 , $this->waiting->deposits ) ;
    }

    public function testADepositIsToldOnce() :void
    {
        $this->send() ;

        $this->assertCount( 1 , $untold = $this->room()->untold() ) ;

        $this->room()->markNotified( ...$untold ) ;

        $this->assertSame( [ '2027-01-12T08:00:00Z' ] , $this->told( 'notified' ) ) ;
        $this->assertSame( [] , $this->room()->untold() ) ;
    }
}
