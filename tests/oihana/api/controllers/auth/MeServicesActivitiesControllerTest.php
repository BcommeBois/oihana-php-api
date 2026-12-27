<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\MeServicesActivitiesController;
use oihana\api\enums\ApiReason;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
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
use tests\oihana\api\http\RefusalAssertionTrait;

use xyz\oihana\schema\constants\Oihana;

/**
 * Essays `GET /me/services/{id}/activities[/{activityId}]` : the service must belong to the caller
 * before its activities are read, and a single activity of another resource is refused as unknown.
 *
 * The values are fictional.
 */
#[CoversClass( MeServicesActivitiesController::class )]
final class MeServicesActivitiesControllerTest extends TestCase
{
    use RefusalAssertionTrait ;

    private const string ACTIVITY_KEY = '900001' ;
    private const string CALLER_ID    = '600001' ;
    private const string CALLER_KEY   = '500001' ;
    private const string OTHER_KEY    = '500002' ;
    private const string SERVICE_KEY  = '100001' ;

    /**
     * The route placeholder of the activity.
     */
    private const string ACTIVITY_ID = 'activityId' ;

    // =========================================================================
    // GET
    // =========================================================================

    public function testReadingWithoutAServiceAnswers400() :void
    {
        $response = $this->controller( $this->model() , $this->services( $this->service() ) )->get( $this->callerRequest() , new Response() , [ self::ACTIVITY_ID => self::ACTIVITY_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'Missing service ID' ) ;
    }

    public function testReadingAsAnAnonymousCallerAnswers401() :void
    {
        $response = $this->controller( $this->model() , $this->services( $this->service() ) )->get( $this->anonymousRequest() , new Response() , $this->args() ) ;

        $this->assertFailure( $response , HttpStatusCode::UNAUTHORIZED , 'User not found' ) ;
    }

    public function testReadingAsAnUnknownCallerAnswers401() :void
    {
        $response = $this->controller( $this->model() , $this->services( $this->service() ) , $this->users( null ) )->get( $this->callerRequest() , new Response() , $this->args() ) ;

        $this->assertFailure( $response , HttpStatusCode::UNAUTHORIZED , 'User not found' ) ;
    }

    public function testReadingAnUnknownServiceAnswers404() :void
    {
        $response = $this->controller( $this->model() , $this->services( null ) )->get( $this->callerRequest() , new Response() , $this->args() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Service not found' ) ;
    }

    public function testReadingTheServiceOfSomeoneElseAnswers403() :void
    {
        $response = $this->controller( $this->model() , $this->services( $this->service( owner : self::OTHER_KEY ) ) )->get( $this->callerRequest() , new Response() , $this->args() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'This service does not belong to you' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::SERVICE_NOT_OWNED ) ;
    }

    public function testTheActivityOfAnotherServiceIsRefusedAsUnknown() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->activity( resourceId : '100002' ) ) ;

        $response = $this->controller( $model , $this->services( $this->service() ) )->get( $this->callerRequest() , new Response() , $this->args() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Activity not found for this service' ) ;
    }

    public function testTheActivityOfOwnServiceIsAnswered() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->activity() ) ;

        $response = $this->controller( $model , $this->services( $this->service() ) )->get( $this->callerRequest() , new Response() , $this->args() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( self::ACTIVITY_KEY , $this->body( $response )[ Output::RESULT ][ Schema::_KEY ] ?? null ) ;
    }

    // =========================================================================
    // LIST
    // =========================================================================

    public function testListingTheServiceOfSomeoneElseAnswers403() :void
    {
        $response = $this->controller( $this->model() , $this->services( $this->service( owner : self::OTHER_KEY ) ) )->list( $this->callerRequest() , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'This service does not belong to you' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::SERVICE_NOT_OWNED ) ;
    }

    public function testTheListIsScopedToTheWritesOnOwnService() :void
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

        $response = $this->controller( $model , $this->services( $this->service() ) )->list( $this->callerRequest() , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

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
     * A request without authenticated caller.
     */
    private function anonymousRequest() :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/me/services/' . self::SERVICE_KEY . '/activities' ) ;
    }

    /**
     * The route arguments : the service and the activity.
     *
     * @return array<string, string>
     */
    private function args() :array
    {
        return [ Arango::ID => self::SERVICE_KEY , self::ACTIVITY_ID => self::ACTIVITY_KEY ] ;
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
     * A request carrying the authenticated caller.
     */
    private function callerRequest() :ServerRequestInterface
    {
        return $this->anonymousRequest()->withAttribute( RequestAttribute::USER_ID , self::CALLER_ID ) ;
    }

    /**
     * Builds the controller through its constructor, the caller resolving to `CALLER_KEY` unless told otherwise.
     */
    private function controller( Documents $model , Documents $services , ?Documents $users = null ) :MeServicesActivitiesController
    {
        return new MeServicesActivitiesController
        (
            ControllerContainer::create() ,
            [
                Arango::MODEL                                  => $model ,
                MeServicesActivitiesController::SERVICES_MODEL => $services ,
                MeServicesActivitiesController::USERS_MODEL    => $users ?? $this->users( (object) [ Schema::_KEY => self::CALLER_KEY ] ) ,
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
     * A service owned by the caller unless told otherwise.
     */
    private function service( string $owner = self::CALLER_KEY ) :object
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

    /**
     * A users model answering the given user to any read.
     */
    private function users( ?object $user ) :Documents&Stub
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' ] )->getStub() ;

        $users->method( 'get' )->willReturn( $user ) ;

        return $users ;
    }
}
