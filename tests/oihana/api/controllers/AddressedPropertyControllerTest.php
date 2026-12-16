<?php

namespace tests\oihana\api\controllers ;

use ReflectionClass ;
use ReflectionException ;
use ReflectionMethod ;
use stdClass ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use oihana\api\controllers\AddressedPropertyController ;
use oihana\exceptions\http\Error404 ;

/**
 * A property read through a document that must exist : no document, no property — a `404`.
 *
 * @package tests\oihana\api\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( AddressedPropertyController::class )]
final class AddressedPropertyControllerTest extends TestCase
{
    /**
     * @throws ReflectionException
     */
    public function testAFoundDocumentPassesThrough() :void
    {
        $document = new stdClass() ;
        $result   = $document ;

        $this->afterModelCall( $result ) ;

        $this->assertSame( $document , $result ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testNoDocumentIsNotFound() :void
    {
        $result = null ;

        $this->expectException( Error404::class ) ;

        $this->afterModelCall( $result ) ;
    }

    /**
     * @throws ReflectionException
     */
    private function afterModelCall( mixed &$result ) :void
    {
        $controller = new ReflectionClass( AddressedPropertyController::class )->newInstanceWithoutConstructor() ;
        $init       = [] ;

        $method = new ReflectionMethod( $controller , 'afterModelCall' ) ;
        $method->invokeArgs( $controller , [ null , &$init , &$result ] ) ;
    }
}
