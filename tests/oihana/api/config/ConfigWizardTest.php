<?php

namespace tests\oihana\api\config;

use oihana\api\config\ConfigManifest;
use oihana\api\config\ConfigWizard;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( ConfigWizard::class )]
class ConfigWizardTest extends TestCase
{
    private function wizard() :ConfigWizard
    {
        return new ConfigWizard
        (
            new ConfigManifest( hidden : [ 'password' , 'secret' ] )
        ) ;
    }

    // =========================================================================
    // display
    // =========================================================================

    public function testDisplayMasksHiddenLeaves() :void
    {
        $w = $this->wizard() ;

        $this->assertSame( ConfigWizard::MASK , $w->display( 'arango.password' , 's3cr3t' ) ) ;
        $this->assertSame( 'ooop'             , $w->display( 'arango.user' , 'ooop' ) ) ;
    }

    public function testDisplayBlankIsNotSetEvenForSecrets() :void
    {
        $w = $this->wizard() ;

        $this->assertSame( ConfigWizard::NOT_SET , $w->display( 'arango.password' , '' ) ) ;
        $this->assertSame( ConfigWizard::NOT_SET , $w->display( 'arango.user' , null ) ) ;
    }

    public function testDisplayRendersScalarsAndArrays() :void
    {
        $w = $this->wizard() ;

        $this->assertSame( 'true'              , $w->display( 'shop.enabled' , true ) ) ;
        $this->assertSame( '587'               , $w->display( 'smtp.port' , 587 ) ) ;
        $this->assertSame( '[ a , b ]'         , $w->display( 'x.list' , [ 'a' , 'b' ] ) ) ;
    }

    // =========================================================================
    // coerce
    // =========================================================================

    public function testCoerceToBool() :void
    {
        $w = $this->wizard() ;

        $this->assertTrue ( $w->coerce( 'true'  , false ) ) ;
        $this->assertTrue ( $w->coerce( 'YES'   , false ) ) ;
        $this->assertTrue ( $w->coerce( '1'     , false ) ) ;
        $this->assertFalse( $w->coerce( 'false' , false ) ) ;
        $this->assertFalse( $w->coerce( 'nope'  , false ) ) ;
    }

    public function testCoerceToIntWhenReferenceIsInt() :void
    {
        $w = $this->wizard() ;

        $this->assertSame( 465   , $w->coerce( '465' , 587 ) ) ;
        $this->assertSame( 'x12' , $w->coerce( 'x12' , 587 ) ) ; // not an int -> kept as string
    }

    public function testCoerceKeepsStringWhenReferenceIsString() :void
    {
        $w = $this->wizard() ;

        // Ports are stored as strings in the template -> a numeric answer stays a string.
        $this->assertSame( '30004' , $w->coerce( '30004' , 'xxxxx' ) ) ;
    }

    public function testCoerceSplitsCommaSeparatedArray() :void
    {
        $w = $this->wizard() ;

        // Reference is a string array -> elements stay strings.
        $this->assertSame
        (
            [ 'api.example.com' , '10.0.0.1' ] ,
            $w->coerce( 'api.example.com, 10.0.0.1' , [ 'host.example.com' ] )
        ) ;
    }

    public function testCoerceArrayDropsBlankElementsAndTrims() :void
    {
        $w = $this->wizard() ;

        $this->assertSame( [ 'a' , 'b' ] , $w->coerce( ' a ,, b , ' , [] ) ) ;
    }

    public function testCoerceArrayElementsTakeTheElementType() :void
    {
        $w = $this->wizard() ;

        // Reference element is an int -> each element is coerced to int.
        $this->assertSame( [ 1 , 101 , 400 ] , $w->coerce( '1,101,400' , [ 0 ] ) ) ;
    }

    // =========================================================================
    // exampleHint
    // =========================================================================

    public function testExampleHintHidesSecretsAndPlaceholders() :void
    {
        $w = $this->wizard() ;

        $this->assertSame( '' , $w->exampleHint( 'arango.password' , 'whatever' ) ) ; // hidden leaf
        $this->assertSame( '' , $w->exampleHint( 'arango.user' , 'xxxxxxxxxxx' ) ) ;  // bare placeholder
        $this->assertSame( '' , $w->exampleHint( 'x.arr' , [ 'a' ] ) ) ;              // non-scalar
    }

    public function testExampleHintReturnsRealTemplateDefaults() :void
    {
        $w = $this->wizard() ;

        $this->assertSame( 'smtp.example.com' , $w->exampleHint( 'smtp.host' , 'smtp.example.com' ) ) ;
        $this->assertSame( '587'              , $w->exampleHint( 'smtp.port' , 587 ) ) ;
        $this->assertSame( 'false'            , $w->exampleHint( 'shop.enabled' , false ) ) ;
    }

    // =========================================================================
    // sections / pathsInSection
    // =========================================================================

    public function testSectionsAreDistinctInFirstSeenOrder() :void
    {
        $w = $this->wizard() ;

        $paths = [ 'app.baseUrl' , 'arango.user' , 'arango.password' , 'smtp.host' , 'app.memoryLimit' ] ;

        $this->assertSame( [ 'app' , 'arango' , 'smtp' ] , $w->sections( $paths ) ) ;
    }

    public function testPathsInSectionPreserveOrder() :void
    {
        $w = $this->wizard() ;

        $paths = [ 'app.baseUrl' , 'arango.user' , 'arango.password' , 'smtp.host' ] ;

        $this->assertSame( [ 'arango.user' , 'arango.password' ] , $w->pathsInSection( $paths , 'arango' ) ) ;
        $this->assertSame( [ 'app.baseUrl' ] , $w->pathsInSection( $paths , 'app' ) ) ;
    }

    public function testCoerceToFloatWhenReferenceIsFloat() :void
    {
        $w = $this->wizard() ;

        $this->assertSame( 2.5   , $w->coerce( '2.5' , 1.5 ) ) ;
        $this->assertSame( 'x2' , $w->coerce( 'x2'  , 1.5 ) ) ; // not a float -> kept as string
    }
}
