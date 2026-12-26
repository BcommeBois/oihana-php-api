<?php

namespace tests\oihana\api\helpers\listeners ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use function oihana\api\helpers\listeners\needsWriteListeners ;

/**
 * Tests for {@see needsWriteListeners()}.
 *
 * The rule decides on which requests `api/main.php` wires the write listeners
 * of `definitions/eagers.php` : every request that may write — an unsafe method,
 * or a passthrough route whatever its method — and none of the reads a token
 * authenticates.
 */
#[CoversFunction( 'oihana\\api\\helpers\\listeners\\needsWriteListeners' )]
class NeedsWriteListenersTest extends TestCase
{
    private const array PASSTHROUGH = [ '/' , '/version' , '/login' , '/callback' , '/logout' , '/me/email/confirm' , '/invitations/validate' ] ;

    public function testAWriteAlwaysGetsTheListeners() :void
    {
        foreach ( [ [ 'POST' , '/roles' ] , [ 'PATCH' , '/users/42' ] , [ 'PUT' , '/products/1' ] , [ 'DELETE' , '/products/1' ] , [ 'post' , '/roles' ] ] as [ $method , $path ] )
        {
            $this->assertTrue( needsWriteListeners( $method , $path , self::PASSTHROUGH ) , "$method $path" ) ;
        }
    }

    public function testAReadOnATokenRouteGetsNone() :void
    {
        foreach ( [ [ 'GET' , '/me' ] , [ 'GET' , '/statistics/sellers/summary' ] , [ 'GET' , '/customers/42' ] , [ 'HEAD' , '/me' ] , [ 'OPTIONS' , '/roles' ] ] as [ $method , $path ] )
        {
            $this->assertFalse( needsWriteListeners( $method , $path , self::PASSTHROUGH ) , "$method $path" ) ;
        }
    }

    /**
     * 🔑 The few `GET` routes that write are all passthrough routes : they keep
     * exactly the start-up they had.
     */
    public function testAPassthroughRouteGetsThemWhateverItsMethod() :void
    {
        foreach ( [ '/callback' , '/logout' , '/me/email/confirm' , '/invitations/validate' , '/logout/' ] as $path )
        {
            $this->assertTrue( needsWriteListeners( 'GET' , $path , self::PASSTHROUGH ) , $path ) ;
        }
    }

    /**
     * A passthrough route that names its method is read as the authentication reads it.
     */
    public function testAPassthroughRouteMayNameItsMethod() :void
    {
        $this->assertTrue ( needsWriteListeners( 'GET' , '/callback' , [ 'GET /callback'  ] ) ) ;
        $this->assertFalse( needsWriteListeners( 'GET' , '/callback' , [ 'POST /callback' ] ) ) ;
    }

    public function testWithoutPassthroughRoutesTheMethodAloneDecides() :void
    {
        $this->assertTrue ( needsWriteListeners( 'DELETE' , '/callback' , [] ) ) ;
        $this->assertFalse( needsWriteListeners( 'GET'    , '/callback' , [] ) ) ;
        $this->assertFalse( needsWriteListeners( 'GET'    , '/callback' , [ null , 42 , '' ] ) , 'only strings are patterns' ) ;
    }
}
