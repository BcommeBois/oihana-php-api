<?php

namespace tests\oihana\api\medias\controllers ;

use oihana\api\medias\controllers\MediasController ;
use oihana\arango\models\Documents ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use ReflectionObject ;

use xyz\oihana\schema\medias\ImageObject ;

/**
 * Tests of what the records of {@see MediasController} tell of their publication : `publication`, in the lists, in the
 * trash and in a record read alone.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerPublicationTest extends MediasControllerTestCase
{
    /**
     * Calls a method of the controller, and returns the result of the answer.
     *
     * @param string       $method The method, `get`, `list` or `trash`.
     * @param ImageObject  $media  The media the model finds.
     *
     * @return array<mixed>
     */
    private function answer( string $method , ImageObject $media ) :array
    {
        $controller = $this->controller( [ 'catalogue.posters' , 'manage.posters' ] ) ;
        $medias     = $this->createStub( Documents::class ) ;

        $medias->mock = false ;
        $medias->method( 'foundRows' )->willReturn( 1 ) ;
        $medias->method( 'get'       )->willReturn( $media ) ;
        $medias->method( 'list'      )->willReturn( [ $media ] ) ;

        new ReflectionObject( $controller )->getProperty( 'model' )->setValue( $controller , $medias ) ;

        $response = $controller->{ $method }( $this->request( 'GET' , '/medias' ) , $this->response() , $method === 'get' ? [ 'id' => '100042' ] : [] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 200 , $response->getStatusCode() , (string) $response->getBody() ) ;

        $result = self::json( $response )[ 'result' ] ?? null ;
        $result = $method === 'get' ? $result : ( is_array( $result ) ? $result[ 0 ] ?? null : null ) ;

        $this->assertIsArray( $result ) ;

        return $result ;
    }

    /**
     * @param array<string, mixed> $changes
     */
    private static function media( array $changes = [] ) :ImageObject
    {
        return new ImageObject( [ '_key' => '100042' , 'catalogue' => 'posters' , 'nature' => 'hosted' , 'encodingFormat' => 'image/png' , ...$changes ] ) ;
    }

    public function testAMediaPublishedInACatalogueThatIsNotPublicIsPaused() :void
    {
        $this->assertSame( 'paused' , $this->answer( 'list' , self::media( [ 'datePublished' => '2026-01-02T10:00:00Z' ] ) )[ 'publication' ] ?? null ) ;
    }

    public function testEveryReadingTellsIt() :void
    {
        foreach ( [ 'get' , 'list' , 'trash' ] as $method )
        {
            $this->assertSame( 'none' , $this->answer( $method , self::media() )[ 'publication' ] ?? null , $method ) ;
        }
    }
}
