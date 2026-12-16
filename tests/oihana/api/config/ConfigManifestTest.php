<?php

namespace tests\oihana\api\config;

use oihana\api\config\ConfigManifest;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( ConfigManifest::class )]
class ConfigManifestTest extends TestCase
{
    private function manifest() :ConfigManifest
    {
        return new ConfigManifest
        (
            redact    : [ 'password' , 'secret' , 'key' , 'username' ] ,
            required  : [ 'app.baseUrl' , 'arango' , 'smtp.host' ] ,
            sensitive : [ 'smtp.password' , 'arango.password' ] ,
            optional  : [ 'shop' , 'valet' ] ,
            prompt    : [ 'app.baseUrl' , 'arango.password' , 'smtp.host' ] ,
            hidden    : [ 'password' , 'secret' ]
        ) ;
    }

    public function testShouldRedactLeafIsCaseInsensitiveAndExact() :void
    {
        $m = $this->manifest() ;

        $this->assertTrue( $m->shouldRedactLeaf( 'password' ) ) ;
        $this->assertTrue( $m->shouldRedactLeaf( 'PASSWORD' ) ) ;
        $this->assertTrue( $m->shouldRedactLeaf( 'username' ) ) ;
        $this->assertFalse( $m->shouldRedactLeaf( 'token_name' ) ) ; // not a substring match
    }

    public function testLeafOf() :void
    {
        $m = $this->manifest() ;

        $this->assertSame( 'password' , $m->leafOf( 'smtp.password' ) ) ;
        $this->assertSame( 'name'     , $m->leafOf( 'name' ) ) ;
    }

    public function testIsRequiredMatchesPrefix() :void
    {
        $m = $this->manifest() ;

        $this->assertTrue( $m->isRequired( 'app.baseUrl' ) ) ;
        $this->assertTrue( $m->isRequired( 'arango' ) ) ;
        $this->assertTrue( $m->isRequired( 'arango.password' ) ) ;
        $this->assertTrue( $m->isRequired( 'smtp.host' ) ) ;
        $this->assertFalse( $m->isRequired( 'smtp.fromName' ) ) ;
    }

    public function testIsSensitiveMatchesPath() :void
    {
        $m = $this->manifest() ;

        $this->assertTrue( $m->isSensitive( 'smtp.password' ) ) ;
        $this->assertTrue( $m->isSensitive( 'arango.password' ) ) ;
        $this->assertFalse( $m->isSensitive( 'smtp.host' ) ) ;
    }

    public function testIsOptionalMatchesSectionPrefix() :void
    {
        $m = $this->manifest() ;

        $this->assertTrue( $m->isOptional( 'shop' ) ) ;
        $this->assertTrue( $m->isOptional( 'shop.catalog.categories' ) ) ;
        $this->assertFalse( $m->isOptional( 'auth.enabled' ) ) ;
    }

    public function testIsBlank() :void
    {
        $m = $this->manifest() ;

        $this->assertTrue( $m->isBlank( '' ) ) ;
        $this->assertTrue( $m->isBlank( '   ' ) ) ;
        $this->assertTrue( $m->isBlank( null ) ) ;
        $this->assertTrue( $m->isBlank( [] ) ) ;

        $this->assertFalse( $m->isBlank( 'value' ) ) ;
        $this->assertFalse( $m->isBlank( '{{{ui.baseUrl}}}' ) ) ; // template token is NOT blank
        $this->assertFalse( $m->isBlank( 0 ) ) ;
        $this->assertFalse( $m->isBlank( false ) ) ;
        $this->assertFalse( $m->isBlank( [ '/a' ] ) ) ;
    }

    public function testPromptReturnsTheOrderedList() :void
    {
        $this->assertSame
        (
            [ 'app.baseUrl' , 'arango.password' , 'smtp.host' ] ,
            $this->manifest()->prompt()
        ) ;
    }

    public function testPromptIsEmptyByDefault() :void
    {
        $this->assertSame( [] , new ConfigManifest()->prompt() ) ;
    }

    public function testIsHiddenIsCaseInsensitiveAndExact() :void
    {
        $m = $this->manifest() ;

        $this->assertTrue ( $m->isHidden( 'password' ) ) ;
        $this->assertTrue ( $m->isHidden( 'PASSWORD' ) ) ;
        $this->assertTrue ( $m->isHidden( 'secret' ) ) ;
        $this->assertFalse( $m->isHidden( 'username' ) ) ; // redacted, but not a keyboard-hidden secret
        $this->assertFalse( $m->isHidden( 'token_name' ) ) ;
    }

    public function testTheMaskingTokenHasADefault() :void
    {
        $this->assertSame( ConfigManifest::DEFAULT_REDACTED , new ConfigManifest()->redacted() ) ;
    }

    public function testTheMaskingTokenCanBeChosen() :void
    {
        $this->assertSame( 'hidden' , new ConfigManifest( redacted : 'hidden' )->redacted() ) ;
    }
}
