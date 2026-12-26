<?php

namespace tests\oihana\api\commands\medias ;

use InvalidArgumentException ;

use oihana\api\commands\medias\MediasImportCommand ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaImporter ;
use oihana\api\medias\MediaRecorder ;
use oihana\api\medias\MediaSubtitler ;
use oihana\api\medias\Storages ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\files\storage\DiskStorage ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Output\OutputInterface ;
use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaArchiveFixtureTrait ;
use tests\oihana\api\medias\MediaFoldersModel ;
use tests\oihana\api\medias\MediaRecordsModel ;

use xyz\oihana\schema\enumerations\AuditActionType ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediasImportCommand} : a run that tells, a run that writes, its trace, the refusals named.
 *
 * @package tests\oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasImportCommand::class )]
final class MediasImportCommandTest extends TestCase
{
    use MediaArchiveFixtureTrait ;

    private string $directory ;

    private MediaRecordsModel $medias ;

    /**
     * What the audit was given.
     *
     * @var list<mixed>
     */
    private array $traces = [] ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-import-command-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/files' , 0700 , true ) ;

        $this->medias = new MediaRecordsModel() ;
        $this->traces = [] ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    private function tester() :CommandTester
    {
        $catalogues = new Catalogues
        ([
            new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 100 , public : true ) ,
            new Catalogue( 'notes'   , 'Notes'   , [ 'text/plain' ] , 100 ) ,
        ]) ;

        $storages = new Storages( [ 'disk' => new DiskStorage( $this->directory . '/files' ) ] ) ;
        $audit    = $this->createStub( Documents::class ) ;

        $audit->method( 'insert' )->willReturnCallback( function( array $init ) :object
        {
            $this->traces[] = $init[ Arango::DOC ] ;
            return (object) [] ;
        }) ;

        return new CommandTester
        (
            new MediasImportCommand
            (
                'command:medias:import' ,
                ControllerContainer::create() ,
                [
                    MediasImportCommand::AUDIT_LOGS_MODEL => $audit ,
                    MediasImportCommand::IMPORTER         => new MediaImporter
                    (
                        $catalogues ,
                        $this->medias ,
                        new MediaFolders( new MediaFoldersModel() , $this->medias ) ,
                        $storages ,
                        new MediaRecorder( $catalogues , $storages , $this->medias ) ,
                        new MediaSubtitler( $storages )
                    ) ,
                ]
            )
        ) ;
    }

    /**
     * An archive of two notes : one published, in a folder, one used by a show.
     */
    private function file() :string
    {
        return self::archive
        (
            $this->directory . '/posters.zip' ,
            [
                'medias' =>
                [
                    self::told( 'one' , 'One' , [ 'folder' => [ 'Shows' ] , 'published' => true ] ) ,
                    self::told( 'two' , 'Two <info>' , [ 'usages' => [ [ 'resource' => 'shows' , 'property' => 'image' , 'identifier' => 505 ] ] ] ) ,
                ] ,
            ] ,
            [ 'one' , 'two' ]
        ) ;
    }

    public function testARunThatTellsWritesNothing() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'file' => $this->file() ] ) ) ;
        $this->assertStringContainsString( 'Catalogue "posters" : 2 media would enter, 1 of them public.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 folders and 0 links to a resource would be made.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'Nothing is written.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'Two <info> — The type of resource "shows" holds no media here.' , $tester->getDisplay() ) ;
        $this->assertSame( [ [] , [] ] , [ $this->medias->records , $this->traces ] ) ;
    }

    public function testARunThatWritesLeavesOneTrace() :void
    {
        $tester = $this->tester() ;
        $file   = $this->file() ;

        $this->assertSame( 0 , $tester->execute( [ 'file' => $file , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '2 media entered, 1 of them public.' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'Nothing is written.' , $tester->getDisplay() ) ;
        $this->assertCount( 2 , $this->medias->records ) ;
        $this->assertCount( 1 , $this->traces ) ;

        $trace = (array) $this->traces[ 0 ] ;

        $this->assertSame( [ 'medias.import' , AuditActionType::CREATE , 'posters' ] , [ $trace[ 'event' ] , $trace[ 'additionalType' ] , $trace[ 'resourceId' ] ] ) ;
        $this->assertSame
        (
            [ 'file' => 'posters.zip' , 'medias' => 2 , 'present' => 0 , 'published' => 1 , 'folders' => 1 , 'links' => 0 , 'refused' => 0 , 'kept' => 0 , 'lost' => 0 , 'unlinked' => 1 ] ,
            (array) $trace[ 'result' ]
        ) ;

        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'file' => $file , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( '2 media are already there' , $tester->getDisplay() ) ;
        $this->assertCount( 1 , $this->traces , 'nothing was written' ) ;
    }

    public function testAnotherCatalogueIsNamed() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'file' => $this->file() , '--to' => 'notes' , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'Catalogue "notes" : 2 media entered, 0 of them public.' , $tester->getDisplay() ) ;
        $this->assertSame( [ 'notes' , 'notes' ] , array_column( $this->medias->records , 'catalogue' ) ) ;
    }

    public function testTheMediaRefusedAreNamedAndTheRunFails() :void
    {
        $contents = [ 'one' ] ;
        $medias   = [ self::told( 'one' , 'One' ) ] ;

        for ( $i = 0 ; $i <= MediasImportCommand::LINES ; $i++ )
        {
            $contents[] = $content = sprintf( '%03d' , $i ) . str_repeat( 'a' , 100 ) ;
            $medias[]   = self::told( $content , sprintf( 'Heavy %03d' , $i ) ) ;
        }

        $file   = self::archive( $this->directory . '/posters.zip' , [ 'medias' => $medias ] , $contents ) ;
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'file' => $file ] ) , 'a run that tells did what it was asked' ) ;
        $this->assertStringContainsString( '21 media would be refused.' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( 'Heavy 019 — ' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'Heavy 020' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '… and 1 more' , $tester->getDisplay() ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'file' => $file , '--yes' => true ] , [ 'verbosity' => OutputInterface::VERBOSITY_VERBOSE ] ) ) ;
        $this->assertStringContainsString( 'Heavy 020 — ' , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '21 media were refused.' , $tester->getDisplay() ) ;
        $this->assertCount( 1 , $this->medias->records , 'the others entered' ) ;
    }

    public function testAnArchiveOrACatalogueThatCannotBeUsedIsShown() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'file' => $this->directory . '/gone.zip' , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'gone.zip' , $tester->getDisplay() ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'file' => $this->file() , '--to' => 'gone' , '--yes' => true ] ) ) ;
        $this->assertStringContainsString( 'No catalogue is declared under the key "gone"' , $tester->getDisplay() ) ;
        $this->assertSame( [] , $this->traces ) ;
    }

    public function testTheImporterIsRequired() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasImportCommand( 'command:medias:import' , ControllerContainer::create() ) ;
    }
}
