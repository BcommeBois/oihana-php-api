<?php

namespace tests\oihana\api\helpers\zitadel ;

use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\zitadel\zitadelStateIsActive ;
use function oihana\api\helpers\zitadel\zitadelStateIsDisabled ;

/**
 * Unit coverage for the Zitadel user-state predicates.
 *
 * The states are matched on the `_<TOKEN>` boundary so the lookalike
 * `USER_STATE_INACTIVE` is never mistaken for `USER_STATE_ACTIVE` — the
 * regression the naive `str_contains( $state , 'ACTIVE' )` would introduce.
 */
class ZitadelStateHelpersTest extends TestCase
{
    public function testActiveStateIsActive() :void
    {
        $this->assertTrue( zitadelStateIsActive( 'USER_STATE_ACTIVE' ) ) ;
        $this->assertTrue( zitadelStateIsActive( 'ACTIVE' ) ) ;
        $this->assertTrue( zitadelStateIsActive( 'active' ) ) ;
    }

    public function testInactiveIsNotMistakenForActive() :void
    {
        $this->assertFalse( zitadelStateIsActive( 'USER_STATE_INACTIVE' ) ) ;
        $this->assertFalse( zitadelStateIsActive( 'INACTIVE' ) ) ;
    }

    public function testNonActiveStatesAreNotActive() :void
    {
        $this->assertFalse( zitadelStateIsActive( 'USER_STATE_INITIAL' ) ) ;
        $this->assertFalse( zitadelStateIsActive( 'USER_STATE_LOCKED' ) ) ;
        $this->assertFalse( zitadelStateIsActive( '' ) ) ;
        $this->assertFalse( zitadelStateIsActive( null ) ) ;
    }

    public function testDisabledStatesAreDisabled() :void
    {
        $this->assertTrue( zitadelStateIsDisabled( 'USER_STATE_LOCKED' ) ) ;
        $this->assertTrue( zitadelStateIsDisabled( 'USER_STATE_INACTIVE' ) ) ;
        $this->assertTrue( zitadelStateIsDisabled( 'USER_STATE_DELETED' ) ) ;
        $this->assertTrue( zitadelStateIsDisabled( 'USER_STATE_SUSPEND' ) ) ;
        $this->assertTrue( zitadelStateIsDisabled( 'locked' ) ) ;
    }

    public function testRecoverableAndActiveStatesAreNotDisabled() :void
    {
        // ACTIVE can log in ; INITIAL recovers once the password is set —
        // neither must be reported as disabled.
        $this->assertFalse( zitadelStateIsDisabled( 'USER_STATE_ACTIVE' ) ) ;
        $this->assertFalse( zitadelStateIsDisabled( 'USER_STATE_INITIAL' ) ) ;
        $this->assertFalse( zitadelStateIsDisabled( '' ) ) ;
        $this->assertFalse( zitadelStateIsDisabled( null ) ) ;
    }

    public function testStatesAreEitherActiveOrDisabledButNeverBoth() :void
    {
        foreach( [ 'USER_STATE_ACTIVE' , 'USER_STATE_INACTIVE' , 'USER_STATE_LOCKED' , 'USER_STATE_INITIAL' ] as $state )
        {
            $this->assertFalse
            (
                zitadelStateIsActive( $state ) && zitadelStateIsDisabled( $state ) ,
                "State $state must not be both active and disabled"
            ) ;
        }
    }
}
