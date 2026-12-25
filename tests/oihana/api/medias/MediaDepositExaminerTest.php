<?php

namespace tests\oihana\api\medias ;

use RuntimeException ;
use ZipArchive ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\api\medias\exceptions\MediaScannerUnavailableException ;
use oihana\api\medias\MediaDepositExaminer ;
use oihana\api\medias\MediaDepositsRun ;
use oihana\api\medias\MediaScan ;
use oihana\api\medias\MediaSecurity ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaDepositExaminer} : what becomes of a file sent by a share link, whatever the examiner says.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaDepositExaminer::class )]
#[CoversClass( MediaDepositsRun::class )]
final class MediaDepositExaminerTest extends TestCase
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
     * Fields of the lines of the journal.
     *
     * @return list<array<mixed>>
     */
    private function journal( string ...$fields ) :array
    {
        return array_map
        (
            static fn( array $line ) :array => array_map( static fn( string $field ) :mixed => $line[ $field ] ?? null , array_values( $fields ) ) ,
            array_values( $this->lines->lines )
        ) ;
    }

    public function testACleanFileEntersItsFolder() :void
    {
        $file    = $this->picture() ;
        $deposit = $this->send( $file ) ;

        $this->assertSame( 'admitted' , self::statusOf( $this->examiner()->examine( $deposit ) ) ) ;

        $media = $this->library->records[ 0 ] ?? [] ;

        $this->assertSame
        (
            [ 'plan.png' , '200' , [ '200' ] , '73005' , null , 'jane.doe@example.org' , 'deposited' , 'posters' , 'image/png' , hash_file( 'sha256' , $file ) ] ,
            array_map( static fn( string $field ) :mixed => $media[ $field ] ?? null , [ 'name' , 'isPartOf' , 'ancestors' , 'owner' , 'author' , 'depositedBy' , 'provenance' , 'catalogue' , 'encodingFormat' , 'sha256' ] )
        ) ;
        $this->assertSame( [ 'admitted' , null , '1' ] , $this->told( 'status' , 'reason' , 'media' ) ) ;
        $this->assertSame( [] , [ ...$this->yard->keys() ] , 'the waiting room keeps no copy' ) ;
        $this->assertSame( [ [ 'depositAdmitted' , '9001' , '200' , '1' , (string) $deposit->_key , 'posters' ] ] , $this->journal( 'additionalType' , 'link' , 'folder' , 'media' , 'deposit' , 'catalogue' ) ) ;
        $this->assertNull( $this->examiner()->examine( $deposit ) , 'it is done once' ) ;
        $this->assertCount( 1 , $this->library->records ) ;
    }

    /**
     * A person publishes it, after having seen it.
     */
    public function testACatalogueThatPublishesAtOnceDoesNotPublishWhatALinkReceives() :void
    {
        $this->catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , public : true , maxPixels : 1000000 , security : new MediaSecurity( deposit : true ) , autoPublish : true ) ] ) ;

        $this->examiner()->examine( $this->send() ) ;

        $media = $this->library->records[ 0 ] ?? [] ;

        $this->assertSame( [ 'deposited' , null , null ] , [ $media[ 'provenance' ] ?? null , $media[ 'datePublished' ] ?? null , $media[ 'publishedBy' ] ?? null ] ) ;
    }

    public function testAClosedFolderClosesWhatEntersIt() :void
    {
        $this->tree->folders[] = [ '_key' => '220' , 'name' => 'Prices' , 'catalogue' => 'posters' , 'isPartOf' => '200' , 'ancestors' => [ '200' ] , 'closedIn' => '220' ] ;

        $this->enter( '73005' ) ;

        $this->door = $this->depositLink( key : '220' ) ;

        $this->examiner()->examine( $this->send() ) ;

        $this->assertSame( [ '220' , [ '200' , '220' ] ] , [ $this->library->records[ 0 ][ 'closedIn' ] ?? null , $this->library->records[ 0 ][ 'ancestors' ] ?? null ] ) ;
    }

    public function testAnInfectedFileNeverEnters() :void
    {
        $this->scanner->says = new MediaScan( 'infected' , 'Eicar-Test-Signature' ) ;

        $this->examiner()->examine( $this->send() ) ;

        $this->assertSame( [ 'refused' , 'infected' , 'Eicar-Test-Signature' , null ] , $this->told( 'status' , 'reason' , 'threat' , 'media' ) ) ;
        $this->assertSame( [] , $this->library->records ) ;
        $this->assertCount( 1 , [ ...$this->yard->keys() ] , 'it is kept closed until its day' ) ;
        $this->assertSame( [ [ 'depositRefused' , 'infected' , '200' , null ] ] , $this->journal( 'additionalType' , 'reason' , 'folder' , 'media' ) ) ;
    }

    public function testAnSvgThatCarriesCodeNeverEntersEvenCalledClean() :void
    {
        $this->catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/svg+xml' ] , 1048576 ) ] ) ;

        $file = $this->files . '/plan.svg' ;

        file_put_contents( $file , '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' ) ;

        $this->examiner()->examine( $this->send( $file , 'plan.svg' ) ) ;

        $this->assertSame( [ 'refused' , 'unsafeSvg' , null ] , $this->told( 'status' , 'reason' , 'media' ) ) ;
        $this->assertSame( [] , $this->library->records ) ;
        $this->assertSame( [ [ 'depositRefused' , 'unsafeSvg' ] ] , $this->journal( 'additionalType' , 'reason' ) ) ;
    }

    public function testAFileNothingLooksIntoIsHeld() :void
    {
        $this->scanner->says = new MediaScan( 'unexamined' , 'Heuristics.Encrypted.Zip' ) ;

        $this->examiner()->examine( $this->send() ) ;

        $this->assertSame( [ 'held' , 'unexamined' , 'Heuristics.Encrypted.Zip' ] , $this->told( 'status' , 'reason' , 'threat' ) ) ;
        $this->assertSame( [ [] , [] ] , [ $this->library->records , $this->lines->lines ] , 'someone decides' ) ;
        $this->assertSame( [] , $this->room()->due() ) ;
    }

    /**
     * @return array<string, array{string, string, int, list<string|null>}>
     */
    public static function archives() :array
    {
        $manifest = 'META-INF/manifest.xml' ;

        return
        [
            'a document with a password'  => [ $manifest  , '<manifest:manifest><manifest:encryption-data/></manifest:manifest>' , ZipArchive::CM_DEFLATE , [ 'held'     , 'unexamined' , 'Document.Encrypted' ] ] ,
            'an archive nothing unfolds'  => [ 'plan.txt' , str_repeat( 'plan ' , 100 )                                          , ZipArchive::CM_BZIP2   , [ 'held'     , 'unexamined' , 'Archive.Unread'     ] ] ,
            'a RAR in an archive'         => [ 'plan.txt' , "Rar!\x1A\x07\x01\x00"                                               , ZipArchive::CM_DEFLATE , [ 'held'     , 'unexamined' , 'Archive.Unread'     ] ] ,
        ] ;
    }

    /**
     * @param list<string|null> $told
     */
    #[DataProvider( 'archives' )]
    public function testWhatTheExaminerMayNotHaveReadIsHeldEvenCalledClean( string $name , string $content , int $method , array $told ) :void
    {
        if ( !ZipArchive::isCompressionMethodSupported( $method ) )
        {
            $this->markTestSkipped( 'PHP writes no such archive here.' ) ;
        }

        $file = $this->files . '/sent.zip' ;
        $zip  = new ZipArchive() ;

        $zip->open( $file , ZipArchive::CREATE ) ;
        $zip->addFromString( $name , $content ) ;
        $zip->setCompressionName( $name , $method ) ;
        $zip->close() ;

        $deposit = $this->send() ;
        $path    = (string) $this->yard->path( (string) $deposit->_key ) ;

        // The catalogue of the tests takes images only : the file of the deposit becomes the document.

        chmod( $path , 0600 ) ;
        copy( $file , $path ) ;

        $this->waiting->deposits[ (string) $deposit->_key ][ 'sha256' ] = hash_file( 'sha256' , $file ) ;

        $this->examiner()->examine( $deposit ) ;

        $this->assertSame( $told , $this->told( 'status' , 'reason' , 'threat' ) ) ;
        $this->assertSame( [] , $this->library->records , 'someone decides' ) ;
    }

    public function testAnExaminerThatDoesNotAnswerLeavesTheFileWaiting() :void
    {
        $this->scanner->works = false ;

        $deposit = $this->send() ;

        try
        {
            $this->examiner()->examine( $deposit ) ;
            $this->fail( 'The examiner is stopped.' ) ;
        }
        catch ( MediaScannerUnavailableException )
        {
            $this->assertSame( [ 'pending' , null , null ] , $this->told( 'status' , 'reason' , 'examined' ) , 'nothing is counted against the file' ) ;
        }

        $this->scanner->works = true ;

        $this->assertSame( 'admitted' , self::statusOf( $this->examiner()->examine( $deposit ) ) ) ;
    }

    public function testAFileTheExaminerFailsOnIsExaminedTwiceThenHeld() :void
    {
        $this->scanner->error = new MediaScannerUnavailableException( 'The answer stops in the middle.' ) ;

        $this->send() ;

        $this->assertSame( [ 'pending' => 1 ] , $this->examiner()->run()->counts ) ;
        $this->assertSame( [] , $this->examiner()->run()->counts , 'not at once' ) ;

        $this->now = '2027-01-12T08:10:01Z' ;

        $this->assertSame( [ 'held' => 1 ] , $this->examiner()->run()->counts ) ;
        $this->assertCount( 2 , $this->scanner->files ) ;
        $this->assertSame( [ 'held' , 'unexamined' , null ] , $this->told( 'status' , 'reason' , 'threat' ) ) ;
    }

    public function testAnExaminationThatStopsPhpIsNotMadeForEver() :void
    {
        $deposit = $this->send() ;

        // PHP stops twice in the middle : only what was written before is left.

        foreach ( [ 'examining' , 'examinationFailed' ] as $reason )
        {
            $this->room()->claim( $this->room()->get( (string) $deposit->_key ) ?? $deposit , $reason ) ;

            $this->now = $reason === 'examining' ? '2027-01-12T08:11:00Z' : '2027-01-12T08:22:00Z' ;
        }

        $this->examiner()->run() ;

        $this->assertSame( [ 'held' , 'unexamined' ] , $this->told( 'status' , 'reason' ) ) ;
        $this->assertSame( [] , $this->scanner->files , 'there is no third examination' ) ;
    }

    public function testAFileChangedWhileItIsExaminedDoesNotEnter() :void
    {
        $this->scanner->during = static function( string $file ) :void
        {
            chmod( $file , 0600 ) ;
            file_put_contents( $file , 'something else' ) ;
        } ;

        $this->examiner()->examine( $this->send() ) ;

        $this->assertSame( [ 'refused' , 'fileLost' ] , $this->told( 'status' , 'reason' ) ) ;
        $this->assertSame( [] , $this->library->records ) ;
    }

    public function testAFileThatIsGoneIsRefused() :void
    {
        $deposit = $this->send() ;

        $this->room()->erase( $deposit ) ;
        $this->examiner()->examine( $deposit ) ;

        $this->assertSame( [ 'refused' , 'fileLost' ] , $this->told( 'status' , 'reason' ) ) ;
        $this->assertSame( [] , $this->scanner->files ) ;
    }

    public function testAFolderThatIsGoneIsWaitedFor() :void
    {
        $this->send() ;

        $folders = $this->tree->folders ;

        $this->tree->folders = [] ;
        $this->examiner()->run() ;

        $this->assertSame( [ 'pending' , 'folderGone' ] , $this->told( 'status' , 'reason' ) ) ;

        $this->tree->folders = $folders ;
        $this->assertSame( [] , $this->examiner()->run()->counts , 'once an hour' ) ;

        $this->now = '2027-01-12T09:00:01Z' ;

        $this->assertSame( [ 'admitted' => 1 ] , $this->examiner()->run()->counts ) ;
    }

    public function testAFolderMovedToAnotherCatalogueIsNotTheOneOfTheLink() :void
    {
        $deposit = $this->send() ;

        $this->tree->folders[ 0 ][ 'catalogue' ] = 'invoices' ;
        $this->examiner()->examine( $deposit ) ;

        $this->assertSame( [ 'pending' , 'folderGone' ] , $this->told( 'status' , 'reason' ) ) ;
    }

    public function testACatalogueArchivedIsWaitedForAndOneThatChangedItsMindRefuses() :void
    {
        $deposit = $this->send() ;
        $heavy   = $this->send( $this->picture( 'red' , 2000 ) ) ;
        $open    = $this->catalogues ;

        $this->secure( new MediaSecurity( [ 'closed' ] , deposit : true ) , active : false ) ;
        $this->examiner()->examine( $deposit ) ;

        $this->assertSame( [ 'pending' , 'archivedCatalogue' ] , $this->told( 'status' , 'reason' ) ) ;

        $this->catalogues = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'application/pdf' ] , 1048576 ) ] ) ;
        $this->examiner()->examine( $heavy ) ;

        $this->assertSame( [ 'refused' , 'typeNotAllowed' ] , array_map( fn( string $field ) :mixed => $this->waiting->deposits[ (string) $heavy->_key ][ $field ] ?? null , [ 'status' , 'reason' ] ) ) ;
        $this->assertSame( [ [ 'depositRefused' , 'typeNotAllowed' ] ] , $this->journal( 'additionalType' , 'reason' ) ) ;

        $this->catalogues = $open ;
    }

    public function testACleanFileThatCannotBeStoredWaits() :void
    {
        $this->library->fails = true ;

        $this->examiner()->examine( $this->send() ) ;

        $this->assertSame( [ 'pending' , 'notStored' ] , $this->told( 'status' , 'reason' ) ) ;
        $this->assertCount( 1 , [ ...$this->yard->keys() ] ) ;
    }

    public function testARemovedLinkLetsWhatItReceivedGoOn() :void
    {
        $deposit = $this->send() ;

        $this->links->remove( [ '9001' ] ) ;

        $this->assertSame( 'admitted' , self::statusOf( $this->examiner()->examine( $deposit ) ) ) ;
        $this->assertSame( [ [ 'depositAdmitted' , '9001' ] ] , $this->journal( 'additionalType' , 'link' ) ) ;
    }

    public function testARunStopsWithTheExaminerAndTellsWhenItLasts() :void
    {
        $this->scanner->works = false ;

        $this->send() ;
        $this->send( $this->picture( 'red' ) ) ;

        $this->now = '2027-01-12T08:30:00Z' ;

        $run = $this->examiner()->run() ;

        $this->assertSame( [ [] , [] , 'The examiner is stopped.' , false ] , [ $run->counts , $run->failures , $run->stopped , $run->late ] ) ;

        $this->now = '2027-01-12T08:30:01Z' ;

        $this->assertTrue( $this->examiner()->run()->late ) ;
    }

    public function testAnExaminationThatBreaksDoesNotStopTheOthers() :void
    {
        $this->send() ;
        $this->send( $this->picture( 'red' ) ) ;

        $this->scanner->during = function() :void
        {
            $this->scanner->during = null ;

            throw new RuntimeException( 'Something broke.' ) ;
        } ;

        $run = $this->examiner()->run() ;

        $this->assertSame( [ 'admitted' => 1 ] , $run->counts ) ;
        $this->assertCount( 1 , $run->failures ) ;
        $this->assertStringContainsString( 'Something broke.' , $run->failures[ 0 ] ?? '' ) ;
    }

    public function testARunEndsWithItsTime() :void
    {
        $this->send() ;

        $this->assertSame( [] , $this->examiner()->run( 0 )->counts ) ;
        $this->assertSame( [ 'admitted' => 1 ] , $this->examiner()->run()->counts ) ;
    }

    /**
     * A file the examiner could not look into.
     */
    private function held() :object
    {
        $this->scanner->says = new MediaScan( 'unexamined' , 'Heuristics.Encrypted.Zip' ) ;

        $deposit = $this->examiner()->examine( $this->send() ) ?? (object) [] ;

        $this->assertSame( [ 'held' ] , $this->told( 'status' ) ) ;

        return $deposit ;
    }

    public function testSomeoneLetsInAFileHeld() :void
    {
        $held = $this->held() ;

        $this->assertSame( 'admitted' , self::statusOf( $this->examiner()->accept( $held , '73006' ) ) ) ;
        $this->assertSame( [ 'admitted' , null , '1' ] , $this->told( 'status' , 'reason' , 'media' ) ) ;
        $this->assertSame( [ '73005' , 'jane.doe@example.org' ] , [ $this->library->records[ 0 ][ 'owner' ] ?? null , $this->library->records[ 0 ][ 'depositedBy' ] ?? null ] , 'it is still the one of who made the link' ) ;
        $this->assertSame( [] , [ ...$this->yard->keys() ] ) ;
        $this->assertSame( [ [ 'depositAdmitted' , '73006' , '9001' , '200' , '1' ] ] , $this->journal( 'additionalType' , 'user' , 'link' , 'folder' , 'media' ) ) ;

        $this->assertNull( $this->examiner()->accept( $held , '73005' ) , 'another one, at the same instant' ) ;
        $this->assertCount( 1 , $this->library->records ) ;
    }

    public function testOnlyAFileHeldIsLetIn() :void
    {
        $this->scanner->says = new MediaScan( 'infected' , 'Eicar-Test-Signature' ) ;

        $refused = $this->examiner()->examine( $this->send() ) ?? (object) [] ;

        $this->assertNull( $this->examiner()->accept( $refused , '73006' ) ) ;
        $this->assertSame( [ [] , [ 'refused' ] ] , [ $this->library->records , $this->told( 'status' ) ] ) ;
    }

    public function testAFileThatCannotEnterIsStillHeld() :void
    {
        $held = $this->held() ;

        $this->tree->folders = [] ;

        try
        {
            $this->examiner()->accept( $held , '73006' ) ;
            $this->fail( 'Its folder is gone.' ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( 'folderGone' , $rejection->reason ) ;
        }

        $this->assertSame( [ 'held' , 'unexamined' , 'Heuristics.Encrypted.Zip' ] , $this->told( 'status' , 'reason' , 'threat' ) ) ;
        $this->assertSame( [ [] , [] ] , [ $this->library->records , $this->lines->lines ] ) ;
        $this->assertCount( 1 , [ ...$this->yard->keys() ] ) ;
    }

    public function testAFileHeldThenLostIsRefused() :void
    {
        $held = $this->held() ;

        foreach ( [ ...$this->yard->keys() ] as $key )
        {
            $this->yard->delete( $key ) ;
        }

        $this->assertSame( 'refused' , self::statusOf( $this->examiner()->accept( $held , '73006' ) ) ) ;
        $this->assertSame( [ 'fileLost' ] , $this->told( 'reason' ) ) ;
    }

    public function testSomeoneRemovesAFile() :void
    {
        $this->assertTrue( $this->examiner()->reject( $this->held() , '73006' ) ) ;
        $this->assertSame( [ [] , [] ] , [ $this->waiting->deposits , [ ...$this->yard->keys() ] ] ) ;
        $this->assertSame( [ [ 'depositRefused' , 'removed' , '73006' , '200' ] ] , $this->journal( 'additionalType' , 'reason' , 'user' , 'folder' ) ) ;
    }

    public function testAFileRefusedThenRemovedHasOneLine() :void
    {
        $this->scanner->says = new MediaScan( 'infected' , 'Eicar-Test-Signature' ) ;

        $this->assertTrue( $this->examiner()->reject( $this->examiner()->examine( $this->send() ) ?? (object) [] , '73006' ) ) ;
        $this->assertSame( [ [ 'depositRefused' , 'infected' , null ] ] , $this->journal( 'additionalType' , 'reason' , 'user' ) ) ;
        $this->assertSame( [] , $this->waiting->deposits ) ;
    }

    public function testAFileUnderExaminationIsNotRemoved() :void
    {
        $sent    = $this->send() ;
        $removed = null ;

        $this->scanner->during = function() use ( $sent , &$removed ) :void
        {
            $removed = $this->examiner()->reject( $this->room()->get( (string) $sent->_key ) ?? $sent , '73006' ) ;
        } ;

        $this->examiner()->examine( $sent ) ;

        $this->assertFalse( $removed ) ;
        $this->assertSame( [ [ 'depositAdmitted' ] ] , $this->journal( 'additionalType' ) ) ;
    }
}
