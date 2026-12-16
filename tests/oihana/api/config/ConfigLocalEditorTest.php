<?php

namespace tests\oihana\api\config;

use Devium\Toml\TomlError;

use oihana\api\config\ConfigLocalEditor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use RuntimeException;

#[CoversClass( ConfigLocalEditor::class )]
class ConfigLocalEditorTest extends TestCase
{
    /**
     * Every overlay path a case created, removed by {@see self::tearDown()} — a case may create several.
     *
     * @var string[]
     */
    private array $paths = [] ;

    /**
     * A directory of its own, for the cases that list or lock the directory.
     */
    private string $directory = '' ;

    protected function tearDown() :void
    {
        foreach( $this->paths as $path )
        {
            if( is_file( $path ) )
            {
                unlink( $path ) ;
            }
        }

        if( $this->directory !== '' && is_dir( $this->directory ) )
        {
            chmod( $this->directory , 0755 ) ;
            array_map( unlink( ... ) , glob( $this->directory . '/{,.}[!.]*' , GLOB_BRACE ) ?: [] ) ;
            rmdir( $this->directory ) ;
        }
    }

    /**
     * An overlay in a fresh directory of its own, holding the given contents.
     */
    private function writeInOwnDirectory( string $contents ) :string
    {
        $this->directory = sys_get_temp_dir() . '/overlay_' . bin2hex( random_bytes( 6 ) ) ;
        mkdir( $this->directory ) ;

        $path = $this->directory . '/config.local.toml' ;
        file_put_contents( $path , $contents ) ;

        return $path ;
    }

    private function write( string $contents ) :string
    {
        $path = $this->tempName() ;
        file_put_contents( $path , $contents ) ;

        return $path ;
    }

    private function tempName() :string
    {
        $base = tempnam( sys_get_temp_dir() , 'overlay_' ) ;
        unlink( $base ) ; // drop the file tempnam created; keep only the reserved name

        return $this->paths[] = $base . '.toml' ; // a path that does not exist yet
    }

    // =========================================================================
    // load / isEffectivelyEmpty
    // =========================================================================

    public function testLoadAbsentFileReturnsEmptyArray() :void
    {
        $editor = new ConfigLocalEditor() ;

        $this->assertSame( [] , $editor->load( $this->tempName() ) ) ;
        $this->assertSame( [] , $editor->load( '' ) ) ;
    }

    public function testLoadCommentsOnlyFileReturnsEmptyArray() :void
    {
        $path = $this->write( <<<TOML
        # config.local.toml — overlay
        # everything below is commented out

        # [arango]
        # password = "secret"
        TOML ) ;

        $this->assertSame( [] , new ConfigLocalEditor()->load( $path ) ) ;
    }

    public function testLoadDecodesRealContent() :void
    {
        $path = $this->write( <<<TOML
        [arango]
        user     = "ooop"
        password = "s3cr3t"
        TOML ) ;

        $editor = new ConfigLocalEditor() ;
        $loaded = $editor->load( $path ) ;

        $this->assertSame( 'ooop'   , $editor->get( $loaded , 'arango.user' ) ) ;
        $this->assertSame( 's3cr3t' , $editor->get( $loaded , 'arango.password' ) ) ;
    }

    public function testLoadMalformedFileThrowsInsteadOfReturningEmpty() :void
    {
        // The safety property: a syntax error must NEVER look like "empty",
        // or a follow-up save() would wipe real secrets.
        $path = $this->write( '[arango' ) ;

        $this->expectException( TomlError::class ) ;

        new ConfigLocalEditor()->load( $path ) ;
    }

    public function testIsEffectivelyEmpty() :void
    {
        $editor = new ConfigLocalEditor() ;

        $this->assertTrue ( $editor->isEffectivelyEmpty( $this->tempName() ) ) ;            // absent

        $commentsOnly = $this->write( "# nothing but a comment\n" ) ;
        $this->assertTrue ( $editor->isEffectivelyEmpty( $commentsOnly ) ) ;               // comments only

        $populated = $this->write( "[arango]\npassword = \"x\"\n" ) ;
        $this->assertFalse( $editor->isEffectivelyEmpty( $populated ) ) ;                  // real content
    }

    // =========================================================================
    // save
    // =========================================================================

