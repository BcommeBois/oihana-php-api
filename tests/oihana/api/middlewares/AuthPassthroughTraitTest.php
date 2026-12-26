<?php

namespace tests\oihana\api\middlewares;

use oihana\api\middlewares\traits\AuthPassthroughTrait;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Named fixture exposing the trait under test. Declared outside
 * {@see AuthPassthroughTraitTest} so the trait constants can be reached
 * via a regular class reference — PHP 8.2+ forbids `TraitName::CONST`.
 */
class AuthPassthroughFixture
{
    use AuthPassthroughTrait
    {
        initializeAuthPassthrough as public ;
        isAuthEnabled             as public ;
        isPassthrough             as public ;
        matchRoute                as public ;
    }

    public function __construct( array $init = [] )
    {
        $this->initializeAuthPassthrough( $init ) ;
    }
}

#[CoversTrait( AuthPassthroughTrait::class )]
class AuthPassthroughTraitTest extends TestCase
{
    /**
     * Creates a fixture initialised with the given init fragment.
     *
     * Accepts:
     * - {@see AuthPassthroughFixture::AUTH_ENABLED}       (bool)
     * - {@see AuthPassthroughFixture::PASSTHROUGH_ROUTES} (array of strings)
     */
    private function createInstance( array $init = [] ) :AuthPassthroughFixture
    {
        return new AuthPassthroughFixture( $init ) ;
    }

    /**
     * Creates a mock request with a given path, and a method.
     */
    private function createRequest( string $path , string $method = 'GET' ) :\Psr\Http\Message\ServerRequestInterface
    {
        return ( new ServerRequestFactory() )->createServerRequest( $method , $path ) ;
    }

    // =========================================================================
    // isAuthEnabled
    // =========================================================================

    public function testIsAuthEnabledReturnsTrueWhenEnabled() :void
    {
        $instance = $this->createInstance([ AuthPassthroughFixture::AUTH_ENABLED => true ]) ;

        $this->assertTrue( $instance->isAuthEnabled() ) ;
    }

    public function testIsAuthEnabledReturnsFalseWhenDisabled() :void
    {
        $instance = $this->createInstance([ AuthPassthroughFixture::AUTH_ENABLED => false ]) ;

        $this->assertFalse( $instance->isAuthEnabled() ) ;
    }

    public function testIsAuthEnabledReturnsFalseWhenMissing() :void
    {
        $instance = $this->createInstance([]) ;

        $this->assertFalse( $instance->isAuthEnabled() ) ;
    }

    // =========================================================================
    // isPassthrough — integration with matchRoute
    // =========================================================================

    public function testIsPassthroughReturnsTrueForExactMatch() :void
    {
        $instance = $this->createInstance([ AuthPassthroughFixture::PASSTHROUGH_ROUTES => [ '/version' , '/health' ] ]) ;

        $this->assertTrue( $instance->isPassthrough( $this->createRequest( '/version' ) ) ) ;
        $this->assertTrue( $instance->isPassthrough( $this->createRequest( '/health'  ) ) ) ;
    }

    public function testIsPassthroughReturnsFalseForChildPathByDefault() :void
    {
        // Breaking change vs. the legacy str_starts_with behaviour:
        // `/version` MUST NOT let `/version/details` through without an
        // explicit wildcard. This keeps the passthrough list a conservative,
        // security-sensitive surface.
        $instance = $this->createInstance([ AuthPassthroughFixture::PASSTHROUGH_ROUTES => [ '/version' ] ]) ;

        $this->assertFalse( $instance->isPassthrough( $this->createRequest( '/version/details' ) ) ) ;
    }

    public function testIsPassthroughReturnsFalseForNonMatchingRoute() :void
    {
        $instance = $this->createInstance([ AuthPassthroughFixture::PASSTHROUGH_ROUTES => [ '/version' , '/health' ] ]) ;

        $this->assertFalse( $instance->isPassthrough( $this->createRequest( '/roles'    ) ) ) ;
        $this->assertFalse( $instance->isPassthrough( $this->createRequest( '/products' ) ) ) ;
    }

