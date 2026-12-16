<?php

namespace tests\oihana\api\helpers\payload ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\TestCase ;

use oihana\arango\enums\Arango ;

use function oihana\api\helpers\payload\routeArgument ;

/**
 * A placeholder of the route, read from the init handed to a model.
 *
 * @package tests\oihana\api\helpers\payload
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\api\helpers\payload\routeArgument' )]
final class RouteArgumentTest extends TestCase
{
    public function testAStringPlaceholderIsReadAsItIs() :void
    {
        $this->assertSame( '4821' , routeArgument( [ Arango::ARGS => [ 'customerId' => '4821' ] ] , 'customerId' ) ) ;
    }

    public function testAnIntegerPlaceholderIsReadAsAString() :void
    {
        $this->assertSame( '4821' , routeArgument( [ Arango::ARGS => [ 'customerId' => 4821 ] ] , 'customerId' ) ) ;
    }

    public function testAMissingPlaceholderGivesNull() :void
    {
        $this->assertNull( routeArgument( [ Arango::ARGS => [ 'orderId' => '9' ] ] , 'customerId' ) ) ;
    }

    public function testNoArgumentsGivesNull() :void
    {
        $this->assertNull( routeArgument( [] , 'customerId' ) ) ;
    }

    public function testArgumentsThatAreNotAListGiveNull() :void
    {
        $this->assertNull( routeArgument( [ Arango::ARGS => 'customerId' ] , 'customerId' ) ) ;
    }

    public function testAPlaceholderThatIsNotAScalarGivesNull() :void
    {
        $this->assertNull( routeArgument( [ Arango::ARGS => [ 'customerId' => [ '4821' ] ] ] , 'customerId' ) ) ;
    }
}
