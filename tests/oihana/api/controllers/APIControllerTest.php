<?php

namespace tests\oihana\api\controllers ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use org\schema\WebAPI ;

use oihana\api\controllers\APIController ;

/**
 * The description of the API, given as a `WebAPI`, an array, or a container entry.
 *
 * @package tests\oihana\api\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( APIController::class )]
final class APIControllerTest extends TestCase
{
    public function testAWebApiIsKeptAsItIs() :void
    {
        $definition = new WebAPI( [ 'name' => 'Inventory API' ] ) ;

        $this->assertSame( $definition , new APIController( ControllerContainer::create() , $definition )->definition ) ;
    }

    public function testAnArrayBecomesAWebApi() :void
    {
        $controller = new APIController( ControllerContainer::create() , [ 'name' => 'Inventory API' ] ) ;

        $this->assertInstanceOf( WebAPI::class , $controller->definition ) ;
        $this->assertSame( 'Inventory API' , $controller->definition->name ) ;
    }

    public function testAContainerEntryIsResolved() :void
    {
        $controller = new APIController( ControllerContainer::create( [ 'api:definition' => [ 'name' => 'Inventory API' ] ] ) , 'api:definition' ) ;

        $this->assertInstanceOf( WebAPI::class , $controller->definition ) ;
        $this->assertSame( 'Inventory API' , $controller->definition->name ) ;
    }

    public function testAnUnknownEntryLeavesNoDefinition() :void
    {
        $this->assertNull( new APIController( ControllerContainer::create() , 'api:definition' )->definition ) ;
    }

    public function testNoDefinitionLeavesNone() :void
    {
        $this->assertNull( new APIController( ControllerContainer::create() )->definition ) ;
    }

    public function testTheDefinitionIsAnswered() :void
    {
        $response = new APIController( ControllerContainer::create() , [ 'name' => 'Inventory API' ] )->get
        (
            new ServerRequestFactory()->createServerRequest( 'GET' , '/' ) ,
            new Response()
        ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertSame( 'Inventory API' , $body[ 'result' ][ 'name' ] ?? null ) ;
    }
}
