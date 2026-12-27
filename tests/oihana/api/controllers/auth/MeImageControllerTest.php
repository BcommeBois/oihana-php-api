<?php

namespace tests\oihana\api\controllers\auth ;

use oihana\api\controllers\auth\MeImageController ;
use oihana\api\medias\controllers\traits\MediaPortraitWriteTrait ;
use oihana\api\medias\enums\MediaRelation ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\PortraitTestCase ;

/**
 * Tests of {@see MeImageController} : the caller, `u42`, changes his own photo.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( MeImageController::class )]
#[CoversTrait( MediaPortraitWriteTrait::class )]
final class MeImageControllerTest extends PortraitTestCase
{
    /**
     * Asks the controller to change the photo of a caller.
     *
     * @param array<string, mixed>|null $options The options of the controller ; null for what holds the photos.
     */
    private function change( string $method , ?string $file = null , ?string $caller = 'u42' , ?array $options = null ) :Response
    {
        $controller = $this->withAccounts( new MeImageController( ControllerContainer::create() , $options ?? [ MediaRelation::PORTRAITS => $this->portraits ] ) ) ;
        $request    = $this->request( strtoupper( $method ) , '/me/image' , $caller )->withParsedBody( [ 'id' => self::OTHER_USER , 'owner' => self::OTHER_USER ] ) ;

        if ( $file !== null )
        {
            $request = $request->withUploadedFiles( [ 'file' => self::sent( $file ) ] ) ;
        }

        $response = $method === 'post' ? $controller->post( $request , $this->response() ) : $controller->delete( $request , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    public function testTheCallerChangesHisPhoto() :void
    {
        $response = $this->change( 'post' , $this->photo() ) ;
        $image    = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 200 , $response->getStatusCode() , (string) $response->getBody() ) ;
        $this->assertIsArray( $image ) ;
        $this->assertSame( self::USERS . '/' . self::USER . '/image' , $image[ 'contentUrl' ] ?? null , 'his own, whatever the form says' ) ;
        $this->assertSame( self::USER , $this->records->records[ 0 ][ 'owner' ] ?? null ) ;
        $this->assertNull( $this->portraits->find( self::OTHER_USER ) ) ;

        $this->assertSame( 200 , $this->change( 'delete' )->getStatusCode() ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    public function testAnUnknownCallerChangesNothing() :void
    {
        $this->assertSame( 401 , $this->change( 'post' , $this->photo() , null )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->change( 'post' , $this->photo() , 'u99' )->getStatusCode() ) ;
        $this->assertSame( 401 , $this->change( 'delete' , caller : null )->getStatusCode() ) ;
        $this->assertSame( [] , $this->records->records ) ;
    }

    public function testAControllerThatHoldsNoPhotoFails() :void
    {
        $response = $this->change( 'post' , $this->photo() , options : [] ) ;

        $this->assertSame( 500 , $response->getStatusCode() ) ;
        $this->assertStringNotContainsString( MeImageController::class , (string) $response->getBody() , 'the cause is for the logs' ) ;
    }
}
