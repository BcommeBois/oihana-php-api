<?php

namespace tests\oihana\api\commands\tests\auth ;

use oihana\api\commands\tests\auth\AuthTestServiceProbeCommand ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use ReflectionClass ;

/**
 * Tests which routes the probe of the services leaves aside : those read without a token refuse no one.
 */
#[CoversClass( AuthTestServiceProbeCommand::class )]
final class AuthTestServiceProbeCommandTest extends TestCase
{
    public function testARouteReadWithoutATokenIsLeftAsideForItsMethodAlone() :void
    {
        $reflection = new ReflectionClass( AuthTestServiceProbeCommand::class ) ;
        $command    = $reflection->newInstanceWithoutConstructor() ;

        $command->passthroughPrefixes = [ '/' , '/version' , 'GET /settings' ] ;

        $aside = fn( string $method , string $path ) :mixed => $reflection->getMethod( 'isM2MIncompatible' )->invoke( $command , $path , $method ) ;

        $this->assertTrue ( $aside( 'GET'   , '/'         ) ) ;
        $this->assertTrue ( $aside( 'GET'   , '/version'  ) ) ;
        $this->assertTrue ( $aside( 'GET'   , '/settings' ) ) ;
        $this->assertFalse( $aside( 'PATCH' , '/settings' ) ) ;
        $this->assertFalse( $aside( 'GET'   , '/shops'    ) ) ;
    }
}
