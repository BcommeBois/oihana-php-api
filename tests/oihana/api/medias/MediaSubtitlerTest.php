<?php

namespace tests\oihana\api\medias ;

use oihana\api\medias\MediaCompanion ;
use oihana\api\medias\MediaSubtitler ;
use oihana\api\medias\Storages ;
use oihana\api\medias\enums\MediaCompanionRole ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\api\medias\exceptions\MediaRejectedException ;
use oihana\files\enums\FileMimeType ;
use oihana\files\exceptions\StorageException ;
use oihana\files\storage\DiskStorage ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\files\deleteDirectory ;

/**
 * The subtitles sent for a video : checked, stored as they came, named in their language.
 *
 * @package tests\oihana\api\medias
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaSubtitler::class )]
final class MediaSubtitlerTest extends TestCase
{
    /**
     * The key of the catalogue of the video.
     */
    private const string CATALOGUE = 'films' ;

    /**
     * The key of the storage of the video.
     */
    private const string DISK = 'disk' ;

    /**
     * Subtitles that can be used.
     */
    private const string VTT = "WEBVTT\n\n00:01.000 --> 00:04.000\nBonjour à tous\n" ;

    /**
     * The files of the test : the storage and the work.
     */
    private string $directory ;

    /**
     * The storage, with the room the test gives it.
     */
    private RoomStorage $storage ;

    protected function setUp() :void
    {
        $this->directory = sys_get_temp_dir() . '/medias-subtitler-' . bin2hex( random_bytes( 6 ) ) ;

        mkdir( $this->directory . '/storage' , 0700 , true ) ;

        $this->storage = new RoomStorage( new DiskStorage( $this->directory . '/storage' ) , free : 1_000_000 , total : 2_000_000 ) ;
    }

    protected function tearDown() :void
    {
        deleteDirectory( $this->directory ) ;
    }

    /**
     * Writes a file of the test.
     */
    private function file( string $content = self::VTT ) :string
    {
        $file = $this->directory . '/' . bin2hex( random_bytes( 4 ) ) ;

        file_put_contents( $file , $content ) ;

        return $file ;
    }

    /**
     * Keeps subtitles, the storage keeping some room free or not.
     */
    private function keep( string $file , string $language = 'fr' , ?string $name = null , ?int $minFreeBytes = null ) :MediaCompanion
    {
        $storages = new Storages( [ self::DISK => $this->storage ] , minFreeBytes : $minFreeBytes === null ? [] : [ self::DISK => $minFreeBytes ] ) ;

        return new MediaSubtitler( $storages )->keep( self::CATALOGUE , self::DISK , $file , $language , $name ) ;
    }

    /**
     * The files in the storage.
     *
     * @return list<string>
     */
    private function kept() :array
    {
        return iterator_to_array( $this->storage->keys() , false ) ;
    }

    /**
     * The reason and the message subtitles are refused with ; nothing is then stored.
     *
     * @return array{ string , string }
     */
    private function refused( string $file , string $language = 'fr' , ?string $name = null , ?int $minFreeBytes = null ) :array
    {
        try
        {
            $this->keep( $file , $language , $name , $minFreeBytes ) ;
        }
        catch ( MediaRejectedException $rejection )
        {
            $this->assertSame( [] , $this->kept() ) ;
            $this->assertSame( self::CATALOGUE , $rejection->catalogue ) ;

            return [ $rejection->reason , $rejection->getMessage() ] ;
        }

        self::fail( 'The subtitles are taken.' ) ;
    }

    public function testTheFileIsKeptAsItCame() :void
    {
        $file      = $this->file() ;
        $sha256    = hash( 'sha256' , self::VTT ) ;
        $companion = $this->keep( $file ) ;

        $this->assertEquals( new MediaCompanion( MediaCompanionRole::SUBTITLE , $sha256 , FileMimeType::VTT , strlen( self::VTT ) , inLanguage : 'fr' , name : 'Français' ) , $companion ) ;
        $this->assertSame( [ $sha256 ] , $this->kept() ) ;
        $this->assertFileExists( $file , 'the caller removes it' ) ;
    }

    public function testTheNameGivenIsShownWithoutTheSpacesAround() :void
    {
        $this->assertSame( 'Pour les malentendants' , $this->keep( $this->file() , 'fr' , ' Pour les malentendants ' )->name ) ;
        $this->assertSame( 'Français'               , $this->keep( $this->file() , 'fr' , '  '                       )->name ) ;
    }

    public function testALanguageHasOneSpelling() :void
    {
        $companion = $this->keep( $this->file() , 'pt-br' ) ;

        $this->assertSame( [ 'pt-BR' , 'Português (Brasil)' ] , [ $companion->inLanguage , $companion->name ] ) ;
    }

    /**
     * @return array<string, array{ string , string|null }>
     */
    public static function languages() :array
    {
        return
        [
            'a language'           => [ 'fr'         , 'fr'         ] ,
            'in capitals'          => [ 'FR'         , 'fr'         ] ,
            'with spaces around'   => [ ' en '       , 'en'         ] ,
            'of a country'         => [ 'fr_CA'      , 'fr-CA'      ] ,
            'in a script'          => [ 'zh-hant-tw' , 'zh-Hant-TW' ] ,
            'a word'               => [ 'french'     , null         ] ,
            'nothing'              => [ ''           , null         ] ,
            'spaces'               => [ '  '         , null         ] ,
            'a quote'              => [ 'fr"'        , null         ] ,
            'a path'               => [ '../fr'      , null         ] ,
        ] ;
    }

    #[DataProvider( 'languages' )]
    public function testTheCodeOfALanguage( string $given , ?string $expected ) :void
    {
        $this->assertSame( $expected , MediaSubtitler::languageOf( $given ) ) ;
    }

    public function testALanguageWithoutANameGivesItsCode() :void
    {
        $this->assertSame( [ 'English' , 'xx' ] , [ MediaSubtitler::nameOf( 'en' ) , MediaSubtitler::nameOf( 'xx' ) ] ) ;
    }

    public function testWhatIsNoWebVttIsRefused() :void
    {
        $subRip = "1\n00:00:01,000 --> 00:00:04,000\nBonjour\n" ;

        foreach ( [ 'a SubRip' => $subRip , 'nothing' => '' , 'no text' => "WEBVTT\n" , 'a PDF' => "%PDF-1.4\n" , 'not in UTF-8' => mb_convert_encoding( self::VTT , 'ISO-8859-1' , 'UTF-8' ) ] as $label => $content )
        {
            $this->assertSame( MediaRejection::SUBTITLE , $this->refused( $this->file( $content ) )[ 0 ] , $label ) ;
        }
    }

    public function testALanguageThatCannotBeReadIsRefused() :void
    {
        [ $reason , $message ] = $this->refused( $this->file() , 'french' ) ;

        $this->assertSame( MediaRejection::SUBTITLE , $reason ) ;
        $this->assertStringContainsString( '"french"' , $message ) ;
    }

    public function testTheHeaviestFileTaken() :void
    {
        $most = str_pad( self::VTT . "\nNOTE " , MediaSubtitler::MAX_BYTES , 'a' ) ;

        $this->assertSame( MediaRejection::SUBTITLE , $this->refused( $this->file( $most . 'a' ) )[ 0 ] ) ;
        $this->assertSame( MediaSubtitler::MAX_BYTES , $this->keep( $this->file( $most ) )->contentSize ) ;
    }

    public function testTheLongestNameTaken() :void
    {
        $most = str_repeat( 'é' , MediaSubtitler::MAX_NAME_LENGTH ) ;

        $this->assertSame( MediaRejection::SUBTITLE , $this->refused( $this->file() , 'fr' , $most . 'é' )[ 0 ] ) ;
        $this->assertSame( $most , $this->keep( $this->file() , 'fr' , $most )->name ) ;
    }

    public function testAStorageWithoutRoomRefusesThem() :void
    {
        $this->assertSame( MediaRejection::STORAGE_FULL , $this->refused( $this->file() , minFreeBytes : 1_000_000 )[ 0 ] ) ;
    }

    public function testAStorageThatIsNotDeclaredFails() :void
    {
        $this->expectException( StorageException::class ) ;

        new MediaSubtitler( new Storages( [ self::DISK => $this->storage ] ) )->keep( self::CATALOGUE , 'other' , $this->file() , 'fr' ) ;
    }

    public function testTheCheckStoresNothing() :void
    {
        $subtitler = new MediaSubtitler( new Storages( [ self::DISK => $this->storage ] ) ) ;

        $this->assertSame( 'pt-BR' , $subtitler->check( self::CATALOGUE , $this->file() , 'pt-br' , 'Brasil' ) ) ;
        $this->assertSame( [] , $this->kept() ) ;

        $this->expectException( MediaRejectedException::class ) ;

        $subtitler->check( self::CATALOGUE , $this->file( 'Hello' ) , 'fr' ) ;
    }
}
