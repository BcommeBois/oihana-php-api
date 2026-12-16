<?php

namespace tests\oihana\api\config;

use oihana\api\config\ConfigManifestLoader;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use RuntimeException;

#[CoversClass( ConfigManifestLoader::class )]
class ConfigManifestLoaderTest extends TestCase
{
    /**
     * Every manifest path a case created, removed by {@see self::tearDown()}.
     *
     * @var string[]
     */
    private array $paths = [] ;

    protected function tearDown() :void
    {
        foreach( $this->paths as $path )
        {
            if( is_file( $path ) )
            {
                unlink( $path ) ;
            }
        }
    }

    private function writeManifest( string $toml ) :string
    {
        $base = tempnam( sys_get_temp_dir() , 'manifest_' ) ;
        unlink( $base ) ; // drop the file tempnam created; keep only the reserved name

        $path = $this->paths[] = $base . '.toml' ;
        file_put_contents( $path , $toml ) ;

        return $path ;
    }

    public function testLoadsTheFourLists() :void
    {
        $path = $this->writeManifest( <<<TOML
        redact    = [ "password" , "secret" ]
        required  = [ "arango" , "smtp.host" ]
        sensitive = [ "smtp.password" ]
        optional  = [ "shop" ]
        TOML ) ;

        $manifest = new ConfigManifestLoader()->fromFile( $path ) ;

        $this->assertTrue ( $manifest->shouldRedactLeaf( 'password' ) ) ;
        $this->assertTrue ( $manifest->isRequired( 'smtp.host' ) ) ;
        $this->assertTrue ( $manifest->isSensitive( 'smtp.password' ) ) ;
        $this->assertTrue ( $manifest->isOptional( 'shop.catalog' ) ) ;
        $this->assertFalse( $manifest->shouldRedactLeaf( 'host' ) ) ;
    }

    public function testLoadsThePromptAndHiddenLists() :void
    {
        $path = $this->writeManifest( <<<TOML
        prompt = [ "app.baseUrl" , "arango.password" , "smtp.host" ]
        hidden = [ "password" , "secret" ]
        TOML ) ;

        $manifest = new ConfigManifestLoader()->fromFile( $path ) ;

        $this->assertSame( [ 'app.baseUrl' , 'arango.password' , 'smtp.host' ] , $manifest->prompt() ) ;
        $this->assertTrue ( $manifest->isHidden( 'password' ) ) ;
        $this->assertTrue ( $manifest->isHidden( 'SECRET' ) ) ;
        $this->assertFalse( $manifest->isHidden( 'username' ) ) ;
    }

    public function testMissingListsBecomeEmpty() :void
    {
        $path = $this->writeManifest( 'redact = [ "password" ]' ) ;

        $manifest = new ConfigManifestLoader()->fromFile( $path ) ;

        $this->assertTrue ( $manifest->shouldRedactLeaf( 'password' ) ) ;
        $this->assertFalse( $manifest->isRequired( 'anything' ) ) ;
        $this->assertFalse( $manifest->isOptional( 'anything' ) ) ;
        $this->assertSame ( [] , $manifest->prompt() ) ;
        $this->assertFalse( $manifest->isHidden( 'password' ) ) ;
    }

    public function testMissingFileThrows() :void
    {
        $this->expectException( RuntimeException::class ) ;

        new ConfigManifestLoader()->fromFile( '/no/such/config.manifest.toml' ) ;
    }

    public function testAListWrittenAsAStringBecomesEmpty() :void
    {
        $path = $this->writeManifest( 'redact = "password"' ) ;

        $manifest = new ConfigManifestLoader()->fromFile( $path ) ;

        $this->assertFalse( $manifest->shouldRedactLeaf( 'password' ) ) ;
    }
}
