<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\UserServicesController;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;

/**
 * Essays `GET /users/{id}/services` : the list is scoped to the services the user of the route owns.
 *
 * The values are fictional.
 */
#[CoversClass( UserServicesController::class )]
final class UserServicesControllerTest extends TestCase
{
    private const string SERVICE_KEY = '100001' ;
    private const string USER_KEY    = '500001' ;

    public function testListingWithoutAUserAnswers400() :void
    {
        $response = $this->controller( $this->model() )->list( $this->request() , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;
        $this->assertSame( 'Missing user identifier in the route' , $this->body( $response )[ Output::DETAILS ] ?? null ) ;
    }

    public function testTheListIsScopedToTheOwner() :void
    {
        $listed = null ;

        $model = $this->model() ;

        $model->method( 'list' )->willReturnCallback
        (
            function( array $init ) use ( &$listed ) :array
            {
                $listed = $init ;
                return [ (object) [ Schema::_KEY => self::SERVICE_KEY , Schema::OWNER => self::USER_KEY ] ] ;
            }
        ) ;

        $response = $this->controller( $model )->list( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame
        (
            [ FilterParam::KEY => Schema::OWNER , FilterParam::OP => FilterComparator::EQ , FilterParam::VAL => self::USER_KEY ] ,
            $listed[ Arango::FILTER ] ?? null
        ) ;
    }

    /**
     * Decodes the JSON body of a response.
     *
     * @return array<array-key, mixed>
     */
    private function body( ResponseInterface $response ) :array
    {
        $body = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $body ) ? $body : [] ;
    }

    /**
     * Builds the controller through its constructor.
     */
    private function controller( Documents $model ) :UserServicesController
    {
        return new UserServicesController( ControllerContainer::create() , [ Arango::MODEL => $model ] ) ;
    }

    /**
     * A services model double, the reads left to each test.
     */
    private function model() :Documents&Stub
    {
        return static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'foundRows' , 'list' ] )->getStub() ;
    }

    /**
     * A request of an administrator.
     */
    private function request() :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/users/' . self::USER_KEY . '/services' ) ;
    }
}
