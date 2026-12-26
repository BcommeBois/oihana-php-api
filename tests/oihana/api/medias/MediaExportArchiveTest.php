<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaExportArchive ;
use oihana\api\medias\MediaExportEntry ;
use oihana\files\exceptions\FileException ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * Tests of {@see MediaExportArchive} : the description read and checked at once, the files read one at a time and held to
 * their hash.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaExportArchive::class )]
final class MediaExportArchiveTest extends TestCase
{
    use MediaArchiveFixtureTrait ;

    private string $directory ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-archive-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory , 0700 ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    private function file() :string
    {
        return $this->directory . '/posters.zip' ;
    }

    private function refusal( string $file ) :string
    {
        try
        {
            MediaExportArchive::open( $file ) ;
        }
        catch ( FileException $exception )
        {
            return $exception->getMessage() ;
        }

        $this->fail( 'The archive should be refused.' ) ;
    }

    public function testTheDescriptionIsRead() :void
    {
        $archive = MediaExportArchive::open( self::archive( $this->file() ,
        [
            'folders' => [ [ 'path' => [ 'Shows' ] ] , [ 'path' => [ 'Shows' , 'Summer' ] , 'description' => 'Outside' , 'color' => '#1565C0' ] ] ,
            'medias'  => [ self::told( 'one' , 'One' ) , self::told( 'two' , 'Two' ) ] ,
        ] ,
        [ 'one' , 'two' ] ) ) ;

        $this->assertSame( 'posters' , $archive->catalogue ) ;
        $this->assertSame
        (
            [
                [ 'path' => [ 'Shows' ]            , 'description' => null      , 'color' => null      ] ,
                [ 'path' => [ 'Shows' , 'Summer' ] , 'description' => 'Outside' , 'color' => '#1565C0' ] ,
            ] ,
            $archive->folders
        ) ;
        $this->assertSame( [ 'One' , 'Two' ] , array_map( static fn( MediaExportEntry $entry ) :string => $entry->label() , $archive->entries ) ) ;
    }

    public function testAFileIsWrittenAsItWas() :void
    {
        $content = random_bytes( 3 * MediaExportArchive::CHUNK + 7 ) ;
        $archive = MediaExportArchive::open( self::archive( $this->file() , contents : [ $content , '' ] ) ) ;

        $archive->extract( hash( 'sha256' , $content ) , $this->directory . '/content' ) ;
        $this->assertStringEqualsFile( $this->directory . '/content' , $content ) ;

        $archive->extract( hash( 'sha256' , '' ) , $this->directory . '/content' ) ;
        $this->assertStringEqualsFile( $this->directory . '/content' , '' , 'the file before it leaves nothing' ) ;
    }

    public function testAFileThatIsNotTheOneItsNameTellsIsRefused() :void
    {
        $archive = MediaExportArchive::open( self::archive( $this->file() , contents : [ hash( 'sha256' , 'one' ) => 'another' ] ) ) ;

        $this->expectException( FileException::class ) ;
        $this->expectExceptionMessage( 'is damaged' ) ;

        $archive->extract( hash( 'sha256' , 'one' ) , $this->directory . '/content' ) ;
    }

    public function testAFileTheArchiveDoesNotHoldIsRefused() :void
    {
        $archive = MediaExportArchive::open( self::archive( $this->file() ) ) ;

        $this->expectException( FileException::class ) ;
        $this->expectExceptionMessage( 'does not hold the file' ) ;

        $archive->extract( hash( 'sha256' , 'one' ) , $this->directory . '/content' ) ;
    }

    public function testAFileThatCannotBeWrittenIsTold() :void
    {
        $archive = MediaExportArchive::open( self::archive( $this->file() , contents : [ 'one' ] ) ) ;

        $this->expectException( FileException::class ) ;
        $this->expectExceptionMessage( 'cannot be written' ) ;

        $archive->extract( hash( 'sha256' , 'one' ) , $this->directory . '/missing/content' ) ;
    }

