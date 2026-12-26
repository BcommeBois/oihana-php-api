<?php

namespace tests\oihana\api\controllers\auth ;

use oihana\api\controllers\auth\RolesController ;
use oihana\api\medias\enums\MediaRejection ;
use oihana\arango\auth\CasbinPolicySync ;
use oihana\arango\enums\Arango ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\controllers\traits\MediaIconsFixtureTrait ;

use xyz\oihana\schema\auth\Role ;

/**
 * The icon of a role : who may change the role may choose it, and a new role is whole whatever becomes of its icon.
 *
 * The caller has the level 100.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( RolesController::class )]
final class RolesControllerIconTest extends TestCase
{
    use MediaIconsFixtureTrait ;

    /**
     * The roles that were made to inherit from the base role, each with its identifier at that time.
     *
     * @var list<array{ string , mixed }>
     */
    private array $inherited = [] ;

    /**
     * A role that is protected and part of the system keeps its name and its level : its icon changes, as its color does.
     */
    public function testAProtectedRoleChangesItsIcon() :void
    {
        $this->records = [ '12' => [ Schema::NAME => 'viewer' , Role::LEVEL => 10 , Role::PROTECTED => true , Role::SYSTEM => true ] ] ;

        $response = $this->patch( [ Role::ICON => '1' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( '1' , self::json( $response )[ 'result' ][ Role::ICON ][ Schema::_KEY ] ?? null ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->icons() ) ;
        $this->assertSame( [] , $this->inherited , 'Casbin is not concerned' ) ;
    }

    public function testARoleAboveTheCallerKeepsItsIcon() :void
    {
        $this->records = [ '12' => [ Schema::NAME => 'owner' , Role::LEVEL => 200 ] ] ;

        $this->assertSame( HttpStatusCode::FORBIDDEN , $this->patch( [ Role::ICON => '1' ] )->getStatusCode() ) ;
        $this->assertSame( [] , $this->icons() ) ;
    }

    public function testARefusedIconChangesNothingOfTheRole() :void
    {
        $this->records = [ '12' => [ Schema::NAME => 'viewer' , Role::LEVEL => 10 , Role::COLOR => '#000000' ] ] ;

        $response = $this->patch( [ Role::COLOR => '#22C55E' , Role::ICON => '3' ] ) ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $response->getStatusCode() ) ;
        $this->assertSame( MediaRejection::NOT_ADMITTED , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertSame( '#000000' , $this->records[ '12' ][ Role::COLOR ] ) ;
    }

    public function testANewRoleIsRegisteredAndHasItsIcon() :void
    {
        $response = $this->controller()->post( $this->request( HttpMethod::POST , [ Schema::NAME => ' Viewer ' , Role::ICON => '1' ] ) , new Response() ) ;
        $role     = self::json( $response )[ 'result' ] ?? [] ;

        $this->assertSame( 'viewer'  , $role[ Schema::NAME ] ?? null ) ;
        $this->assertSame( 'role_20' , $role[ Schema::IDENTIFIER ] ?? null , 'the answer tells it' ) ;
        $this->assertSame( '1'       , $role[ Role::ICON ][ Schema::_KEY ] ?? null ) ;
        $this->assertSame( [ '0:medias/1' ] , $this->icons( '20' ) ) ;
        $this->assertSame( [ [ '20' , 'role_20' ] ] , $this->inherited , 'once, with its identifier' ) ;
    }

    public function testARefusedIconCreatesNoRole() :void
    {
        $response = $this->controller()->post( $this->request( HttpMethod::POST , [ Schema::NAME => 'viewer' , Role::ICON => '3' ] ) , new Response() ) ;

        $this->assertSame( MediaRejection::NOT_ADMITTED , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertSame( [] , $this->records ) ;
        $this->assertSame( [] , $this->inherited ) ;
    }

    /**
     * 🚨 The icon is thrown away between its check and its link : the caller is told, and the role, already written, has its
     * identifier and inherits from the base role. Without them, whoever holds it would have no right.
     */
    public function testANewRoleIsRegisteredEvenWhenItsIconLeavesMeanwhile() :void
    {
        $controller = $this->controller() ;

        $this->meanwhile = function() :void
        {
            $this->medias->records[ 0 ][ 'trashed' ] = '2030-01-02T10:00:00Z' ;
        } ;

        $response = $controller->post( $this->request( HttpMethod::POST , [ Schema::NAME => 'viewer' , Role::ICON => '1' ] ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $response->getStatusCode() ) ;
        $this->assertSame( [] , $this->icons( '20' ) ) ;
        $this->assertSame( 'role_20' , $this->records[ '20' ][ Schema::IDENTIFIER ] ?? null ) ;
        $this->assertSame( [ [ '20' , 'role_20' ] ] , $this->inherited ) ;
    }

    private function controller() :RolesController
    {
        $sync = $this->createStub( CasbinPolicySync::class ) ;

        $sync->method( 'inheritBaseRole' )->willReturnCallback( function( string $key ) :bool
        {
            $this->inherited[] = [ $key , $this->records[ $key ][ Schema::IDENTIFIER ] ?? null ] ;

            return true ;
        }) ;

        return $this->reading( new RolesController( ControllerContainer::create() , [ ...$this->options() , RolesController::CASBIN_SYNC => $sync ] ) ) ;
    }

    /**
     * Changes the role 12.
     *
     * @param array<string, mixed> $body
     */
    private function patch( array $body ) :Response
    {
        $response = $this->controller()->patch( $this->request( HttpMethod::PATCH , $body ) , new Response() , [ Arango::ID => '12' ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }
}
