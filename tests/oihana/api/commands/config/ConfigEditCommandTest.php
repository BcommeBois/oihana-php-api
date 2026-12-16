<?php

namespace tests\oihana\api\commands\config ;

use oihana\api\commands\config\AbstractConfigEditCommand;
use oihana\api\commands\config\ConfigInitCommand;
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
 * Exercises the orchestration seam inherited from
 * {@see \oihana\api\commands\config\AbstractConfigEditCommand} — `promptField`
 * and `promptPaths` — without spinning up the Kernel / DI container.
 *
 * The command is materialized via reflection (constructor bypassed) and its
 * collaborators (manifest, editor, wizard, reference values) are injected the
 * same way. A real {@see SymfonyStyle} is driven by a scripted in-memory
 * stream, so the keep-on-empty, coercion and merge behaviours are verified end
 * to end through the actual command method.
 *
 * The pure rules underneath (masking, coercion, blank handling, deep set) are
 * covered by ConfigWizardTest / ConfigLocalEditorTest / ConfigManifestTest.
 */
#[CoversClass( AbstractConfigEditCommand::class )]
class ConfigEditCommandTest extends TestCase
{
    private function manifest() :ConfigManifest
    {
        return new ConfigManifest
        (
            required  : [ 'smtp.host' ] ,
            sensitive : [ 'arango.password' ] ,
            prompt    : [ 'smtp.host' , 'smtp.port' , 'shop.enabled' ] ,
            hidden    : [ 'password' ]
        ) ;
    }

    /**
     * @param array<string,mixed> $referenceValues
     *
     * @throws ReflectionException
     */
    private function command( array $referenceValues = [] ) :ConfigInitCommand
    {
        $manifest = $this->manifest() ;
        $command  = new ReflectionClass( ConfigInitCommand::class )->newInstanceWithoutConstructor() ;

        $this->setProp( $command , 'manifest' , $manifest ) ;
        $this->setProp( $command , 'editor' , new ConfigLocalEditor() ) ;
        $this->setProp( $command , 'wizard' , new ConfigWizard( $manifest ) ) ;
        $this->setProp( $command , 'referenceValues' , $referenceValues ) ;

        return $command ;
    }

    /**
     * Builds a SymfonyStyle whose questions read the given lines in order.
     */
    private function io( string $scriptedInput ) :SymfonyStyle
    {
        $stream = fopen( 'php://memory' , 'r+' ) ;

        if( $stream === false )
        {
            self::fail( 'Could not open an in-memory stream.' ) ;
        }

        fwrite( $stream , $scriptedInput ) ;
        rewind( $stream ) ;

        $input = new ArrayInput( [] ) ;
        $input->setStream( $stream ) ;

        return new SymfonyStyle( $input , new BufferedOutput() ) ;
    }

    private function setProp( object $target , string $name , mixed $value ) :void
    {
        $property = new ReflectionClass( $target )->getProperty( $name ) ;
        $property->setValue( $target , $value ) ;
    }

    /**
     * Reads a dotted path from an overlay (avoids offset-on-mixed in asserts).
     *
     * @param array<array-key,mixed> $overlay
     */
    private function get( array $overlay , string $path ) :mixed
    {
        return new ConfigLocalEditor()->get( $overlay , $path ) ;
    }

    /**
     * @param array<array-key,mixed> $overlay
     *
     * @return array<array-key,mixed>
     *
     * @throws ReflectionException
     */
    private function promptField( ConfigInitCommand $command , SymfonyStyle $io , array $overlay , string $path ) :array
    {
        $result = new ReflectionClass( $command )->getMethod( 'promptField' )->invoke( $command , $io , $overlay , $path ) ;

        return is_array( $result ) ? $result : [] ;
    }

    /**
     * @return list<string>
     *
     * @throws ReflectionException
     */
    private function promptPaths( ConfigInitCommand $command ) :array
    {
        $result = new ReflectionClass( $command )->getMethod( 'promptPaths' )->invoke( $command ) ;

        return is_array( $result ) ? array_values( array_filter( $result , 'is_string' ) ) : [] ;
    }

    // =========================================================================
    // promptField
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testEmptyInputKeepsTheCurrentValue() :void
    {
        $command = $this->command() ;
        $overlay = [ 'smtp' => [ 'host' => 'keep.example.com' ] ] ;

        $result = $this->promptField( $command , $this->io( "\n" ) , $overlay , 'smtp.host' ) ;

        $this->assertSame( $overlay , $result ) ; // unchanged
    }

    /**
     * @throws ReflectionException
     */
    public function testTypedValueIsCoercedToIntWhenReferenceIsInt() :void
    {
        $command = $this->command( [ 'smtp.port' => 587 ] ) ;

        $result = $this->promptField( $command , $this->io( "465\n" ) , [] , 'smtp.port' ) ;

        $this->assertSame( 465 , $this->get( $result , 'smtp.port' ) ) ; // int, not "465"
    }

    /**
     * @throws ReflectionException
     */
    public function testTypedValueIsCoercedToBoolWhenReferenceIsBool() :void
    {
        $command = $this->command( [ 'shop.enabled' => false ] ) ;

        $result = $this->promptField( $command , $this->io( "true\n" ) , [] , 'shop.enabled' ) ;

        $this->assertTrue( $this->get( $result , 'shop.enabled' ) ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testNewValueMergesWithoutLosingUntouchedKeys() :void
    {
        $command = $this->command( [ 'smtp.host' => 'smtp.example.com' ] ) ;
        $overlay = [ 'smtp' => [ 'port' => 587 ] , 'arango' => [ 'user' => 'ooop' ] ] ;

        $result = $this->promptField( $command , $this->io( "smtp.office365.com\n" ) , $overlay , 'smtp.host' ) ;

        $this->assertSame( 'smtp.office365.com' , $this->get( $result , 'smtp.host' ) ) ; // set
        $this->assertSame( 587   , $this->get( $result , 'smtp.port' ) ) ;               // untouched
        $this->assertSame( 'ooop' , $this->get( $result , 'arango.user' ) ) ;            // untouched
    }

    // =========================================================================
    // promptPaths
    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testPromptPathsUsesTheManifestPromptList() :void
    {
        $this->assertSame
        (
            [ 'smtp.host' , 'smtp.port' , 'shop.enabled' ] ,
            $this->promptPaths( $this->command() )
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testPromptPathsFallsBackToRequiredUnionSensitive() :void
    {
        // Manifest with NO prompt list -> fallback derived from the template paths
        // that are required or sensitive.
        $manifest = new ConfigManifest
        (
            required  : [ 'smtp.host' ] ,
            sensitive : [ 'arango.password' ]
        ) ;

        $command = new ReflectionClass( ConfigInitCommand::class )->newInstanceWithoutConstructor() ;
        $this->setProp( $command , 'manifest' , $manifest ) ;
        $this->setProp( $command , 'editor' , new ConfigLocalEditor() ) ;
        $this->setProp( $command , 'wizard' , new ConfigWizard( $manifest ) ) ;
        $this->setProp( $command , 'referenceValues' ,
        [
            'smtp.host'       => 'smtp.example.com' ,
            'smtp.fromName'   => 'Acme'       ,        // neither required nor sensitive -> excluded
            'arango.password' => 'xxxxx' ,
        ] ) ;

        $this->assertSame( [ 'smtp.host' , 'arango.password' ] , $this->promptPaths( $command ) ) ;
    }
}
