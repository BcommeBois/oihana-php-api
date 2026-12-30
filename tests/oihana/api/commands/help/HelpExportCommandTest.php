<?php

namespace tests\oihana\api\commands\help ;

use InvalidArgumentException ;

use oihana\api\commands\help\HelpExportCommand ;
use oihana\api\help\HelpExporter ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\help\HelpModel ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;

use function oihana\files\deleteDirectory ;

/**
 * The command that writes the help guides : what it writes, what it tells, how it ends.
 *
 * @package tests\oihana\api\commands\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpExportCommand::class )]
final class HelpExportCommandTest extends TestCase
{
    private string $directory ;

    private HelpExporter $exporter ;

    private HelpModel $guides ;

    private CommandTester $tester ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/help-export-command-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory , 0700 ) ;

        $online = [ 'about' => 'selling' , 'position' => 1 , 'status' => HelpGuideStatus::PUBLISHED , 'text' => [ 'fr' => 'Ouvrez' ] ] ;

        $this->guides = new HelpModel( [ 'basket' => [ '_key' => 'basket' , ...$online ] , 'quotes' => [ '_key' => 'quotes' , ...$online ] ] ) ;

        $this->exporter = new HelpExporter( $this->guides , new HelpModel( [ 'selling' => [ '_key' => 'selling' , 'name' => 'sales' ] ] ) ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Runs a new command : one keeps its first output.
     *
     * @param array<string, mixed> $options
     */
    private function export( array $options = [] ) :int
    {
        $this->tester = new CommandTester( new HelpExportCommand( 'command:help:export' , ControllerContainer::create() , [ HelpExportCommand::EXPORTER => $this->exporter ] ) ) ;

        return $this->tester->execute( [ 'folder' => $this->directory . '/help' , ...$options ] ) ;
    }

    public function testTheGuidesAreWritten() :void
    {
        $this->assertSame( 0 , $this->export() ) ;
        $this->assertFileExists( $this->directory . '/help/quotes/fr.md' ) ;
        $this->assertStringContainsString( '2 guide(s), 0 image(s).' , $this->tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'stays behind' , $this->tester->getDisplay() ) ;
    }

    public function testSomeGuidesAreWrittenAlone() :void
    {
        $this->assertSame( 0 , $this->export( [ '--guide' => [ 'quotes' ] ] ) ) ;
        $this->assertDirectoryDoesNotExist( $this->directory . '/help/basket' ) ;
        $this->assertStringContainsString( '1 guide(s)' , $this->tester->getDisplay() ) ;
    }

    public function testADraftThatStaysBehindIsTold() :void
    {
        $this->guides->rows[ 'basket' ][ 'draft' ] = [ 'text' => [ 'fr' => 'Corrigé' ] ] ;

        $this->assertSame( 0 , $this->export() ) ;
        $this->assertMatchesRegularExpression( '/stays behind :[\s!]+basket/' , $this->tester->getDisplay() ) ;
    }

    public function testAGuideLeftOutEndsInErrorAndTheOthersAreWritten() :void
    {
        $this->guides->rows[ 'basket' ][ 'text' ] = [ 'fr' => '![Le panier](/medias/100042)' ] ;

        $this->assertSame( 1 , $this->export() ) ;
        $this->assertStringContainsString( 'basket : The image /medias/100042 is gone.' , $this->tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 guide(s)' , $this->tester->getDisplay() ) ;
        $this->assertFileExists( $this->directory . '/help/quotes/fr.md' ) ;
    }

    public function testARefusalIsShown() :void
    {
        $this->assertSame( 1 , $this->export( [ '--guide' => [ 'gone' ] ] ) ) ;
        $this->assertStringContainsString( 'There is no guide "gone".' , $this->tester->getDisplay() ) ;

        $this->guides->rows = [] ;

        $this->assertSame( 1 , $this->export() ) ;
        $this->assertStringContainsString( 'There is no guide to write.' , $this->tester->getDisplay() ) ;
        $this->assertDirectoryDoesNotExist( $this->directory . '/help' ) ;
    }

    public function testTheExporterIsRequired() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new HelpExportCommand( 'command:help:export' , ControllerContainer::create() ) ;
    }
}