    public function testSaveLoadRoundTripPreservesScalarsArraysAndNesting() :void
    {
        $editor = new ConfigLocalEditor() ;
        $path   = $this->tempName() ;

        $overlay =
        [
            'app'       => [ 'baseUrl' => 'https://api.example.com' , 'memoryLimit' => '4096M' ] ,
            'smtp'      => [ 'port' => 587 ] ,
            'shop'  => [ 'enabled' => true ] ,
            'security'  => [ 'trustedHosts' => [ 'allowedHosts' => [ 'api.example.com' , '10.0.0.1' ] ] ] ,
            'databases' => [ 'erp' => [ 'portNumber' => '30004' ] ] ,
        ] ;

        $editor->save( $path , $overlay ) ;
        $reloaded = $editor->load( $path ) ;

        $this->assertSame( $overlay , $reloaded ) ;
    }

    public function testSaveThenDeepSetMergesWithoutLosingUntouchedKeys() :void
    {
        $editor = new ConfigLocalEditor() ;
        $path   = $this->write( <<<TOML
        [arango]
        user     = "ooop"
        password = "old"
        TOML ) ;

        // Edit ONE leaf, add another, then persist.
        $overlay = $editor->load( $path ) ;
        $overlay = $editor->set( $overlay , 'arango.password' , 'new' ) ;
        $overlay = $editor->set( $overlay , 'smtp.host' , 'smtp.example.com' ) ;
        $editor->save( $path , $overlay ) ;

        $reloaded = $editor->load( $path ) ;

        $this->assertSame( 'ooop'             , $editor->get( $reloaded , 'arango.user' ) ) ;     // untouched
        $this->assertSame( 'new'              , $editor->get( $reloaded , 'arango.password' ) ) ; // updated
        $this->assertSame( 'smtp.example.com' , $editor->get( $reloaded , 'smtp.host' ) ) ;       // added
    }

    public function testSaveKeepsThePermissionsOfTheExistingFile() :void
    {
        $editor = new ConfigLocalEditor() ;
        $path   = $this->writeInOwnDirectory( "[arango]\npassword = \"old\"\n" ) ;
        chmod( $path , 0600 ) ;

        $editor->save( $path , [ 'arango' => [ 'password' => 'new' ] ] ) ;

        clearstatcache() ;
        $this->assertSame( 0600 , fileperms( $path ) & 0777 ) ;
    }

    public function testSaveLeavesNoTemporaryFileBehind() :void
    {
        $editor = new ConfigLocalEditor() ;
        $path   = $this->writeInOwnDirectory( "[arango]\npassword = \"old\"\n" ) ;

        $editor->save( $path , [ 'arango' => [ 'password' => 'new' ] ] ) ;

        $this->assertSame( [ 'config.local.toml' ] , array_values( array_diff( scandir( $this->directory ) , [ '.' , '..' ] ) ) ) ;
    }

    public function testAFailedSaveLeavesThePreviousFileWhole() :void
    {
        if( function_exists( 'posix_geteuid' ) && posix_geteuid() === 0 )
        {
            $this->markTestSkipped( 'root writes into a read-only directory.' ) ;
        }

        $editor   = new ConfigLocalEditor() ;
        $previous = "[arango]\npassword = \"old\"\n" ;
        $path     = $this->writeInOwnDirectory( $previous ) ;

        // The file stays writable, its directory does not : the temporary file cannot be created there.
        chmod( $this->directory , 0555 ) ;

        try
        {
            $editor->save( $path , [ 'arango' => [ 'password' => 'new' ] ] ) ;
            $this->fail( 'save() must fail when the write cannot be completed.' ) ;
        }
        catch( RuntimeException )
        {
            $this->assertSame( $previous , file_get_contents( $path ) ) ;
        }
    }

    public function testANewOverlayIsBornPrivate() :void
    {
        $editor = new ConfigLocalEditor() ;
        $path   = $this->tempName() ;

        $editor->save( $path , [ 'arango' => [ 'password' => 'secret' ] ] ) ;

        clearstatcache() ;
        $this->assertSame( ConfigLocalEditor::NEW_FILE_PERMISSIONS , fileperms( $path ) & 0777 ) ;
        $this->assertSame( 0600 , ConfigLocalEditor::NEW_FILE_PERMISSIONS ) ;
    }

    public function testAnOverlayTomlCannotCarryIsRefusedAndNothingIsWritten() :void
    {
        $path = $this->tempName() ;

        try
        {
            new ConfigLocalEditor()->save( $path , [ 'app' => [ 'hosts' => [ 'api.example.com' , null ] ] ] ) ;
            $this->fail( 'an array holding null cannot be written in TOML' ) ;
        }
        catch( RuntimeException $exception )
        {
            $this->assertStringStartsWith( 'Failed to encode the overlay to TOML: ' , $exception->getMessage() ) ;
            $this->assertInstanceOf( TomlError::class , $exception->getPrevious() ) ;
        }

        $this->assertFileDoesNotExist( $path ) ;
    }
}
