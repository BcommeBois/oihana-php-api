<?php

namespace tests\oihana\api\helpers\cookies ;

use PHPUnit\Framework\TestCase ;

use oihana\http\enums\CookieOption ;
use oihana\http\enums\CookiePriority ;
use oihana\http\enums\SameSite ;

use function oihana\api\helpers\cookies\buildAuthCookieOptions ;
use function oihana\http\helpers\cookies\buildSetCookieHeader ;

/**
 * Unit coverage for {@see buildAuthCookieOptions}.
 *
 * Verifies that the defensive baseline applied to the authentication
 * cookies is produced correctly for every supported configuration —
 * production https, dev http, kill-switch off, per-key overrides —
 * and that the resulting array round-trips into a wire-format
 * `Set-Cookie` header carrying every expected attribute.
 */
class BuildAuthCookieOptionsTest extends TestCase
{
    public function testHttpsBaselineProducesFullHardening() :void
    {
        $options = buildAuthCookieOptions( 'https://api.example.com' ) ;

        $this->assertSame( 'api.example.com'    , $options[ CookieOption::DOMAIN      ] ) ;
        $this->assertTrue (                       $options[ CookieOption::SECURE      ] ) ;
        $this->assertSame( '/'                  , $options[ CookieOption::PATH        ] ) ;
        $this->assertSame( SameSite::STRICT     , $options[ CookieOption::SAME_SITE   ] ) ;
        $this->assertSame( CookiePriority::HIGH , $options[ CookieOption::PRIORITY    ] ) ;
        $this->assertTrue (                       $options[ CookieOption::PARTITIONED ] ) ;
    }

    public function testHttpBaseUrlDisablesSecureFlag() :void
    {
        $options = buildAuthCookieOptions( 'http://localhost:8000' ) ;

        $this->assertSame ( 'localhost' , $options[ CookieOption::DOMAIN ] ) ;
        $this->assertFalse(               $options[ CookieOption::SECURE ] ) ;
    }

    public function testKillSwitchOmitsHardening() :void
    {
        $options = buildAuthCookieOptions( 'https://api.example.com' , [] , false ) ;

        $this->assertSame( 'api.example.com' , $options[ CookieOption::DOMAIN ] ) ;
        $this->assertTrue (                    $options[ CookieOption::SECURE ] ) ;

        // Vendor defaults take over — Path, SameSite, Priority, Partitioned
        // are not part of the returned options.
        $this->assertArrayNotHasKey( CookieOption::PATH        , $options ) ;
        $this->assertArrayNotHasKey( CookieOption::SAME_SITE   , $options ) ;
        $this->assertArrayNotHasKey( CookieOption::PRIORITY    , $options ) ;
        $this->assertArrayNotHasKey( CookieOption::PARTITIONED , $options ) ;
    }

    public function testSameSiteOverrideDowngradesToLax() :void
    {
        $options = buildAuthCookieOptions
        (
            'https://api.example.com' ,
            [ CookieOption::SAME_SITE => SameSite::LAX ] ,
        ) ;

        $this->assertSame( SameSite::LAX        , $options[ CookieOption::SAME_SITE   ] ) ;
        // The other hardening attributes stay untouched.
        $this->assertSame( CookiePriority::HIGH , $options[ CookieOption::PRIORITY    ] ) ;
        $this->assertTrue (                       $options[ CookieOption::PARTITIONED ] ) ;
    }

    public function testPartitionedOverrideDisablesChips() :void
    {
        $options = buildAuthCookieOptions
        (
            'https://api.example.com' ,
            [ CookieOption::PARTITIONED => false ] ,
        ) ;

        $this->assertFalse( $options[ CookieOption::PARTITIONED ] ) ;
    }

    public function testPriorityOverrideAcceptsAlternativeLevel() :void
    {
        $options = buildAuthCookieOptions
        (
            'https://api.example.com' ,
            [ CookieOption::PRIORITY => CookiePriority::MEDIUM ] ,
        ) ;

        $this->assertSame( CookiePriority::MEDIUM , $options[ CookieOption::PRIORITY ] ) ;
    }

