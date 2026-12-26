<?php

namespace tests\oihana\api\controllers\auth ;

use oihana\api\controllers\auth\PoliciesController ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\arango\enums\Arango ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\controllers\traits\MediaIconsFixtureTrait ;

use xyz\oihana\schema\auth\Policy ;

/**
 * The icon of a policy : who may change the policy may choose it.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( PoliciesController::class )]
final class PoliciesControllerIconTest extends TestCase
{
    use MediaIconsFixtureTrait ;

    protected function setUp() :void
    {
        $this->records = [ '12' => [ Schema::NAME => 'core-read' , Policy::COLOR => '#000000' , Policy::SYSTEM => true ] ] ;
    }

    public function testASystemPolicyChangesItsIcon() :void
    {
        $response = $this->patch( [ Policy::ICON => '1' ] ) ;

        $this->assertSame( '1' , self::json( $response )[ 'result' ][ Policy::ICON ][ Schema::_KEY ] ?? null ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->icons() ) ;
    }

    public function testASystemPolicyIsNotRenamedWithItsIcon() :void
    {
        $this->assertSame( HttpStatusCode::FORBIDDEN , $this->patch( [ Schema::NAME => 'renamed' , Policy::ICON => '1' ] )->getStatusCode() ) ;
        $this->assertSame( [] , $this->icons() ) ;
    }

    public function testARefusedIconChangesNothingOfThePolicy() :void
    {
        $response = $this->patch( [ Policy::COLOR => '#22C55E' , Policy::ICON => '3' ] ) ;

        $this->assertSame( MediaRejection::NOT_ADMITTED , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertSame( '#000000' , $this->records[ '12' ][ Policy::COLOR ] ) ;
    }

    public function testANewPolicyHasItsIcon() :void
    {
        $controller = $this->reading( new PoliciesController( ControllerContainer::create() , $this->options() ) ) ;
        $response   = $controller->post( $this->request( HttpMethod::POST , [ Schema::NAME => 'orders-read' , Policy::ICON => '2' ] ) , new Response() ) ;

        $this->assertSame( '2' , self::json( $response )[ 'result' ][ Policy::ICON ][ Schema::_KEY ] ?? null ) ;
        $this->assertSame( [ '0:medias/2' ] , $this->icons( '20' ) ) ;
    }

    /**
     * Changes the policy 12.
     *
     * @param array<string, mixed> $body
     */
    private function patch( array $body ) :Response
    {
        $controller = $this->reading( new PoliciesController( ControllerContainer::create() , $this->options() ) ) ;
        $response   = $controller->patch( $this->request( HttpMethod::PATCH , $body ) , new Response() , [ Arango::ID => '12' ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }
}