    public function testIsPassthroughReturnsFalseWhenNoPassthroughDefined() :void
    {
        $instance = $this->createInstance([]) ;

        $this->assertFalse( $instance->isPassthrough( $this->createRequest( '/roles' ) ) ) ;
    }

    public function testIsPassthroughWithNamedParameterMatchesOneSegment() :void
    {
        $instance = $this->createInstance([ AuthPassthroughFixture::PASSTHROUGH_ROUTES => [ '/users/:id/public' ] ]) ;

        $this->assertTrue ( $instance->isPassthrough( $this->createRequest( '/users/42/public'      ) ) ) ;
        $this->assertTrue ( $instance->isPassthrough( $this->createRequest( '/users/abc/public'     ) ) ) ;
        $this->assertFalse( $instance->isPassthrough( $this->createRequest( '/users//public'        ) ) ) ;
        $this->assertFalse( $instance->isPassthrough( $this->createRequest( '/users/42/public/edit' ) ) ) ;
    }

    public function testIsPassthroughWithSegmentWildcardMatchesOneSegment() :void
    {
        $instance = $this->createInstance([ AuthPassthroughFixture::PASSTHROUGH_ROUTES => [ '/assets/*' ] ]) ;

        $this->assertTrue ( $instance->isPassthrough( $this->createRequest( '/assets/logo.svg'     ) ) ) ;
        $this->assertFalse( $instance->isPassthrough( $this->createRequest( '/assets/img/logo.svg' ) ) ) ;
    }

    public function testIsPassthroughWithDeepWildcardCrossesSlashes() :void
    {
        $instance = $this->createInstance([ AuthPassthroughFixture::PASSTHROUGH_ROUTES => [ '/assets/**' ] ]) ;

        $this->assertTrue( $instance->isPassthrough( $this->createRequest( '/assets/logo.svg'         ) ) ) ;
        $this->assertTrue( $instance->isPassthrough( $this->createRequest( '/assets/img/logo.svg'     ) ) ) ;
        $this->assertTrue( $instance->isPassthrough( $this->createRequest( '/assets/img/dark/bg.webp' ) ) ) ;
    }

    /**
     * 🚨 The method was never read : an address opened to be read without an account could be changed without one too.
     */
    public function testAnEntryThatNamesItsMethodOpensThatMethodAlone() :void
    {
        $instance = $this->createInstance([ AuthPassthroughFixture::PASSTHROUGH_ROUTES => [ 'GET /settings/interface' , '/login' ] ]) ;

        $this->assertTrue( $instance->isPassthrough( $this->createRequest( '/settings/interface'  ) ) ) ;
        $this->assertTrue( $instance->isPassthrough( $this->createRequest( '/settings/interface/' ) ) ) ;

        foreach ( [ 'PATCH' , 'PUT' , 'POST' , 'DELETE' , 'HEAD' ] as $method )
        {
            $this->assertFalse( $instance->isPassthrough( $this->createRequest( '/settings/interface' , $method ) ) , $method ) ;
            $this->assertTrue ( $instance->isPassthrough( $this->createRequest( '/login'              , $method ) ) , 'an entry without a method covers them all' ) ;
        }
    }

    public function testAMethodThatIsNotGivenMatchesNoPatternThatNamesOne() :void
    {
        $this->assertFalse( $this->createInstance()->matchRoute( 'GET /settings' , '/settings' ) ) ;
    }

    // =========================================================================
    // matchRoute — direct tests
    // =========================================================================

    public function testMatchRouteExact() :void
    {
        $instance = $this->createInstance() ;

        $this->assertTrue ( $instance->matchRoute( '/login'    , '/login'    ) ) ;
        $this->assertFalse( $instance->matchRoute( '/login'    , '/logout'   ) ) ;
        $this->assertFalse( $instance->matchRoute( '/login'    , '/loginx'   ) ) ;
        $this->assertFalse( $instance->matchRoute( '/login'    , '/login/google' ) ) ;
    }

    public function testMatchRouteRootMatchesOnlyRoot() :void
    {
        $instance = $this->createInstance() ;

        $this->assertTrue ( $instance->matchRoute( '/' , '/'      ) ) ;
        $this->assertFalse( $instance->matchRoute( '/' , '/login' ) ) ;
    }

