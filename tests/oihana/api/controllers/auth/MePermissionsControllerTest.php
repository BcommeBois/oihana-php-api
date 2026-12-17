<?php

namespace tests\oihana\api\controllers\auth;

use Casbin\Enforcer;

use oihana\api\controllers\auth\MePermissionsController;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;

/**
 * Essays `GET /me/permissions/effective` : the caller is read from the request,
 * and the Casbin implicit permissions of their subject are flattened into
 * `{subject, domain, object, action, effect}` objects with their total.
 */
#[CoversClass( MePermissionsController::class )]
final class MePermissionsControllerTest extends TestCase
{
    private const string CALLER_ID = '600001' ;
    private const string DOMAIN    = 'example-api' ;

    public function testAnAnonymousCallerAnswers401() :void
    {
        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , '/me/permissions/effective' ) ;
        $response = $this->controller()->get( $request , new Response() ) ;

        $this->assertSame( HttpStatusCode::UNAUTHORIZED , $response->getStatusCode() ) ;
        $this->assertSame( 'Authentication required' , $this->body( $response )[ Output::DETAILS ] ?? null ) ;
    }

    public function testWithoutEnforcerTheListIsEmpty() :void
    {
        $response = $this->controller()->get( $this->callerRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [] , $this->body( $response )[ Output::RESULT ] ?? null ) ;
    }

    /**
     * The numeric subject is made safe for Casbin, the domain comes from the init,
     * and a tuple without effect is read as `allow`.
     */
    public function testThePermissionsOfTheCallerAreFlattenedWithTheirTotal() :void
    {
        $enforcer = $this->createMock( Enforcer::class ) ;

        $enforcer->expects( $this->once() )
                 ->method( 'getImplicitPermissionsForUser' )
                 ->with( 'n_' . self::CALLER_ID , self::DOMAIN )
                 ->willReturn
                 ([
                     [ 'role_1' , self::DOMAIN , 'users' , 'GET' , 'deny' ] ,
                     [ 'role_1' , self::DOMAIN , 'users' , 'POST' ] ,
                 ]) ;

        $response = $this->controller( $enforcer )->get( $this->callerRequest() , new Response() ) ;
        $body     = $this->body( $response ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( 2 , $body[ Output::TOTAL ] ?? null ) ;
        $this->assertSame
        (
            [
                [ 'subject' => 'role_1' , 'domain' => self::DOMAIN , 'object' => 'users' , 'action' => 'GET'  , 'effect' => 'deny'  ] ,
                [ 'subject' => 'role_1' , 'domain' => self::DOMAIN , 'object' => 'users' , 'action' => 'POST' , 'effect' => 'allow' ] ,
            ] ,
            $body[ Output::RESULT ] ?? null
        ) ;
    }

    /**
     * An empty tuple yields empty fields, never an undefined index.
     */
    public function testAnEmptyTupleYieldsEmptyFields() :void
    {
        $enforcer = $this->createStub( Enforcer::class ) ;
        $enforcer->method( 'getImplicitPermissionsForUser' )->willReturn( [ [] ] ) ;

        $body = $this->body( $this->controller( $enforcer )->get( $this->callerRequest() , new Response() ) ) ;

        $this->assertSame
        (
            [ [ 'subject' => '' , 'domain' => '' , 'object' => '' , 'action' => '' , 'effect' => 'allow' ] ] ,
            $body[ Output::RESULT ] ?? null
        ) ;
    }

    /**
     * Decodes the JSON body of a response.
     *
     * @return array<string, mixed>
     */
    private function body( ResponseInterface $response ) :array
    {
        return json_decode( (string) $response->getBody() , true ) ?? [] ;
    }

    /**
     * A request carrying the authenticated caller.
     */
    private function callerRequest() :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/me/permissions/effective' )
                                         ->withAttribute( RequestAttribute::USER_ID , self::CALLER_ID ) ;
    }

    /**
     * Builds the controller through its constructor, with or without an enforcer.
     */
    private function controller( ?Enforcer $enforcer = null ) :MePermissionsController
    {
        return new MePermissionsController
        (
            ControllerContainer::create( $enforcer ? [ Enforcer::class => $enforcer ] : [] ) ,
            [
                MePermissionsController::ENFORCER => $enforcer ? Enforcer::class : null ,
                MePermissionsController::DOMAIN   => self::DOMAIN ,
            ]
        ) ;
    }
}
