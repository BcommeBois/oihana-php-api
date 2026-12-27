<?php

namespace tests\oihana\api\auth\m2m ;

use oihana\api\auth\m2m\ServiceCall ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * The record that tells the log of the service accounts which service calls.
 */
#[CoversClass( ServiceCall::class )]
final class ServiceCallTest extends TestCase
{
    public function testANewRecordKnowsNoService() :void
    {
        $call = new ServiceCall() ;

        $this->assertFalse( $call->isKnown() ) ;
        $this->assertNull( $call->key ) ;
        $this->assertNull( $call->name ) ;
        $this->assertFalse( $call->verified ) ;
    }

    public function testAVerifiedServiceIsIdentified() :void
    {
        $call = new ServiceCall()->identify( '1001' , 'fournisseur-exemple' ) ;

        $this->assertTrue( $call->isKnown() ) ;
        $this->assertSame( '1001' , $call->key ) ;
        $this->assertSame( 'fournisseur-exemple' , $call->name ) ;
        $this->assertTrue( $call->verified ) ;
    }

    public function testASuspectedServiceIsNotVerified() :void
    {
        $call = new ServiceCall()->suspect( '1001' ) ;

        $this->assertTrue( $call->isKnown() ) ;
        $this->assertSame( '1001' , $call->key ) ;
        $this->assertNull( $call->name ) ;
        $this->assertFalse( $call->verified ) ;
    }

    public function testTheVerificationReplacesTheSuspicion() :void
    {
        $call = new ServiceCall()->suspect( '1001' )->identify( '2002' , 'autre' ) ;

        $this->assertSame( '2002' , $call->key ) ;
        $this->assertTrue( $call->verified ) ;
    }

    public function testASuspicionNeverOverridesAVerifiedService() :void
    {
        $call = new ServiceCall()->identify( '1001' , 'fournisseur-exemple' )->suspect( '9999' ) ;

        $this->assertSame( '1001' , $call->key ) ;
        $this->assertTrue( $call->verified ) ;
    }

    public function testTheKeyOfAServiceIsGivenOnceItsTokenIsVerified() :void
    {
        $this->assertNull( new ServiceCall()->verifiedKey() ) ;
        $this->assertNull( new ServiceCall()->suspect( '1001' )->verifiedKey() ) ;
        $this->assertSame( '1001' , new ServiceCall()->identify( '1001' , 'fournisseur-exemple' )->verifiedKey() ) ;
    }
}
