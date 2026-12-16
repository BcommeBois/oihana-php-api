<?php

namespace tests\oihana\api\commands\auth\traits;

use oihana\api\commands\auth\traits\AuthSeedTrait;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;
use ReflectionException;
use ReflectionMethod;
use stdClass;

/**
 * Covers the system-flags patch logic of {@see AuthSeedTrait::resolveRoleFlagsPatch}.
 *
 * The trait method itself is private; we expose it via reflection rather
 * than going through a full importRoles run, which would require a live
 * ArangoDB connection. The behaviour we want to lock in is small and
 * pure: given a seed entry and a stored document, decide which of the
 * three flags need to be (re-)written.
 */
#[CoversTrait( AuthSeedTrait::class )]
final class AuthSeedTraitFlagsTest extends TestCase
{
    private object $consumer ;
    private ReflectionMethod $resolve ;

    /**
     * @throws ReflectionException
     */
    protected function setUp() :void
    {
        // Anonymous consumer of the trait — no other dependency needed
        // because the resolver is a pure function of its three arguments.
        $this->consumer = new class
        {
            use AuthSeedTrait ;
        } ;

        $this->resolve = new ReflectionMethod( $this->consumer , 'resolveRoleFlagsPatch' ) ;
    }

    private function existing( ?bool $system , ?bool $protected , ?bool $default ) :stdClass
    {
        $doc = new stdClass() ;
        $doc->system    = $system    ;
        $doc->protected = $protected ;
        $doc->default   = $default   ;
        return $doc ;
    }

    /**
     * @param array $seedRole
     * @param stdClass $existing
     * @param bool $force
     * @return array
     * @throws ReflectionException
     */
    private function call( array $seedRole , stdClass $existing , bool $force ) :array
    {
        return $this->resolve->invoke( $this->consumer , $seedRole , $existing , $force ) ;
    }

    // -------------------------------------------------------------------
    // Default mode (β — preserve runtime)
    // -------------------------------------------------------------------

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDefaultModePreservesAllSetFlags() :void
    {
        // Stored doc has every flag set explicitly — none should be
        // touched even if the seed disagrees.
        $seed     = [ 'system' => true , 'protected' => true , 'default' => true  ] ;
        $existing = $this->existing( false , false , false ) ;

        $this->assertSame( [] , $this->call( $seed , $existing , false ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDefaultModeFillsMissingFlagOnly() :void
    {
        // `default` is missing from the stored doc → seed value writes it.
        // `system` and `protected` are already present → preserved.
        $seed     = [ 'system' => true , 'protected' => true , 'default' => true ] ;
        $existing = $this->existing( false , false , null ) ;

        $patch = $this->call( $seed , $existing , false ) ;

        $this->assertSame( [ 'default' => true ] , $patch ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDefaultModeMaterialisesMissingFlagsEvenAsFalse() :void
    {
        // All flags are missing in storage and the seed says false. The
        // runtime behaviour of `null` and `false` is equivalent thanks to
        // `?? false` callers, but we still write the explicit `false` so
        // the document matches the schema and direct Arango reads are
        // self-explanatory.
        $seed     = [ 'system' => false , 'protected' => false , 'default' => false ] ;
        $existing = $this->existing( null , null , null ) ;

        $patch = $this->call( $seed , $existing , false ) ;

        $this->assertSame
        (
            [ 'system' => false , 'protected' => false , 'default' => false ] ,
            $patch
        ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDefaultModeFillsMissingFlagsAcrossThree() :void
    {
        // All three flags missing AND seed wants them all true → all written.
        $seed     = [ 'system' => true , 'protected' => true , 'default' => true ] ;
        $existing = $this->existing( null , null , null ) ;

        $patch = $this->call( $seed , $existing , false ) ;

        $this->assertSame
        (
            [ 'system' => true , 'protected' => true , 'default' => true ] ,
            $patch
        ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDefaultModeMaterialisesMissingFlagsWhenSeedFlagsAbsent() :void
    {
        // A bare seed entry implies false for every system flag. Same
        // reasoning as the previous case — storage gets the explicit
        // values so the schema is fully populated.
        $seed     = [] ;
        $existing = $this->existing( null , null , null ) ;

        $patch = $this->call( $seed , $existing , false ) ;

        $this->assertSame
        (
            [ 'system' => false , 'protected' => false , 'default' => false ] ,
            $patch
        ) ;
    }

    // -------------------------------------------------------------------
    // Force mode (γ — --force-flags)
    // -------------------------------------------------------------------

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testForceModeRewritesAllDivergentFlags() :void
    {
        $seed     = [ 'system' => true , 'protected' => true , 'default' => true ] ;
        $existing = $this->existing( false , false , false ) ;

        $patch = $this->call( $seed , $existing , true ) ;

        $this->assertSame
        (
            [ 'system' => true , 'protected' => true , 'default' => true ] ,
            $patch
        ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testForceModeSkipsFlagsAlreadyMatchingSeed() :void
    {
        // `system` already true in storage AND in seed → no write needed.
        // `protected` already false in storage AND in seed → no write.
        // `default` true in storage but seed says false → must rewrite.
        $seed     = [ 'system' => true , 'protected' => false , 'default' => false ] ;
        $existing = $this->existing( true , false , true ) ;

        $patch = $this->call( $seed , $existing , true ) ;

        $this->assertSame( [ 'default' => false ] , $patch ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testForceModeReturnsEmptyWhenSeedFullyMatchesStorage() :void
    {
        $seed     = [ 'system' => true , 'protected' => true , 'default' => false ] ;
        $existing = $this->existing( true , true , false ) ;

        $this->assertSame( [] , $this->call( $seed , $existing , true ) ) ;
    }

    // -------------------------------------------------------------------
    // Identifier patch (fill-if-missing only)
    // -------------------------------------------------------------------

    /**
     * @param string $roleName
     * @param object $existing
     * @return array
     * @throws ReflectionException
     */
    private function callIdentifier( string $roleName , object $existing ) :array
    {
        $resolve = new ReflectionMethod( $this->consumer , 'resolveRoleIdentifierPatch' ) ;
        return $resolve->invoke( $this->consumer , $roleName , $existing ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testIdentifierPatchFillsMissingValue() :void
    {
        $existing = new stdClass() ;
        // identifier is absent / null
        $this->assertSame( [ 'identifier' => 'guest' ] , $this->callIdentifier( 'guest' , $existing ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testIdentifierPatchFillsExplicitNull() :void
    {
        $existing             = new stdClass() ;
        $existing->identifier = null ;
        $this->assertSame( [ 'identifier' => 'admin' ] , $this->callIdentifier( 'admin' , $existing ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testIdentifierPatchFillsEmptyString() :void
    {
        $existing             = new stdClass() ;
        $existing->identifier = '' ;
        $this->assertSame( [ 'identifier' => 'admin' ] , $this->callIdentifier( 'admin' , $existing ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testIdentifierPatchPreservesNameValue() :void
    {
        $existing             = new stdClass() ;
        $existing->identifier = 'guest' ;
        // already pinned to the seeded convention — nothing to do
        $this->assertSame( [] , $this->callIdentifier( 'guest' , $existing ) ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testIdentifierPatchPreservesAnyExistingValue() :void
    {
        $existing             = new stdClass() ;
        $existing->identifier = 'role_72488841' ;
        // role had been migrated by a previous code path — never overwrite,
        // Casbin / Zitadel still reference this exact value.
        $this->assertSame( [] , $this->callIdentifier( 'guest' , $existing ) ) ;
    }
}
