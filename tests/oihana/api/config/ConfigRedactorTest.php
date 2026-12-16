<?php

namespace tests\oihana\api\config;

use oihana\api\config\ConfigManifest;
use oihana\api\config\ConfigRedactor;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass( ConfigRedactor::class )]
class ConfigRedactorTest extends TestCase
{
    private function redactor() :ConfigRedactor
    {
        return new ConfigRedactor
        (
            new ConfigManifest
            (
                redact : [ 'password' , 'secret' , 'key' , 'username' ]
            )
        ) ;
    }

    public function testMasksSecretValuesAndKeepsKey() :void
    {
        $out = $this->redactor()->redact( 'password = "s3cr3t"' ) ;

        $this->assertStringContainsString( 'password = "***REDACTED***"' , $out ) ;
        $this->assertStringNotContainsString( 's3cr3t' , $out ) ;
    }

    public function testCustomRedactedTokenFromManifest() :void
    {
        $redactor = new ConfigRedactor
        (
            new ConfigManifest( redact: [ 'password' ] , redacted: 'HIDDEN' )
        ) ;

        $out = $redactor->redact( 'password = "s3cr3t"' ) ;

        $this->assertStringContainsString( 'password = "HIDDEN"' , $out ) ;
        $this->assertStringNotContainsString( 's3cr3t' , $out ) ;
    }

    public function testMasksIdentifierLeaves() :void
    {
        $out = $this->redactor()->redact( 'username = "noreply@example.com"' ) ;

        $this->assertStringNotContainsString( 'noreply@example.com' , $out ) ;
    }

    public function testPreservesNonSecretValues() :void
    {
        $out = $this->redactor()->redact( 'host     = "smtp.example.com"' ) ;

        $this->assertStringContainsString( 'smtp.example.com' , $out ) ;
    }

    public function testKeepCommentsPreservesCommentsAndSectionHeaders() :void
    {
        $toml = "# a comment\n[smtp]\npassword = \"x\"\n" ;
        $out  = $this->redactor()->redact( $toml , keepComments: true ) ;

        $this->assertStringContainsString( '# a comment' , $out ) ;
        $this->assertStringContainsString( '[smtp]'      , $out ) ;
        $this->assertStringNotContainsString( '"x"' , $out ) ;
    }

    public function testStripsCommentsByDefault() :void
    {
        $toml = "# a comment\n[smtp]\nhost = \"h\"  # inline note\npassword = \"x\"\n" ;
        $out  = $this->redactor()->redact( $toml ) ;

        $this->assertStringNotContainsString( '# a comment'  , $out ) ;
        $this->assertStringNotContainsString( 'inline note'  , $out ) ;
        $this->assertStringContainsString( '[smtp]' , $out ) ; // section kept
        $this->assertStringContainsString( 'host = "h"' , $out ) ; // value kept, inline note gone
        $this->assertStringNotContainsString( '"x"' , $out ) ; // secret masked
    }

    public function testStripDoesNotCutHashInsideQuotedValue() :void
    {
        // A '#' inside a quoted string is NOT a comment.
        $out = $this->redactor()->redact( 'host = "a#b.example.com"' ) ;

        $this->assertStringContainsString( 'a#b.example.com' , $out ) ;
    }

    public function testPreservesIndentationAndAlignment() :void
    {
        $out = $this->redactor()->redact( '    key      = "abc"' ) ;

        $this->assertStringStartsWith( '    key      = ' , $out ) ;
    }

    public function testLeavesQuotedDirectiveKeysUntouched() :void
    {
        // CSP directives use quoted keys and are not secrets.
        $line = '"default-src" = [ "\'none\'" ]' ;
        $out  = $this->redactor()->redact( $line ) ;

        $this->assertStringContainsString( $line , $out ) ;
    }
}