    public function testPathOverride() :void
    {
        $options = buildAuthCookieOptions
        (
            'https://api.example.com' ,
            [ CookieOption::PATH => '/api' ] ,
        ) ;

        $this->assertSame( '/api' , $options[ CookieOption::PATH ] ) ;
    }

    public function testNullOverrideKeepsBaselineDefault() :void
    {
        $options = buildAuthCookieOptions
        (
            'https://api.example.com' ,
            [
                CookieOption::SAME_SITE => null ,
                CookieOption::PRIORITY  => null ,
            ] ,
        ) ;

        $this->assertSame( SameSite::STRICT     , $options[ CookieOption::SAME_SITE ] ) ;
        $this->assertSame( CookiePriority::HIGH , $options[ CookieOption::PRIORITY  ] ) ;
    }

    public function testDomainAndSecureCannotBeOverridden() :void
    {
        // The helper always derives Domain + Secure from $baseUrl and ignores
        // attempts to override them through $overrides — the deployment is the
        // source of truth, not the TOML config.
        $options = buildAuthCookieOptions
        (
            'https://api.example.com' ,
            [
                CookieOption::DOMAIN => 'evil.example.com' ,
                CookieOption::SECURE => false              ,
            ] ,
        ) ;

        $this->assertSame( 'api.example.com' , $options[ CookieOption::DOMAIN ] ) ;
        $this->assertTrue (                    $options[ CookieOption::SECURE ] ) ;
    }

    public function testEmptyBaseUrlYieldsEmptyDomainAndInsecureCookie() :void
    {
        $options = buildAuthCookieOptions( '' ) ;

        $this->assertSame ( '' , $options[ CookieOption::DOMAIN ] ) ;
        $this->assertFalse(      $options[ CookieOption::SECURE ] ) ;
    }

    public function testRoundTripIntoSetCookieHeaderCarriesEveryAttribute() :void
    {
        $options = buildAuthCookieOptions( 'https://api.example.com' ) ;

        $header = buildSetCookieHeader( 'access_token' , 'abc123' , 900 , $options ) ;

        $this->assertStringContainsString( 'access_token=abc123'      , $header ) ;
        $this->assertStringContainsString( 'Path=/'                   , $header ) ;
        $this->assertStringContainsString( 'Max-Age=900'              , $header ) ;
        $this->assertStringContainsString( 'SameSite=Strict'          , $header ) ;
        $this->assertStringContainsString( 'HttpOnly'                 , $header ) ;
        $this->assertStringContainsString( 'Secure'                   , $header ) ;
        $this->assertStringContainsString( 'Domain=api.example.com'   , $header ) ;
        $this->assertStringContainsString( 'Priority=High'            , $header ) ;
        $this->assertStringContainsString( 'Partitioned'              , $header ) ;
    }

    public function testKillSwitchRoundTripFallsBackToVendorDefaults() :void
    {
        $options = buildAuthCookieOptions( 'https://api.example.com' , [] , false ) ;

        $header = buildSetCookieHeader( 'access_token' , 'abc123' , 900 , $options ) ;

        $this->assertStringContainsString    ( 'access_token=abc123'      , $header ) ;
        $this->assertStringContainsString    ( 'Path=/'                   , $header ) ;
        $this->assertStringContainsString    ( 'SameSite=Lax'             , $header ) ;
        $this->assertStringContainsString    ( 'HttpOnly'                 , $header ) ;
        $this->assertStringContainsString    ( 'Secure'                   , $header ) ;
        $this->assertStringContainsString    ( 'Domain=api.example.com'   , $header ) ;
        $this->assertStringNotContainsString ( 'Priority='                , $header ) ;
        $this->assertStringNotContainsString ( 'Partitioned'              , $header ) ;
    }
}
