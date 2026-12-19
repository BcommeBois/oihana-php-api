<?php

namespace tests\oihana\api\medias\controllers ;

use InvalidArgumentException ;

use oihana\api\medias\controllers\MediaTypesController ;
use oihana\api\medias\enums\MediaConfig ;
use oihana\api\medias\enums\MediaFamily ;
use oihana\api\medias\enums\MediaTypeField ;
use oihana\api\medias\MediaTypes ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\controllers\ControllerContainer ;

#[CoversClass( MediaTypesController::class )]
final class MediaTypesControllerTest extends TestCase
{
    /**
     * Asks the list of the controller, and returns its status and its result.
     *
     * @return array{0: int, 1: mixed}
     */
    private static function ask( MediaTypes $types ) :array
    {
        $controller = new MediaTypesController( ControllerContainer::create() , [ MediaTypesController::TYPES => $types ] ) ;
        $response   = $controller->list( new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/types' ) , new SlimResponse() ) ;

        self::assertInstanceOf( Response::class , $response ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;

        return [ $response->getStatusCode() , is_array( $json ) && array_key_exists( 'result' , $json ) ? $json[ 'result' ] : $json ] ;
    }

    public function testTheListGivesEachTypeAndOpensEachFamilyWithItsWildcard() :void
    {
        [ $status , $list ] = self::ask( new MediaTypes( formats : [ 'JPEG' , 'PNG' ] ) ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertIsArray( $list ) ;

        $first = $list[ 0 ] ;

        $this->assertSame( 'image/*' , $first[ MediaTypeField::MIME_TYPE ] ) ;
        $this->assertSame( MediaFamily::IMAGE , $first[ MediaTypeField::FAMILY ] ) ;
        $this->assertTrue( $first[ MediaTypeField::WILDCARD ] ) ;
        $this->assertNotContains( 'image/svg+xml' , $first[ MediaTypeField::COVERS ] ) ;

        $byType = array_column( $list , null , MediaTypeField::MIME_TYPE ) ;

        $this->assertSame( [ 'jpeg' , 'jpg' ] , $byType[ 'image/jpeg' ][ MediaTypeField::EXTENSIONS ] ) ;
        $this->assertTrue( $byType[ 'image/jpeg' ][ MediaTypeField::PIXELS ] ) ;
        $this->assertTrue( $byType[ 'image/jpeg' ][ MediaTypeField::READABLE ] ) ;
        $this->assertFalse( $byType[ 'image/heic' ][ MediaTypeField::READABLE ] , 'the ImageMagick given does not open it' ) ;
        $this->assertFalse( $byType[ 'image/svg+xml' ][ MediaTypeField::PIXELS ] ) ;
        $this->assertTrue( $byType[ 'application/pdf' ][ MediaTypeField::READABLE ] ) ;
        $this->assertArrayNotHasKey( MediaTypeField::WILDCARD , $byType[ 'application/pdf' ] ) ;

        $wildcards = array_keys( array_filter( $list , static fn( array $entry ) :bool => $entry[ MediaTypeField::WILDCARD ] ?? false ) ) ;

        $this->assertCount( 3 , $wildcards ) ;

        foreach ( $wildcards as $index )
        {
            $this->assertSame( $list[ $index ][ MediaTypeField::FAMILY ] , $list[ $index + 1 ][ MediaTypeField::FAMILY ] , 'a wildcard opens its family' ) ;
            $this->assertArrayNotHasKey( MediaTypeField::WILDCARD , $list[ $index + 1 ] ) ;
        }
    }

    public function testTheListIsTheOneOfTheInstance() :void
    {
        [ , $list ] = self::ask( MediaTypes::fromConfig( [ MediaConfig::TYPES => [ 'application/pdf' , 'video/*' ] ] , [] ) ) ;

        $this->assertSame
        (
            [ 'application/pdf' , 'video/*' , 'video/mp4' , 'video/quicktime' , 'video/webm' ] ,
            array_column( $list , MediaTypeField::MIME_TYPE )
        ) ;
    }

    public function testTheControllerNeedsTheTypes() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaTypesController( ControllerContainer::create() ) ;
    }
}
