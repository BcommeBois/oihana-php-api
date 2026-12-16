<?php

namespace tests\oihana\api\commands\config ;

use JsonException;

use oihana\api\commands\config\ConfigSetCommand;
use oihana\api\config\ConfigLocalEditor;
use oihana\api\config\ConfigManifest;
use oihana\api\config\ConfigWizard;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionException;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Focused tests for the `--json` raw-value path of {@see ConfigSetCommand}
 * (`editOne` in JSON mode), exercised via reflection without the Kernel / DI
 * container. The non-JSON paths (coercion, merge, prompt) are covered by
 * ConfigEditCommandTest / ConfigWizardTest / ConfigLocalEditorTest.
 */
#[CoversClass( ConfigSetCommand::class )]
class ConfigSetCommandTest extends TestCase
{
    /**
     * @throws ReflectionException
     */
    private function command() :ConfigSetCommand
    {
        $manifest = new ConfigManifest( hidden : [ 'password' ] ) ;
        $command  = new ReflectionClass( ConfigSetCommand::class )->newInstanceWithoutConstructor() ;

        foreach(
        [
            'manifest'        => $manifest ,
            'editor'          => new ConfigLocalEditor() ,
            'wizard'          => new ConfigWizard( $manifest ) ,
            'referenceValues' => [] ,
        ]
        as $name => $value )
        {
            new ReflectionClass( $command )->getProperty( $name )->setValue( $command , $value ) ;
        }

        return $command ;
    }

    private function io() :SymfonyStyle
    {
        return new SymfonyStyle( new ArrayInput( [] ) , new BufferedOutput() ) ;
    }

    /**
     * @param array<array-key,mixed> $overlay
     *
     * @return array<array-key,mixed>
     *
     * @throws ReflectionException
     */
    private function editOneJson( ConfigSetCommand $command , array $overlay , string $path , string $value ) :array
    {
        $result = new ReflectionClass( $command )->getMethod( 'editOne' )
            ->invoke( $command , $this->io() , $overlay , $path , $value , true ) ;

        return is_array( $result ) ? $result : [] ;
    }

    /**
     * @throws ReflectionException
     */
    public function testJsonInlineTableIsDecodedAndSet() :void
    {
        $result = $this->editOneJson( $this->command() , [] , 'rateLimit.routes.auth' , '{"limit":100,"window":60}' ) ;

        $this->assertSame
        (
            [ 'limit' => 100 , 'window' => 60 ] ,
            new ConfigLocalEditor()->get( $result , 'rateLimit.routes.auth' )
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testJsonIntegerArrayIsDecodedAndSet() :void
    {
        $result = $this->editOneJson( $this->command() , [] , 'x.comp7' , '[10,7]' ) ;

        $this->assertSame( [ 10 , 7 ] , new ConfigLocalEditor()->get( $result , 'x.comp7' ) ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testJsonMergesWithoutLosingUntouchedKeys() :void
    {
        $overlay = [ 'smtp' => [ 'host' => 'keep.example.com' ] ] ;

        $result = $this->editOneJson( $this->command() , $overlay , 'rateLimit.routes.read' , '{"limit":2000,"window":60}' ) ;

        $this->assertSame( 'keep.example.com' , new ConfigLocalEditor()->get( $result , 'smtp.host' ) ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testInvalidJsonThrows() :void
    {
        $this->expectException( JsonException::class ) ;

        $this->editOneJson( $this->command() , [] , 'x.y' , '{not json}' ) ;
    }
}
