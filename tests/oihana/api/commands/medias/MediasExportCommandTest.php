<?php

namespace tests\oihana\api\commands\medias ;

use InvalidArgumentException ;

use oihana\api\commands\medias\MediasExportCommand ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaExporter ;
use oihana\api\medias\Storages ;
use oihana\files\storage\DiskStorage ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Symfony\Component\Console\Tester\CommandTester ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaExporterModel ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediasExportCommand} : the archive written, what stays out told, a refusal shown.
 *
 * @package tests\oihana\api\commands\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasExportCommand::class )]
final class MediasExportCommandTest extends TestCase
{
    private string $directory ;

    private MediaExporterModel $medias ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-export-command-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/files' , 0700 , true ) ;
        file_put_contents( $this->directory . '/source' , 'one' ) ;

        $this->medias = new MediaExporterModel( [ $this->media( '1' ) , $this->media( '2' , [ 'isPartOf' => '101' , 'ancestors' => [ '101' ] ] ) ] ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private function media( string $key , array $fields = [] ) :array
    {
        return [ '_key' => $key , 'catalogue' => 'posters' , 'name' => 'Media ' . $key , 'nature' => 'hosted' , 'storage' => 'disk' , 'ancestors' => [] , 'sha256' => hash( 'sha256' , 'one' ) , ...$fields ] ;
    }

    private function tester() :CommandTester
    {
        $storage = new DiskStorage( $this->directory . '/files' ) ;

        $storage->put( hash( 'sha256' , 'one' ) , $this->directory . '/source' ) ;

        $exporter = new MediaExporter
        (
            new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'text/plain' ] , 100 ) ] ) ,
            $this->medias ,
            new MediaExporterModel( [ [ '_key' => '101' , 'catalogue' => 'posters' , 'name' => 'Shows' , 'ancestors' => [] ] ] ) ,
            new Storages( [ 'disk' => $storage ] )
        ) ;

        return new CommandTester( new MediasExportCommand( 'command:medias:export' , ControllerContainer::create() , [ MediasExportCommand::EXPORTER => $exporter ] ) ) ;
    }

    private function file() :string
    {
        return $this->directory . '/posters.zip' ;
    }

    public function testTheArchiveIsWritten() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'catalogue' => 'posters' , 'file' => $this->file() ] ) ) ;
        $this->assertFileExists( $this->file() ) ;
        $this->assertStringContainsString( '2 media, 1 folders, 0 links to a resource, 1 files' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'stay out' , $tester->getDisplay() ) ;
    }

    public function testWhatStaysOutIsTold() :void
    {
        $this->medias->documents[] = $this->media( '3' , [ 'trashed' => '2027-01-01T00:00:00.000Z' ] ) ;
        $this->medias->documents[] = $this->media( '4' , [ 'closedIn' => '9' ] ) ;
        $this->medias->documents[] = $this->media( '5' , [ 'closedIn' => '9' ] ) ;
        $this->medias->documents[] = $this->media( '6' , [ 'nature' => 'remote' ] ) ;

        $tester = $this->tester() ;
        $tester->execute( [ 'catalogue' => 'posters' , 'file' => $this->file() ] ) ;

        $this->assertStringContainsString( '1 media in the trash stay out.'                , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '2 media of the closed folders stay out.'       , $tester->getDisplay() ) ;
        $this->assertStringContainsString( '1 media whose file is not kept here stay out.' , $tester->getDisplay() ) ;
        $this->assertStringNotContainsString( 'links are not carried' , $tester->getDisplay() ) ;
    }

    public function testAFolderIsWrittenAlone() :void
    {
        $tester = $this->tester() ;

        $this->assertSame( 0 , $tester->execute( [ 'catalogue' => 'posters' , 'file' => $this->file() , '--folder' => '101' ] ) ) ;
        $this->assertStringContainsString( '1 media, 1 folders' , $tester->getDisplay() ) ;
    }

    public function testARefusalIsShown() :void
    {
        file_put_contents( $this->file() , 'mine' ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'catalogue' => 'posters' , 'file' => $this->file() ] ) ) ;
        $this->assertStringContainsString( 'already there' , $tester->getDisplay() ) ;
        $this->assertStringEqualsFile( $this->file() , 'mine' ) ;

        $tester = $this->tester() ;

        $this->assertSame( 1 , $tester->execute( [ 'catalogue' => 'gone' , 'file' => $this->directory . '/gone.zip' ] ) ) ;
        $this->assertStringContainsString( '"gone" is not there' , $tester->getDisplay() ) ;
    }

    public function testTheExporterIsRequired() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediasExportCommand( 'command:medias:export' , ControllerContainer::create() ) ;
    }
}
