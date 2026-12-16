<?php

namespace tests\oihana\api\helpers\urls ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\urls\isSafeRedirectPath ;

/**
 * Unit coverage for {@see \oihana\api\helpers\urls\isSafeRedirectPath()}.
 *
 * `/login` and `/callback` glue the accepted value after the API base URL : every refused case below
 * is a value a browser would read as another site, once glued or once the base URL is empty.
 */
class IsSafeRedirectPathTest extends TestCase
{
    public function testABackslashIsRefused() :void
    {
        $this->assertFalse( isSafeRedirectPath( '/\site.example'    ) ) ;
        $this->assertFalse( isSafeRedirectPath( '/products\reports' ) ) ;
    }

    public function testAControlCharacterIsRefused() :void
    {
        $this->assertFalse( isSafeRedirectPath( "/\t/site.example" ) ) ;
        $this->assertFalse( isSafeRedirectPath( "/a\nb"            ) ) ;
        $this->assertFalse( isSafeRedirectPath( "/a\rb"            ) ) ;
        $this->assertFalse( isSafeRedirectPath( "/a\x00b"          ) ) ;
        $this->assertFalse( isSafeRedirectPath( "/a\x7Fb"          ) ) ;
    }

    public function testAPathOfThisApiIsAccepted() :void
    {
        $this->assertTrue( isSafeRedirectPath( '/'                   ) ) ;
        $this->assertTrue( isSafeRedirectPath( '/version'            ) ) ;
        $this->assertTrue( isSafeRedirectPath( '/products?limit=1#x' ) ) ;
    }

    public function testASchemeOrAHostIsRefused() :void
    {
        $this->assertFalse( isSafeRedirectPath( '@site.example'         ) ) ;
        $this->assertFalse( isSafeRedirectPath( 'site.example'          ) ) ;
        $this->assertFalse( isSafeRedirectPath( '.site.example'         ) ) ;
        $this->assertFalse( isSafeRedirectPath( 'https://site.example'  ) ) ;
        $this->assertFalse( isSafeRedirectPath( 'javascript:alert(1)'   ) ) ;
    }

    public function testASchemeRelativeUrlIsRefused() :void
    {
        $this->assertFalse( isSafeRedirectPath( '//site.example'  ) ) ;
        $this->assertFalse( isSafeRedirectPath( '///site.example' ) ) ;
    }

    public function testAValueThatIsNotANonEmptyStringIsRefused() :void
    {
        $this->assertFalse( isSafeRedirectPath( ''              ) ) ;
        $this->assertFalse( isSafeRedirectPath( null            ) ) ;
        $this->assertFalse( isSafeRedirectPath( [ '/products' ] ) ) ;
        $this->assertFalse( isSafeRedirectPath( 42              ) ) ;
    }
}
