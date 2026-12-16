<?php

namespace tests\oihana\api\helpers\routing ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\routing\matchPathPattern ;

/**
 * Unit coverage for {@see \oihana\api\helpers\routing\matchPathPattern()}.
 *
 * The auth passthrough list and the rate limiter both read their paths through this function.
 * The case that matters most is the root : a prefix reading of `/` covers every path of the API.
 */
class MatchPathPatternTest extends TestCase
{
    public function testADeepWildcardCrossesSlashes() :void
    {
        $this->assertTrue ( matchPathPattern( '/webhooks/**' , '/webhooks/zitadel/password-changed' ) ) ;
        $this->assertFalse( matchPathPattern( '/webhooks/**' , '/users/42' ) ) ;
    }

    public function testANamedParameterMatchesOneSegment() :void
    {
        $this->assertTrue ( matchPathPattern( '/users/:id/sessions' , '/users/42/sessions'   ) ) ;
        $this->assertFalse( matchPathPattern( '/users/:id/sessions' , '/users//sessions'     ) ) ;
        $this->assertFalse( matchPathPattern( '/users/:id/sessions' , '/users/42/sessions/5' ) ) ;
    }

    public function testAnEmptyPatternNeverMatches() :void
    {
        $this->assertFalse( matchPathPattern( '' , '/'      ) ) ;
        $this->assertFalse( matchPathPattern( '' , '/login' ) ) ;
    }

    public function testAPlainPatternIsExactNeverAPrefix() :void
    {
        $this->assertTrue ( matchPathPattern( '/password-reset' , '/password-reset'          ) ) ;
        $this->assertFalse( matchPathPattern( '/password-reset' , '/password-reset/validate' ) ) ;
        $this->assertFalse( matchPathPattern( '/login'          , '/loginx'                  ) ) ;
    }

    public function testASegmentWildcardMatchesOneSegment() :void
    {
        $this->assertTrue ( matchPathPattern( '/assets/*' , '/assets/logo.svg'     ) ) ;
        $this->assertFalse( matchPathPattern( '/assets/*' , '/assets/img/logo.svg' ) ) ;
    }

    public function testRegexCharactersStayLiteral() :void
    {
        $this->assertTrue ( matchPathPattern( '/v1.0/items' , '/v1.0/items' ) ) ;
        $this->assertFalse( matchPathPattern( '/v1.0/items' , '/v1x0/items' ) ) ;
    }

    public function testTheRootMatchesOnlyTheRoot() :void
    {
        $this->assertTrue ( matchPathPattern( '/' , '/'         ) ) ;
        $this->assertFalse( matchPathPattern( '/' , '/products' ) ) ;
        $this->assertFalse( matchPathPattern( '/' , '/audit'    ) ) ;
    }

    public function testTrailingSlashesAreIgnoredOnBothSides() :void
    {
        $this->assertTrue( matchPathPattern( '/login/' , '/login'  ) ) ;
        $this->assertTrue( matchPathPattern( '/login'  , '/login/' ) ) ;
    }
}