    public function testAFileThatIsNoArchiveIsRefused() :void
    {
        file_put_contents( $this->file() , 'A note.' ) ;

        $this->assertStringContainsString( 'is not an archive' , $this->refusal( $this->file() ) ) ;
        $this->assertStringContainsString( 'missing.zip'       , $this->refusal( $this->directory . '/missing.zip' ) ) ;
    }

    public function testAnArchiveWithoutADescriptionIsRefused() :void
    {
        $this->assertStringContainsString( 'is not the archive of a catalogue' , $this->refusal( self::zipped( $this->file() , [ 'notes.txt' => 'A note.' ] ) ) ) ;
    }

    public function testADescriptionTooHeavyIsNotRead() :void
    {
        $this->assertStringContainsString( 'at most is read' , $this->refusal( self::zipped( $this->file() , [ 'manifest.json' => str_repeat( ' ' , MediaExportArchive::MAX_MANIFEST + 1 ) ] ) ) ) ;
    }

    public function testADescriptionThatIsNoJsonIsRefused() :void
    {
        $this->assertStringContainsString( 'cannot be used' , $this->refusal( self::zipped( $this->file() , [ 'manifest.json' => '{' ] ) ) ) ;
        $this->assertStringContainsString( 'cannot be used' , $this->refusal( self::zipped( $this->file() , [ 'manifest.json' => '"posters"' ] ) ) ) ;
    }

    /**
     * @param array<string, mixed> $manifest
     */
    #[DataProvider( 'unreadable' )]
    public function testADescriptionThatCannotBeUsedIsRefused( array $manifest , string $message ) :void
    {
        $this->assertStringContainsString( $message , $this->refusal( self::archive( $this->file() , $manifest ) ) ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function unreadable() :array
    {
        return
        [
            'a later version'        => [ [ 'version' => 2 ] , 'of the version 2' ] ,
            'no version'             => [ [ 'version' => null ] , 'of the version unknown' ] ,
            'no catalogue'           => [ [ 'catalogue' => null ] , 'names no catalogue' ] ,
            'a catalogue not a key'  => [ [ 'catalogue' => '../posters' ] , 'names no catalogue' ] ,
            'folders no list'        => [ [ 'folders' => 'Shows' ] , '"folders"' ] ,
            'a folder no table'      => [ [ 'folders' => [ 'Shows' ] ] , '"folders"' ] ,
            'a folder no name'       => [ [ 'folders' => [ [ 'path' => [] ] ] ] , 'a folder' ] ,
            'a folder no path'       => [ [ 'folders' => [ [ 'description' => 'Outside' ] ] ] , '"path"' ] ,
            'a description no text'  => [ [ 'folders' => [ [ 'path' => [ 'Shows' ] , 'description' => 5 ] ] ] , 'a folder' ] ,
            'a color no text'        => [ [ 'folders' => [ [ 'path' => [ 'Shows' ] , 'color' => 5 ] ] ] , 'a folder' ] ,
            'a color by its name'    => [ [ 'folders' => [ [ 'path' => [ 'Shows' ] , 'color' => 'blue' ] ] ] , 'a folder' ] ,
            'media no list'          => [ [ 'medias' => [ 'one' => [] ] ] , '"medias"' ] ,
            'a media not read'       => [ [ 'medias' => [ [ 'nature' => 'remote' ] ] ] , '"nature"' ] ,
            'a file missing'         => [ [ 'medias' => [ self::told( 'one' , 'One' ) ] ] , 'which is missing' ] ,
        ] ;
    }

    public function testAPictureThatIsMissingIsRefused() :void
    {
        $picture = [ 'role' => 'thumbnail' , 'sha256' => hash( 'sha256' , 'picture' ) , 'encodingFormat' => 'image/webp' , 'contentSize' => 7 ] ;
        $archive = self::archive( $this->file() , [ 'medias' => [ self::told( 'one' , 'One' , [ 'companions' => [ $picture ] ] ) ] ] , [ 'one' ] ) ;

        $this->assertStringContainsString( hash( 'sha256' , 'picture' ) , $this->refusal( $archive ) ) ;
    }
}
