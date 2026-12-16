<?php

namespace tests\oihana\api\controllers\auth\traits;

use oihana\api\controllers\auth\traits\UsersProfileCreationTrait;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

/**
 * Named fixture exposing the trait's private `resolveProfileRoleKey()` as
 * public so the test can drive it directly. Cf. the PHPUnit-friendly trait
 * fixture pattern used across the auth trait tests.
 */
class UsersProfileCreationFixture
{
    use UsersProfileCreationTrait { resolveProfileRoleKey as public ; }
}

/**
 * Covers {@see UsersProfileCreationTrait::resolveProfileRoleKey()} — the
 * normalization that recovers the scalar role `_key` whatever shape the
 * profiles model projects `role` in (raw string when the JOIN misses, a Role
 * object, or a one-element list when the JOIN matches).
 */
#[CoversTrait( UsersProfileCreationTrait::class )]
class UsersProfileCreationTraitTest extends TestCase
{
    private function fixture() :UsersProfileCreationFixture
    {
        return new UsersProfileCreationFixture() ;
    }

    public function testReturnsScalarStringUnchanged() :void
    {
        $this->assertSame( 'editor' , $this->fixture()->resolveProfileRoleKey( 'editor' ) ) ;
    }

    public function testReturnsNullForEmptyOrNonString() :void
    {
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( '' ) ) ;
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( null ) ) ;
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( [] ) ) ;
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( 42 ) ) ;
    }

    public function testRecoversKeyFromJoinedObject() :void
    {
        $role = (object) [ '_key' => 'editor' , 'name' => 'Editor' , 'level' => 10 ] ;

        $this->assertSame( 'editor' , $this->fixture()->resolveProfileRoleKey( $role ) ) ;
    }

    public function testRecoversKeyFromOneElementObjectList() :void
    {
        $role = [ (object) [ '_key' => 'editor' , 'name' => 'Editor' ] ] ;

        $this->assertSame( 'editor' , $this->fixture()->resolveProfileRoleKey( $role ) ) ;
    }

    public function testRecoversKeyFromOneElementArrayList() :void
    {
        $role = [ [ '_key' => 'editor' , 'name' => 'Editor' ] ] ;

        $this->assertSame( 'editor' , $this->fixture()->resolveProfileRoleKey( $role ) ) ;
    }

    public function testReturnsNullWhenJoinedShapeHasNoUsableKey() :void
    {
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( (object) [ 'name' => 'Editor' ] ) ) ;
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( [ (object) [ '_key' => '' ] ] ) ) ;
        $this->assertNull( $this->fixture()->resolveProfileRoleKey( [ [ 'name' => 'Editor' ] ] ) ) ;
    }
}
