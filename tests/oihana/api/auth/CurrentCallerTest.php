<?php

namespace tests\oihana\api\auth ;

use oihana\api\auth\CurrentCaller ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

/**
 * The record of who is connected.
 */
#[CoversClass( CurrentCaller::class )]
final class CurrentCallerTest extends TestCase
{
    public function testNobodyIsKnownAtTheStart() :void
    {
        $this->assertNull( new CurrentCaller()->identifier ) ;
    }

    public function testTheAccountOfAnAcceptedTokenIsKept() :void
    {
        $caller = new CurrentCaller() ;

        $this->assertSame( $caller , $caller->identify( 'account-1' ) ) ;
        $this->assertSame( 'account-1' , $caller->identifier ) ;
    }

    public function testAnEmptyIdentifierIsNobody() :void
    {
        $this->assertNull( new CurrentCaller()->identify( 'account-1' )->identify( ''   )->identifier ) ;
        $this->assertNull( new CurrentCaller()->identify( 'account-1' )->identify( null )->identifier ) ;
    }
}
