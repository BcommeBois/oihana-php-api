<?php

namespace tests\oihana\api\helpers\session ;

use oihana\http\enums\SameSite ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\session\buildSessionCookieParams ;

/**
 * Tests for {@see buildSessionCookieParams()}.
 *
 * The function shapes the parameters handed to PHP's
 * `session_set_cookie_params()` for the `PHPSESSID` cookie. The invariants
 * that matter for security are asserted here: `Secure` follows the scheme,
 * `SameSite` is always `Lax` (OAuth-callback safe), `HttpOnly` is always
 * on, and the kill switch yields an empty array.
 */
#[CoversFunction( 'oihana\\api\\helpers\\session\\buildSessionCookieParams' )]
class BuildSessionCookieParamsTest extends TestCase
{
    public function testHttpsBaseUrlEnablesSecure() :void
    {
        $params = buildSessionCookieParams( 'https://api.example.com' ) ;

        $this->assertTrue ( $params[ 'secure'   ] ) ;
        $this->assertTrue ( $params[ 'httponly' ] ) ;
        $this->assertSame ( SameSite::LAX , $params[ 'samesite' ] ) ;
        $this->assertSame ( '/'           , $params[ 'path'     ] ) ;
        $this->assertSame ( 0             , $params[ 'lifetime' ] ) ;
    }

    public function testHttpBaseUrlDisablesSecure() :void
    {
        $params = buildSessionCookieParams( 'http://localhost:8000' ) ;

        $this->assertFalse( $params[ 'secure'   ] ) ;
        $this->assertTrue ( $params[ 'httponly' ] ) ;
        $this->assertSame ( SameSite::LAX , $params[ 'samesite' ] ) ;
    }

    public function testEmptyBaseUrlDisablesSecure() :void
    {
        $params = buildSessionCookieParams( '' ) ;

        $this->assertFalse( $params[ 'secure' ] ) ;
    }

    public function testKillSwitchReturnsEmptyArray() :void
    {
        $this->assertSame( [] , buildSessionCookieParams( 'https://api.example.com' , false ) ) ;
    }

    public function testSameSiteIsAlwaysLaxNeverStrict() :void
    {
        // Regression guard: the OAuth callback is a top-level cross-site GET
        // navigation. Strict would drop PHPSESSID there and break login —
        // the value must never be anything but Lax.
        foreach( [ 'https://api.example.com' , 'http://localhost:8000' , 'https://app.example.org' ] as $url )
        {
            $this->assertSame( SameSite::LAX , buildSessionCookieParams( $url )[ 'samesite' ] ) ;
        }
    }
}
