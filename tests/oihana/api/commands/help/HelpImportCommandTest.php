<?php

namespace tests\oihana\api\commands\help ;

use InvalidArgumentException ;
use RuntimeException ;

use oihana\api\commands\help\HelpImportCommand ;
use oihana\api\help\HelpFolder ;
use oihana\api\help\HelpFolderGuide ;
use oihana\api\help\HelpImporter ;
use oihana\api\help\HelpInput ;
use oihana\api\help\HelpRegister ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\help\HelpModel ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;

use function oihana\files\deleteDirectory ;

/**
 * The command that brings the help guides in : what it writes, what it tells, how it ends, the trace it leaves.
 *
 * @package tests\oihana\api\commands\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpImportCommand::class )]
final class HelpImportCommandTest extends TestCase
{
    private string $directory ;

    private HelpModel $guides ;

    private CommandTester $tester ;

    /**
     * What the audit holds, and how many guides were there when each trace was opened.
     *
     * @var list<array<string, mixed>>
     */
    private array $traces = [] ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/help-import-command-' . bin2hex( random_bytes( 6 ) ) ;
        $this->guides    = new HelpModel() ;

        mkdir( $this->directory , 0700 ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Returns an audit that keeps its traces in {@see self::$traces}.
     */
    private function audit() :Documents
    {
        $audit = $this->createStub( Documents::class ) ;

        $audit->method( 'insert' )->willReturnCallback( function( array $init ) :object
        {
            $this->traces[] = [ ...$init[ Arango::DOC ] , 'guides' => count( $this->guides->rows ) ] ;

            return (object) [ '_key' => (string) count( $this->traces ) ] ;
        }) ;

        $audit->method( 'update' )->willReturnCallback( function( array $init ) :object
        {
            $row = (int) $init[ Arango::VALUE ] - 1 ;

            $this->traces[ $row ] = [ ...$this->traces[ $row ] , ...$init[ Arango::DOC ] ] ;

            return (object) $this->traces[ $row ] ;
        }) ;

        return $audit ;
    }

    /**
     * Writes a guide in the folder.
     *
     * @param array<string, mixed> $fields
     */
    private function put( string $name , array $fields = [] ) :void
    {
        new HelpFolder( $this->directory . '/help' )->write( new HelpFolderGuide( $name , [ 'about' => 'selling' , 'text' => [ 'fr' => 'Ouvrez' ] , ...$fields ] ) ) ;
    }

    /**
     * Runs a new command : one keeps its first output.
     *
     * @param array<string, mixed> $options
     */
    private function import( array $options = [] ) :int
    {
        $subjects = new HelpModel( [ 'k1' => [ '_key' => 'k1' , 'name' => 'selling' ] ] ) ;
        $register = new HelpRegister( $this->guides , new HelpModel() , $subjects , [ 'fr' , 'en' ] ) ;
        $importer = new HelpImporter( $this->guides , $subjects , $register , new HelpInput( [ 'fr' , 'en' ] ) ) ;

        $this->tester = new CommandTester( new HelpImportCommand( 'command:help:import' , ControllerContainer::create() ,
        [
            HelpImportCommand::AUDIT_LOGS_MODEL => $this->audit() ,
            HelpImportCommand::IMPORTER         => $importer ,
            HelpImportCommand::PURGE_AFTER      => 10 ,
        ])) ;

        return $this->tester->execute( [ 'folder' => $this->directory . '/help' , ...$options ] ) ;
    }

    public function testWithoutYesNothingIsWrittenAndNoTraceIsLeft() :void
    {
        $this->put( 'basket' ) ;

        $this->assertSame( 0 , $this->import() ) ;
        $this->assertSame( [] , $this->guides->rows ) ;
        $this->assertSame( [] , $this->traces ) ;
        $this->assertStringContainsString( ' basket : would enter as a draft (fr, 0 image(s))' , $this->tester->getDisplay() ) ;
        $this->assertStringContainsString( 'Nothing is written.' , $this->tester->getDisplay() ) ;
    }

    public function testWithYesTheGuidesEnterAndOneTraceIsLeft() :void
    {
        $this->put( 'basket' ) ;
        $this->put( 'charts' , [ 'about' => 'charts' ] ) ;

        $this->assertSame( 1 , $this->import( [ '--yes' => true ] ) ) ; // one is refused
        $this->assertSame( [ 'basket' ] , array_keys( $this->guides->rows ) ) ;
        $this->assertStringContainsString( ' basket : entered as a draft' , $this->tester->getDisplay() ) ;
        $this->assertStringContainsString( ' charts : refused : The subject "charts" is not here.' , $this->tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'Nothing is written.' , $this->tester->getDisplay() ) ;

        $this->assertCount( 1 , $this->traces ) ;

        $trace = $this->traces[ 0 ] ;

        $this->assertSame( [ 'help.import' , 'help' , null , 'CLI' , 'success' ] , [ $trace[ 'event' ] , $trace[ 'resource' ] , $trace[ 'resourceId' ] , $trace[ 'method' ] , $trace[ 'outcome' ] ] ) ;
        $this->assertSame( 0 , $trace[ 'guides' ] ) ; // it was opened first
        $this->assertArrayHasKey( 'purgeAt' , $trace ) ;
        $this->assertEquals( (object) [ 'folder' => 'help' , 'replace' => false , 'created' => [ 'basket' ] , 'refused' => [ 'charts' ] ] , $trace[ 'result' ] ) ;
    }

    public function testAGuideAlreadyHereIsLeftAsItIsWithoutAnError() :void
    {
        $this->put( 'basket' ) ;
        $this->import( [ '--yes' => true ] ) ;

        $this->assertSame( 0 , $this->import( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( ' basket : already here, left as it is' , $this->tester->getDisplay() ) ;

        $this->assertSame( 0 , $this->import( [ '--yes' => true , '--replace' => true ] ) ) ;
        $this->assertStringContainsString( ' basket : being corrected here, left as it is' , $this->tester->getDisplay() ) ;
    }

    public function testWhatAReplacementLeavesIsTold() :void
    {
        $this->guides->rows[ 'basket' ] = [ '_key' => 'basket' , 'about' => 'k1' , 'color' => '#EF4444' , 'places' => [] , 'status' => HelpGuideStatus::PUBLISHED ] ;

        $this->put( 'basket' , [ 'color' => '#22C55E' ] ) ;

        $this->assertSame( 0 , $this->import( [ '--yes' => true , '--replace' => true ] ) ) ;
        $this->assertStringContainsString( ' basket : received a new draft (fr, 0 image(s)) — not as in the folder, and left as it is : color' , $this->tester->getDisplay() ) ;
        $this->assertSame( [ 'fr' => 'Ouvrez' ] , $this->guides->rows[ 'basket' ][ 'draft' ][ 'text' ] ) ;
    }

    public function testAnImportCutOnTheWayLeavesItsTrace() :void
    {
        $this->put( 'basket' ) ;

        $this->guides->before = static fn() => throw new RuntimeException( 'The base is gone.' ) ;

        try
        {
            $this->import( [ '--yes' => true ] ) ;
            $this->fail() ;
        }
        catch( RuntimeException $exception )
        {
            $this->assertSame( 'The base is gone.' , $exception->getMessage() ) ;
        }

        $this->assertSame( [ 'failure' , 'The base is gone.' ] , [ $this->traces[ 0 ][ 'outcome' ] , $this->traces[ 0 ][ 'errorMessage' ] ] ) ;
    }

    public function testAFolderThatCannotBeUsedLeavesNoTrace() :void
    {
        $this->assertSame( 1 , $this->import( [ '--yes' => true ] ) ) ;

        mkdir( $this->directory . '/help' ) ;

        $this->assertSame( 1 , $this->import( [ '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'holds no guide' , $this->tester->getDisplay() ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testTheImporterIsRequired() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new HelpImportCommand( 'command:help:import' , ControllerContainer::create() ) ;
    }
}
