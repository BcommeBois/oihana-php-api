<?php

namespace tests\oihana\api\medias\controllers ;

use InvalidArgumentException ;

use oihana\api\medias\controllers\MediaEmbedsController ;
use oihana\api\medias\embeds\MediaEmbeds ;
use oihana\api\medias\embeds\SoundCloud ;
use oihana\api\medias\embeds\YouTube ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\controllers\ControllerContainer ;

use xyz\oihana\schema\medias\AudioObject ;
use xyz\oihana\schema\medias\VideoObject ;

#[CoversClass( MediaEmbedsController::class )]
final class MediaEmbedsControllerTest extends TestCase
{
    public function testTheListIsTheOneOfTheInstanceWithoutTheAddressesTheServerCalls() :void
    {
        $controller = new MediaEmbedsController( ControllerContainer::create() , [ MediaEmbedsController::EMBEDS => new MediaEmbeds( [ SoundCloud::NAME , YouTube::NAME ] ) ] ) ;
        $response   = $controller->list( new ServerRequestFactory()->createServerRequest( HttpMethod::GET , '/medias/embeds' ) , new SlimResponse() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $json ) ;
        $this->assertSame
        (
            [
                [ Schema::NAME => 'youtube'    , Schema::ALTERNATE_NAME => 'YouTube'    , Schema::ADDITIONAL_TYPE => VideoObject::getSchemaType() ] ,
                [ Schema::NAME => 'soundcloud' , Schema::ALTERNATE_NAME => 'SoundCloud' , Schema::ADDITIONAL_TYPE => AudioObject::getSchemaType() ] ,
            ] ,
            $json[ Output::RESULT ] ?? null
        ) ;
    }

    public function testAnInstanceThatKeepsNoSiteAnswersAnEmptyList() :void
    {
        $this->assertSame( [] , MediaEmbedsController::present( new MediaEmbeds( [] ) ) ) ;
    }

    public function testTheControllerNeedsTheSites() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaEmbedsController( ControllerContainer::create() ) ;
    }
}
