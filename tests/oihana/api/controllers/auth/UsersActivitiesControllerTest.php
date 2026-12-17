<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\UsersActivitiesController;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\enums\Param;
use oihana\models\enums\ModelParam;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;

/**
 * Essays the admin routes `GET /users/{id}/activities[/{activityId}]` : the list
 * is scoped to the agent of the route, and a single activity of another agent
 * reads as not found.
 */
#[CoversClass( UsersActivitiesController::class )]
final class UsersActivitiesControllerTest extends TestCase
{
    /**
     * The route placeholder carrying the activity `_key`.
     */
    private const string ACTIVITY_ID = 'activityId' ;

    private const string ACTIVITY_KEY = '900001' ;
    private const string USER_KEY     = '500001' ;

    // =========================================================================
    // GET
    // =========================================================================

    public function testReadingWithoutUserAnswers400() :void
    {
        $response = $this->controller( $this->model() )->get( $this->request() , new Response() , [ self::ACTIVITY_ID => self::ACTIVITY_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
    }

    public function testTheActivityOfAnotherAgentReadsAsNotFound() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( (object) [ Schema::_KEY => self::ACTIVITY_KEY , Schema::AGENT => '500002' ] ) ;

        $response = $this->controller( $model )->get( $this->request() , new Response() , [ Param::ID => self::USER_KEY , self::ACTIVITY_ID => self::ACTIVITY_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Activity not found for this user' ) ;
    }

    /**
     * The activity placeholder becomes the `id` of the generic read.
     */
    public function testTheActivityOfTheAgentIsReadByItsKey() :void
    {
        $reads = [] ;

        $model = $this->model() ;

        $model->method( 'get' )->willReturnCallback
        (
            function( array $init ) use ( &$reads ) :object
            {
                $reads[] = $init[ Arango::VALUE ] ?? null ;
                return (object) [ Schema::_KEY => self::ACTIVITY_KEY , Schema::AGENT => self::USER_KEY ] ;
            }
        ) ;

        $response = $this->controller( $model )->get( $this->request() , new Response() , [ Param::ID => self::USER_KEY , self::ACTIVITY_ID => self::ACTIVITY_KEY ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( self::USER_KEY , $this->body( $response )[ Output::RESULT ][ Schema::AGENT ] ?? null ) ;
        $this->assertSame( [ self::ACTIVITY_KEY , self::ACTIVITY_KEY ] , $reads ) ;
    }

    /**
     * Without activity placeholder, no ownership read is made : the generic read
     * runs on a null id.
     */
    public function testWithoutActivityTheGenericReadRunsOnANullId() :void
    {
        $reads = [] ;

        $model = $this->model() ;

        $model->method( 'get' )->willReturnCallback
        (
            function( array $init ) use ( &$reads ) :?object
            {
                $reads[] = $init[ Arango::VALUE ] ?? null ;
                return null ;
            }
        ) ;

        $response = $this->controller( $model )->get( $this->request() , new Response() , [ Param::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [ null ] , $reads ) ;
    }

    // =========================================================================
    // LIST
    // =========================================================================

    public function testListingWithoutUserAnswers400() :void
    {
        $response = $this->controller( $this->model() )->list( $this->request() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'Missing user ID' ) ;
    }

    public function testTheListIsScopedToTheAgentOfTheRoute() :void
    {
        $listed = null ;

        $model = $this->model() ;

        $model->method( 'list' )->willReturnCallback
        (
            function( array $init ) use ( &$listed ) :array
            {
                $listed = $init ;
                return [ (object) [ Schema::_KEY => self::ACTIVITY_KEY , Schema::AGENT => self::USER_KEY ] ] ;
            }
        ) ;

        $response = $this->controller( $model )->list( $this->request() , new Response() , [ Param::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame
        (
            [ FilterParam::KEY => Schema::AGENT , FilterParam::OP => FilterComparator::EQ , FilterParam::VAL => self::USER_KEY ] ,
            $listed[ Arango::FILTER ] ?? null
        ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Asserts a failure response with its status and details.
     */
    private function assertFailure( ResponseInterface $response , int $code , string $details ) :void
    {
        $this->assertSame( $code , $response->getStatusCode() ) ;
        $this->assertSame( $details , $this->body( $response )[ Output::DETAILS ] ?? null ) ;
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
     * Builds the controller through its constructor, on the given activities model.
     */
    private function controller( Documents $model ) :UsersActivitiesController
    {
        return new UsersActivitiesController( ControllerContainer::create() , [ ModelParam::MODEL => $model ] ) ;
    }

    /**
     * An activities model double, the reads left to each test.
     */
    private function model() :Documents
    {
        return static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'list' , 'foundRows' ])->getStub() ;
    }

    /**
     * The request of the routes.
     */
    private function request() :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/users/' . self::USER_KEY . '/activities' ) ;
    }
}
