<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\UsersServicesActivitiesController;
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

use xyz\oihana\schema\constants\Oihana;

/**
 * Essays `GET /users/{id}/services/{serviceId}/activities[/{activityId}]` : the service must belong to
 * the user of the route — any other one reads as unknown — and a single activity of another resource
 * is refused as unknown.
 *
 * The values are fictional.
 */
#[CoversClass( UsersServicesActivitiesController::class )]
final class UsersServicesActivitiesControllerTest extends TestCase
{
    private const string ACTIVITY_KEY = '900001' ;
    private const string OTHER_KEY    = '500002' ;
    private const string SERVICE_KEY  = '100001' ;
    private const string USER_KEY     = '500001' ;

    /**
     * The route placeholder of the activity.
     */
    private const string ACTIVITY_ID = 'activityId' ;

    /**
     * The route placeholder of the service.
     */
    private const string SERVICE_ID = 'serviceId' ;

    // =========================================================================
    // GET
    // =========================================================================

    public function testReadingWithoutAUserAnswers400() :void
    {
        $response = $this->controller( $this->model() , $this->services( $this->service() ) )->get( $this->request() , new Response() , [ self::SERVICE_ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
    }

    public function testReadingWithoutAServiceAnswers400() :void
    {
        $response = $this->controller( $this->model() , $this->services( $this->service() ) )->get( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'Missing service ID' ) ;
    }

    public function testReadingAnUnknownServiceAnswers404() :void
    {
        $response = $this->controller( $this->model() , $this->services( null ) )->get( $this->request() , new Response() , $this->args() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Service not found' ) ;
    }

    /**
     * The service of another user is not told apart from an unknown one.
     */
    public function testReadingTheServiceOfAnotherUserAnswers404() :void
    {
        $response = $this->controller( $this->model() , $this->services( $this->service( owner : self::OTHER_KEY ) ) )->get( $this->request() , new Response() , $this->args() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Service not found for this user' ) ;
    }

    public function testTheActivityOfAnotherServiceIsRefusedAsUnknown() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->activity( resourceId : '100002' ) ) ;

        $response = $this->controller( $model , $this->services( $this->service() ) )->get( $this->request() , new Response() , $this->args() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Activity not found for this service' ) ;
    }

    public function testTheActivityOfTheServiceIsAnswered() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->activity() ) ;

        $response = $this->controller( $model , $this->services( $this->service() ) )->get( $this->request() , new Response() , $this->args() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( self::ACTIVITY_KEY , $this->body( $response )[ Output::RESULT ][ Schema::_KEY ] ?? null ) ;
    }

    // =========================================================================
    // LIST
    // =========================================================================

    public function testListingTheServiceOfAnotherUserAnswers404() :void
    {
        $response = $this->controller( $this->model() , $this->services( $this->service( owner : self::OTHER_KEY ) ) )->list( $this->request() , new Response() , $this->args( activity : false ) ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Service not found for this user' ) ;
    }

    public function testTheListIsScopedToTheWritesOnTheService() :void
    {
        $listed = null ;

        $model = $this->model() ;

        $model->method( 'list' )->willReturnCallback
        (
            function( array $init ) use ( &$listed ) :array
            {
                $listed = $init ;
                return [ $this->activity() ] ;
            }
        ) ;

        $response = $this->controller( $model , $this->services( $this->service() ) )->list( $this->request() , new Response() , $this->args( activity : false ) ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame
        (
            [
                [ FilterParam::KEY => Oihana::RESOURCE    , FilterParam::OP => FilterComparator::EQ , FilterParam::VAL => Schema::SERVICES  ] ,
                [ FilterParam::KEY => Oihana::RESOURCE_ID , FilterParam::OP => FilterComparator::EQ , FilterParam::VAL => self::SERVICE_KEY ] ,
            ] ,
            $listed[ Arango::FILTER ] ?? null
        ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * An activity written on a service.
     */
    private function activity( string $resourceId = self::SERVICE_KEY ) :object
    {
        return (object)
        [
            Schema::_KEY        => self::ACTIVITY_KEY ,
            Oihana::RESOURCE    => Schema::SERVICES ,
            Oihana::RESOURCE_ID => $resourceId ,
        ] ;
    }

    /**
     * The route arguments : the user, the service and, unless told otherwise, the activity.
     *
     * @return array<string, string>
     */
    private function args( bool $activity = true ) :array
    {
        $args = [ Arango::ID => self::USER_KEY , self::SERVICE_ID => self::SERVICE_KEY ] ;

        return $activity ? $args + [ self::ACTIVITY_ID => self::ACTIVITY_KEY ] : $args ;
    }

    /**
     * Asserts a failure response with its status and details.
     */
    private function assertFailure( mixed $response , int $code , string $details ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( $code , $response->getStatusCode() ) ;
        $this->assertSame( $details , $this->body( $response )[ Output::DETAILS ] ?? null ) ;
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
    private function controller( Documents $model , Documents $services ) :UsersServicesActivitiesController
    {
        return new UsersServicesActivitiesController
        (
            ControllerContainer::create() ,
            [
                Arango::MODEL                                      => $model ,
                UsersServicesActivitiesController::SERVICES_MODEL => $services ,
            ]
        ) ;
    }

    /**
     * An activities model double, the reads left to each test.
     */
    private function model() :Documents&Stub
    {
        return static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'foundRows' , 'get' , 'list' ] )->getStub() ;
    }

    /**
     * A request of an administrator.
     */
    private function request() :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/users/' . self::USER_KEY . '/services/' . self::SERVICE_KEY . '/activities' ) ;
    }

    /**
     * A service owned by the user of the route unless told otherwise.
     */
    private function service( string $owner = self::USER_KEY ) :object
    {
        return (object) [ Schema::_KEY => self::SERVICE_KEY , Schema::OWNER => $owner ] ;
    }

    /**
     * A services model answering the given service to any read.
     */
    private function services( ?object $service ) :Documents&Stub
    {
        $services = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' ] )->getStub() ;

        $services->method( 'get' )->willReturn( $service ) ;

        return $services ;
    }
}
