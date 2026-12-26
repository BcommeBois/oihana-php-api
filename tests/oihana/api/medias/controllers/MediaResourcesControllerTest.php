<?php

namespace tests\oihana\api\medias\controllers ;

use InvalidArgumentException ;

use oihana\api\medias\controllers\MediaResourcesController ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * Tests of {@see MediaResourcesController} : the types of resource that hold media, for who makes a property.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaResourcesController::class )]
final class MediaResourcesControllerTest extends TestCase
{
    /**
     * Asks the list of the controller, and returns the text of its result.
     */
    private static function ask( MediaResources $resources ) :string
    {
        $controller = new MediaResourcesController( ControllerContainer::create( [ 'types' => $resources ] ) , [ MediaResourcesController::RESOURCES => 'types' ] ) ;
        $response   = $controller->list( new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/resources' ) , new SlimResponse() ) ;

        self::assertInstanceOf( Response::class , $response ) ;
        self::assertSame( 200 , $response->getStatusCode() ) ;

        $json = json_decode( (string) $response->getBody() ) ;

        return (string) json_encode( is_object( $json ) ? ( $json->result ?? null ) : null , JSON_UNESCAPED_SLASHES ) ;
    }

    public function testTheListTellsTheLabelThePathAndThePropertiesOfEachType() :void
    {
        $list = json_decode( self::ask( new MediaResources
        ([
            new MediaResource( 'visits' , 'events' , 'models:visits' , '/visits' ) ,
            new MediaResource( 'shops'  , 'places' , 'models:shops'  , '/shops' , alternateName : [ 'en' => 'Shops' ] , fields : [ 'logo' => false , 'photos' => true ] ) ,
        ])) , true ) ;

        $this->assertIsArray( $list ) ;
        $this->assertSame( [ 'visits' , 'shops' ] , array_column( $list , '_key' ) , 'in the order they are declared' ) ;
        $this->assertSame( [ '/visits' , '/shops' ] , array_column( $list , 'path' ) ) ;
        $this->assertSame( [ 'logo' => false , 'photos' => true ] , $list[ 1 ][ 'fields' ] ?? null ) ;
        $this->assertSame( [ 'en' => 'Shops' ] , $list[ 1 ][ 'alternateName' ] ?? null ) ;
        $this->assertNull( $list[ 0 ][ 'fields' ] ?? null , 'this type does not tell what it shows' ) ;
        $this->assertStringNotContainsString( 'models:' , (string) json_encode( $list ) , 'the service of its model is not told' ) ;
    }

    public function testNoTypeDeclaredGivesAnEmptyList() :void
    {
        $this->assertSame( '[]' , self::ask( new MediaResources() ) ) ;
    }

    public function testTheTypesAreRequired() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaResourcesController( ControllerContainer::create() ) ;
    }
}
