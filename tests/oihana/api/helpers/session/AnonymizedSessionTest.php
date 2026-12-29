<?php

namespace tests\oihana\api\helpers\session ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\auth\Session ;

use function oihana\api\helpers\session\anonymizedSession ;

/**
 * What a session becomes once nothing in it may tell whose it was.
 *
 * @package tests\oihana\api\helpers\session
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\session\anonymizedSession' )]
final class AnonymizedSessionTest extends TestCase
{
    public function testNothingLeftTellsWhoseSessionItWas() :void
    {
        $patch = anonymizedSession( (object)
        [
            Schema::_KEY        => '987' ,
            Schema::CREATED     => '2001-01-01T00:00:00Z' ,
            Schema::IDENTIFIER  => 'sub-1' ,
            Session::CLIENT_ID  => 'the-application' ,
            Session::IP         => '203.0.113.42' ,
            Session::METADATA   => (object) [ 'device' => 'phone' ] ,
            Session::TOKEN_HASH => 'the-hash-of-a-token' ,
            Session::USER_AGENT => 'Mozilla/5.0' ,
            Session::USER_ID    => '42' ,
        ]) ;

        $this->assertEquals
        (
            [
                Schema::IDENTIFIER  => null ,
                Session::IP         => '203.0.113.0' ,
                Session::METADATA   => (object) [] ,
                Session::TOKEN_HASH => null ,
                Session::USER_AGENT => null ,
                Session::USER_ID    => null ,
            ] ,
            $patch
        ) ;
    }

    /**
     * The nulls are in the patch even for a session that has nothing to lose : they are what the store has to receive.
     *
     * @return void
     */
    public function testASessionWithoutAnythingAnswersTheSameAttributes() :void
    {
        $patch = anonymizedSession( (object) [] ) ;

        $this->assertSame
        (
            [ Schema::IDENTIFIER , Session::IP , Session::METADATA , Session::TOKEN_HASH , Session::USER_AGENT , Session::USER_ID ] ,
            array_keys( $patch )
        ) ;

        $this->assertNull( $patch[ Session::IP ] ) ;
    }
}
