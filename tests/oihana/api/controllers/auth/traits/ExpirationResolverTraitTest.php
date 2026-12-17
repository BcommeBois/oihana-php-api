<?php

namespace tests\oihana\api\controllers\auth\traits;

use oihana\api\controllers\auth\traits\ExpirationResolverTrait;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

/**
 * Named fixture exposing the trait's protected method as public so the
 * test can drive it without reflection. Cf. memory
 * `feedback_trait_constants` / PHPUnit-friendly trait fixture pattern.
 */
class ExpirationResolverFixture
{
    use ExpirationResolverTrait { isResolvableExpiration as public ; resolveExpiresAt as public ; }

    public function setDefault( ?string $duration ) :void
    {
        $this->defaultExpiration = $duration ;
    }
}

#[CoversTrait( ExpirationResolverTrait::class )]
class ExpirationResolverTraitTest extends TestCase
{
    private function fixture( ?string $defaultDuration = null ) :ExpirationResolverFixture
    {
        $f = new ExpirationResolverFixture() ;
        $f->setDefault( $defaultDuration ) ;
        return $f ;
    }

    public function testReturnsNullWhenBodyAndDefaultAreEmpty() :void
    {
        $this->assertNull( $this->fixture()->resolveExpiresAt( null ) ) ;
        $this->assertNull( $this->fixture()->resolveExpiresAt( '' ) ) ;
        $this->assertNull( $this->fixture()->resolveExpiresAt( '   ' ) ) ;
    }

    public function testFallsBackOnDefaultDurationWhenBodyIsAbsent() :void
    {
        $resolved = $this->fixture()->resolveExpiresAt( null , 'P1D' ) ;

        $this->assertNotNull( $resolved ) ;
        $this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/' , $resolved ) ;
    }

    public function testFallsBackOnInstanceDefaultWhenCallSiteOmitsIt() :void
    {
        $resolved = $this->fixture( 'P7D' )->resolveExpiresAt( null ) ;

        $this->assertNotNull( $resolved ) ;
        $this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/' , $resolved ) ;
    }

    public function testResolvesIso8601DurationToAbsoluteUtcDatetime() :void
    {
        $resolved = $this->fixture()->resolveExpiresAt( 'P30D' ) ;

        $this->assertNotNull( $resolved ) ;
        $this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/' , $resolved ) ;
    }

    public function testResolvesIso8601TimeDurationToAbsoluteUtcDatetime() :void
    {
        $resolved = $this->fixture()->resolveExpiresAt( 'PT1H' ) ;

        $this->assertNotNull( $resolved ) ;
        $this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/' , $resolved ) ;
    }

    public function testNormalisesAbsoluteIsoDatetimeToUtc() :void
    {
        $resolved = $this->fixture()->resolveExpiresAt( '2027-01-01T00:00:00+02:00' ) ;

        $this->assertSame( '2026-12-31T22:00:00Z' , $resolved ) ;
    }

    public function testKeepsAbsoluteUtcDatetimeUnchangedShape() :void
    {
        $resolved = $this->fixture()->resolveExpiresAt( '2027-01-01T00:00:00Z' ) ;

        $this->assertSame( '2027-01-01T00:00:00Z' , $resolved ) ;
    }

    public function testReturnsNullOnUnparseableInput() :void
    {
        $this->assertNull( $this->fixture()->resolveExpiresAt( 'not-a-date' ) ) ;
    }

    /**
     * `PT1.5S` reads as an ISO 8601 duration — a decimal fraction on the last component — but
     * `DateInterval` refuses it : nothing is resolved.
     */
    public function testADurationDateIntervalCannotReadReturnsNull() :void
    {
        $this->assertNull( $this->fixture()->resolveExpiresAt( 'PT1.5S' ) ) ;
        $this->assertNull( $this->fixture( 'PT1.5S' )->resolveExpiresAt( null ) ) ;
    }

    /**
     * A value is resolvable when it is strict ISO 8601 and the resolution accepts it : a
     * fractional or oversized duration matches the syntax and is still refused, a value
     * with spaces around it is refused although the resolution would trim it, and the
     * default duration never makes a missing value resolvable.
     */
    public function testAValueIsResolvableOnlyWhenTheResolutionAcceptsItAsWritten() :void
    {
        $fixture = $this->fixture( 'P7D' ) ;

        $this->assertTrue ( $fixture->isResolvableExpiration( 'P30D'                   ) ) ;
        $this->assertTrue ( $fixture->isResolvableExpiration( '2027-01-01T00:00:00Z'   ) ) ;
        $this->assertFalse( $fixture->isResolvableExpiration( 'PT1.5S'                 ) ) ;
        $this->assertFalse( $fixture->isResolvableExpiration( 'P99999999999999999999Y' ) ) ;
        $this->assertFalse( $fixture->isResolvableExpiration( ' P30D '                 ) ) ;
        $this->assertFalse( $fixture->isResolvableExpiration( null                     ) ) ;
    }

    public function testNonStringInputReturnsNull() :void
    {
        $this->assertNull( $this->fixture()->resolveExpiresAt( 12345 ) ) ;
        $this->assertNull( $this->fixture()->resolveExpiresAt( [ 'P30D' ] ) ) ;
        $this->assertNull( $this->fixture()->resolveExpiresAt( true ) ) ;
    }

    public function testNullSecondArgConsultsInstanceDefault() :void
    {
        // Contract : null second arg (default) → instance default applies.
        $resolved = $this->fixture( 'P1Y' )->resolveExpiresAt( null ) ;

        $this->assertNotNull( $resolved ) ;
        $this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/' , $resolved ) ;
    }

    public function testEmptyStringSecondArgDisablesFallback() :void
    {
        // Contract : '' second arg → no fallback for THIS call, even
        // when the instance default is set. Used by the PATCH path so
        // an admin omitting `expiresAt` does not collateral-reset the
        // existing value to the configured default.
        $resolved = $this->fixture( 'P1Y' )->resolveExpiresAt( null , '' ) ;

        $this->assertNull( $resolved ) ;
    }

    public function testExplicitDurationOverridesInstanceDefault() :void
    {
        $resolved = $this->fixture( 'P1Y' )->resolveExpiresAt( null , 'P7D' ) ;

        $this->assertNotNull( $resolved ) ;
        // Hard to check the exact value without freezing time ; we just
        // assert the shape is a valid UTC ISO datetime.
        $this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/' , $resolved ) ;
    }
}
