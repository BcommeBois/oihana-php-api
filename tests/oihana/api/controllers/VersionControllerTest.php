<?php

namespace tests\oihana\api\controllers ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use oihana\api\controllers\VersionController ;

/**
 * The version of the API, answered as it was given.
 *
 * @package tests\oihana\api\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( VersionController::class )]
final class VersionControllerTest extends TestCase
{
    public function testTheVersionGivenIsAnswered() :void
    {
        $this->assertSame( '1.2.3' , $this->answered( '1.2.3' ) ) ;
    }

    public function testNoVersionAnswersNull() :void
    {
        $this->assertNull( $this->answered( null ) ) ;
    }

    private function answered( ?string $version ) :mixed
    {
        $response = new VersionController( ControllerContainer::create() , $version )->get
        (
            new ServerRequestFactory()->createServerRequest( 'GET' , '/version' ) ,
            new Response()
        ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 200 , $response->getStatusCode() ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;
        $this->assertIsArray( $body ) ;

        return $body[ 'result' ] ?? null ;
    }
}
