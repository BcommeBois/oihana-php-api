<?php

namespace tests\oihana\api\medias\controllers ;

use oihana\api\medias\controllers\MediasController ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Response as SlimResponse ;

/**
 * Tests of the bounds of a search of {@see MediasController} : the lists and the count refuse the same.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerSearchTest extends MediasControllerTestCase
{
    /**
     * Asks a method of the controller for a search.
     *
     * @return array{0: int, 1: mixed} The status, and the reason of a refusal.
     */
    private function search( string $method , mixed $search ) :array
    {
        $request  = $this->request( 'GET' , '/medias' )->withQueryParams( [ 'search' => $search ] ) ;
        $response = $this->controller( [ 'catalogue.posters' ] )->{ $method }( $request , new SlimResponse() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        return [ $response->getStatusCode() , is_array( $body ) ? $body[ 'reason' ] ?? null : null ] ;
    }

    public function testASearchTooLongIsRefusedByTheListsAndTheCount() :void
    {
        foreach ( [ 'list' , 'count' , 'trash' ] as $method )
        {
            $this->assertSame( [ 422 , 'search' ] , $this->search( $method , str_repeat( 'é' , 101 ) ) , $method ) ;
            $this->assertSame( [ 422 , 'search' ] , $this->search( $method , "\xFF" )                 , $method ) ;
        }
    }

    public function testTheLongestSearchIsAsked() :void
    {
        foreach ( [ 'list' , 'count' , 'trash' ] as $method )
        {
            $this->assertNotSame( 422 , $this->search( $method , str_repeat( 'é' , 100 ) )[ 0 ] , $method ) ;
        }
    }
}
