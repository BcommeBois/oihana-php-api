<?php

namespace tests\oihana\api\controllers\auth\traits ;

use InvalidArgumentException ;

use oihana\api\controllers\auth\traits\DeviceMemoryTrait ;
use oihana\api\controllers\CallbackController ;
use oihana\api\middlewares\CheckJwtAuthentication ;
use oihana\zitadel\DeviceMemory ;

use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\TestWith ;
use PHPUnit\Framework\TestCase ;

use ReflectionProperty ;
use stdClass ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * Tests of {@see DeviceMemoryTrait}, through the two classes that create a session : the one that signs a browser in, and the one
 * that opens the session of an application.
 *
 * @package tests\oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( DeviceMemoryTrait::class )]
final class DeviceMemoryTraitTest extends TestCase
{
    /**
     * Returns the memory a class was given.
     */
    private static function memoryOf( object $host ) :mixed
    {
        return new ReflectionProperty( $host , 'deviceMemory' )->getValue( $host ) ;
    }

    /**
     * @param class-string<CallbackController|CheckJwtAuthentication> $class
     */
    #[TestWith([ CallbackController::class     ])]
    #[TestWith([ CheckJwtAuthentication::class ])]
    public function testTheMemoryIsAnInstanceOrAService( string $class ) :void
    {
        $memory    = $this->createStub( DeviceMemory::class ) ;
        $container = ControllerContainer::create( [ DeviceMemory::class => $memory ] ) ;

        $this->assertSame( $memory , self::memoryOf( new $class( $container , [ $class::DEVICE_MEMORY => $memory ] ) ) ) ;
        $this->assertSame( $memory , self::memoryOf( new $class( $container , [ $class::DEVICE_MEMORY => DeviceMemory::class ] ) ) ) ;
        $this->assertNull( self::memoryOf( new $class( $container ) ) ) ;
    }

    public function testAnythingElseIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new CallbackController( ControllerContainer::create() , [ CallbackController::DEVICE_MEMORY => new stdClass() ] ) ;
    }
}
