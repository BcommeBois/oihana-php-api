<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\ServicesActivitiesController;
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
 * Essays `GET /services/{id}/activities[/{activityId}]` : the list is scoped to the writes made on the
 * service, and a single activity of another resource is refused as unknown.
 *
 * The values are fictional.
 */
#[CoversClass( ServicesActivitiesController::class )]
final class ServicesActivitiesControllerTest extends TestCase
{
    private const string ACTIVITY_KEY = '900001' ;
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
        $response = $this->controller( $this->model() )->get( $this->request() , new Response() , [ self::ACTIVITY_ID => self::ACTIVITY_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'Missing service ID' ) ;
    }

    public function testTheActivityOfAnotherServiceIsRefusedAsUnknown() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->activity( resourceId : '100002' ) ) ;

        $response = $this->controller( $model )->get( $this->request() , new Response() , [ Arango::ID => self::SERVICE_KEY , self::ACTIVITY_ID => self::ACTIVITY_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Activity not found for this service' ) ;
    }

    public function testTheActivityOfAnotherResourceIsRefusedAsUnknown() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->activity( resource : 'users' ) ) ;

        $response = $this->controller( $model )->get( $this->request() , new Response() , [ Arango::ID => self::SERVICE_KEY , self::ACTIVITY_ID => self::ACTIVITY_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Activity not found for this service' ) ;
    }

    public function testTheActivityOfTheServiceIsAnswered() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->activity() ) ;

        $response = $this->controller( $model )->get( $this->request() , new Response() , [ Arango::ID => self::SERVICE_KEY , self::ACTIVITY_ID => self::ACTIVITY_KEY ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( self::ACTIVITY_KEY , $this->body( $response )[ Output::RESULT ][ Schema::_KEY ] ?? null ) ;
    }

    // =========================================================================
    // LIST
    // =========================================================================

    public function testListingWithoutAServiceAnswers400() :void
    {
        $response = $this->controller( $this->model() )->list( $this->request() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'Missing service ID' ) ;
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

        $response = $this->controller( $model )->list( $this->request() , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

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
     * An activity written on a service, on the given resource.
     */
    private function activity( string $resource = Schema::SERVICES , string $resourceId = self::SERVICE_KEY ) :object
    {
        return (object)
        [
            Schema::_KEY        => self::ACTIVITY_KEY ,
            Oihana::RESOURCE    => $resource ,
            Oihana::RESOURCE_ID => $resourceId ,
        ] ;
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
    private function controller( Documents $model ) :ServicesActivitiesController
    {
        return new ServicesActivitiesController( ControllerContainer::create() , [ Arango::MODEL => $model ] ) ;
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
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/services/' . self::SERVICE_KEY . '/activities' ) ;
    }
}
