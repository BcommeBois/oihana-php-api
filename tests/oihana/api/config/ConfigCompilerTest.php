<?php

namespace tests\oihana\api\config ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use oihana\api\config\ConfigCompiler ;

use function oihana\init\initConfig ;

/**
 * The compiled configuration must be what the TOML parser gives, key by key and
 * type by type — a decimal stays the string the parser makes of it — and must
 * only be trusted when it is no older than the TOML.
 */
#[CoversClass( ConfigCompiler::class )]
class ConfigCompilerTest extends TestCase
{
    private string $dir ;

    protected function setUp() :void
    {
        $this->dir = sys_get_temp_dir() . '/oihana-config-compiler-' . bin2hex( random_bytes( 4 ) ) ;
        mkdir( $this->dir ) ;

        file_put_contents( $this->dir . '/config.toml' , <<<'TOML'
        [app]
        name     = "Fixture"
        debug    = false
        retries  = 3
        rate     = 1.5
        tags     = [ "a" , "b" ]
        matrix   = [ [ 1 , 2 ] , [ 3 ] ]

        [app.nested]
        deep = { key = "value" , flag = true }

        [[rules]]
        id = 1

        [[rules]]
        id = 2
        TOML ) ;
    }

    protected function tearDown() :void
    {
        foreach ( glob( $this->dir . '/*' ) ?: [] as $file )
        {
            unlink( $file ) ;
        }

        rmdir( $this->dir ) ;
    }

    /**
     * 🔑 The whole point : the array read back from the compiled file is
     * strictly the one the parser gives — the decimal stays the string `"1.5"`.
     */
    public function testTheCompiledFileGivesBackExactlyWhatTheParserGives() :void
    {
        $toml = $this->dir . '/config.toml' ;
        $php  = $this->dir . '/config.php' ;

        $written = ConfigCompiler::compile( $toml , $php ) ;
        $parsed  = initConfig( basePath : $this->dir ) ;
        $loaded  = ConfigCompiler::load( $php ) ;

        $this->assertSame( $parsed , $written ) ;
        $this->assertSame( $parsed , $loaded ) ;
        $this->assertSame( '1.5' , $loaded[ 'app' ][ 'rate' ] , 'the decimal stays the string the parser makes of it' ) ;
        $this->assertSame( 3 , $loaded[ 'app' ][ 'retries' ] ) ;
        $this->assertFalse( $loaded[ 'app' ][ 'debug' ] ) ;
        $this->assertSame( [ [ 1 , 2 ] , [ 3 ] ] , $loaded[ 'app' ][ 'matrix' ] ) ;
        $this->assertSame( [ [ 'id' => 1 ] , [ 'id' => 2 ] ] , $loaded[ 'rules' ] ) ;
    }

    public function testTheCompiledFileCarriesTheRequestedMode() :void
    {
        $php = $this->dir . '/config.php' ;

        ConfigCompiler::compile( $this->dir . '/config.toml' , $php , 0640 ) ;

        $this->assertSame( '0640' , substr( sprintf( '%o' , fileperms( $php ) ) , -4 ) ) ;
        $this->assertStringStartsWith( '<?php' , (string) file_get_contents( $php ) ) ;
        $this->assertStringContainsString( ConfigCompiler::HEADER , (string) file_get_contents( $php ) ) ;
    }

    public function testACompiledFileIsFreshOnlyWhenNoOlderThanTheToml() :void
    {
        $toml = $this->dir . '/config.toml' ;
        $php  = $this->dir . '/config.php' ;

        $this->assertFalse( ConfigCompiler::isFresh( $toml , $php ) , 'nothing compiled yet' ) ;

        ConfigCompiler::compile( $toml , $php ) ;
        $this->assertTrue( ConfigCompiler::isFresh( $toml , $php ) ) ;

        touch( $toml , time() + 10 ) ;
        $this->assertFalse( ConfigCompiler::isFresh( $toml , $php ) , 'the TOML changed after the compilation' ) ;
    }

    public function testAMissingOrBrokenCompiledFileLoadsAsNull() :void
    {
        $this->assertNull( ConfigCompiler::load( $this->dir . '/absent.php' ) ) ;

        file_put_contents( $this->dir . '/broken.php' , '<?php return "not an array" ;' ) ;
        $this->assertNull( ConfigCompiler::load( $this->dir . '/broken.php' ) ) ;
    }

    public function testTheCompiledFileIsGivenTheRequestedGroup() :void
    {
        $php   = $this->dir . '/config.php' ;
        $group = posix_getgrgid( (int) getmygid() ) ;
        $name  = is_array( $group ) ? (string) $group[ 'name' ] : '' ;

        ConfigCompiler::compile( $this->dir . '/config.toml' , $php , 0640 , $name ) ;

        clearstatcache() ;
        $this->assertSame( getmygid() , filegroup( $php ) ) ;
    }

    public function testACompiledFileThatThrowsLoadsAsNull() :void
    {
        file_put_contents( $this->dir . '/throwing.php' , '<?php throw new RuntimeException( "broken" ) ;' ) ;

        $this->assertNull( ConfigCompiler::load( $this->dir . '/throwing.php' ) ) ;
    }
}