    public function testMatchRouteNormalisesTrailingSlashes() :void
    {
        $instance = $this->createInstance() ;

        $this->assertTrue( $instance->matchRoute( '/login/' , '/login'  ) ) ;
        $this->assertTrue( $instance->matchRoute( '/login'  , '/login/' ) ) ;
        $this->assertTrue( $instance->matchRoute( '/login/' , '/login/' ) ) ;
    }

    public function testMatchRouteNamedParameter() :void
    {
        $instance = $this->createInstance() ;

        $this->assertTrue ( $instance->matchRoute( '/users/:id/sessions' , '/users/42/sessions'   ) ) ;
        $this->assertTrue ( $instance->matchRoute( '/users/:id/sessions' , '/users/abc/sessions'  ) ) ;
        $this->assertTrue ( $instance->matchRoute( '/users/:id/sessions' , '/users/42-99/sessions' ) ) ;
        $this->assertFalse( $instance->matchRoute( '/users/:id/sessions' , '/users//sessions'     ) ) ;
        $this->assertFalse( $instance->matchRoute( '/users/:id/sessions' , '/users/42/sessions/5' ) ) ;
        $this->assertFalse( $instance->matchRoute( '/users/:id/sessions' , '/users/42/public'     ) ) ;
    }

    public function testMatchRouteMultipleNamedParameters() :void
    {
        $instance = $this->createInstance() ;

        $this->assertTrue ( $instance->matchRoute( '/users/:userId/sessions/:sessionId' , '/users/42/sessions/abc' ) ) ;
        $this->assertFalse( $instance->matchRoute( '/users/:userId/sessions/:sessionId' , '/users/42/sessions'     ) ) ;
    }

    public function testMatchRouteSegmentWildcard() :void
    {
        $instance = $this->createInstance() ;

        $this->assertTrue ( $instance->matchRoute( '/assets/*' , '/assets/logo.svg'     ) ) ;
        $this->assertTrue ( $instance->matchRoute( '/assets/*' , '/assets/app.css'      ) ) ;
        $this->assertFalse( $instance->matchRoute( '/assets/*' , '/assets/img/logo.svg' ) ) ;
        $this->assertFalse( $instance->matchRoute( '/assets/*' , '/public/logo.svg'     ) ) ;
        $this->assertFalse( $instance->matchRoute( '/assets/*' , '/assets'              ) ) ;
    }

    public function testMatchRouteDeepWildcard() :void
    {
        $instance = $this->createInstance() ;

        $this->assertTrue ( $instance->matchRoute( '/assets/**' , '/assets/logo.svg'         ) ) ;
        $this->assertTrue ( $instance->matchRoute( '/assets/**' , '/assets/img/logo.svg'     ) ) ;
        $this->assertTrue ( $instance->matchRoute( '/assets/**' , '/assets/img/dark/bg.webp' ) ) ;
        $this->assertFalse( $instance->matchRoute( '/assets/**' , '/public/logo.svg'         ) ) ;
    }

    public function testMatchRouteDeepWildcardWinsOverSegmentWhenBothPresent() :void
    {
        // `/api/**/*.json` is contrived but validates that `**` is substituted
        // before `*`, so the trailing `*` stays segment-scoped.
        $instance = $this->createInstance() ;

        $this->assertTrue( $instance->matchRoute( '/api/**/public' , '/api/v1/users/public' ) ) ;
    }

    public function testMatchRouteEmptyRouteNeverMatches() :void
    {
        $instance = $this->createInstance() ;

        $this->assertFalse( $instance->matchRoute( '' , '/'      ) ) ;
        $this->assertFalse( $instance->matchRoute( '' , '/login' ) ) ;
    }

    public function testMatchRouteRegexSpecialCharactersAreLiteral() :void
    {
        // Dots, parentheses, plus signs etc. must stay literal —
        // preg_quote guarantees this. Named params and wildcards are the
        // only special tokens recognised.
        $instance = $this->createInstance() ;

        $this->assertTrue ( $instance->matchRoute( '/files/report.pdf' , '/files/report.pdf' ) ) ;
        $this->assertFalse( $instance->matchRoute( '/files/report.pdf' , '/files/reportxpdf' ) ) ;
    }
}
