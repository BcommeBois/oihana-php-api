<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\MeActivitiesController;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\auth\CapabilityEnforcerInterface;
use oihana\auth\PermissionSubjectResolverInterface;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;
use oihana\models\enums\ModelParam;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use ReflectionProperty;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;

/**
 * Essays `GET /me/activities[/{id}]` : the caller is resolved from the JWT to
 * their `_key`, the list is scoped to that agent, and a single activity of
 * another agent is answered as an unknown one.
 */
#[CoversClass( MeActivitiesController::class )]
final class MeActivitiesControllerTest extends TestCase
{
    /**
     * The key of an activity.
     */
    private const string ACTIVITY_KEY = '900001' ;

    /**
     * The identifier of the caller at the identity provider, read in the token.
     */
    private const string CALLER_ID = '600001' ;

    /**
     * The key of the caller, which an activity carries as its agent.
     */
    private const string CALLER_KEY = '500001' ;

    // =========================================================================
    // GET
    // =========================================================================

    public function testReadingAsAnAnonymousCallerAnswers401() :void
    {
        $response = $this->controller( $this->model() )->get( $this->anonymousRequest() , new Response() , [ Arango::ID => self::ACTIVITY_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
    }

    public function testReadingAsAnUnknownCallerAnswers404() :void
    {
        $response = $this->controller( $this->model() , $this->usersModel( null ) )->get( $this->callerRequest() , new Response() , [ Arango::ID => self::ACTIVITY_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
    }

    /**
     * The activity of another agent is answered as an unknown one : the same 404, so the
     * answer never tells the caller that the id exists.
     *
     * @return void
     */
    public function testTheActivityOfAnotherAgentIsAnsweredAsAnUnknownOne() :void
    {
        $other = $this->model() ;
        $other->method( 'get' )->willReturn( (object) [ Schema::_KEY => self::ACTIVITY_KEY , Schema::AGENT => '500002' ] ) ;

        $unknown = $this->model() ;
        $unknown->method( 'get' )->willReturn( null ) ;

        foreach( [ $other , $unknown ] as $model )
        {
            $response = $this->controller( $model , $this->usersModel( $this->caller() ) )->get( $this->callerRequest() , new Response() , [ Arango::ID => self::ACTIVITY_KEY ] ) ;

            $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Activity not found' ) ;
        }
    }

    public function testTheActivityOfTheCallerIsAnswered() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( (object) [ Schema::_KEY => self::ACTIVITY_KEY , Schema::AGENT => self::CALLER_KEY ] ) ;

        $response = $this->controller( $model , $this->usersModel( $this->caller() ) )->get( $this->callerRequest() , new Response() , [ Arango::ID => self::ACTIVITY_KEY ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( self::ACTIVITY_KEY , $this->body( $response )[ Output::RESULT ][ Schema::_KEY ] ?? null ) ;
    }

    /**
     * Without an activity id, no ownership read is made before the generic read.
     *
     * @return void
     */
    public function testWithoutActivityIdOnlyTheGenericReadRuns() :void
    {
        $reads = 0 ;

        $model = $this->model() ;

        $model->method( 'get' )->willReturnCallback
        (
            function() use ( &$reads ) :?object
            {
                $reads++ ;
                return null ;
            }
        ) ;

        $response = $this->controller( $model , $this->usersModel( $this->caller() ) )->get( $this->callerRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( 1 , $reads ) ;
    }

    // =========================================================================
    // LIST
    // =========================================================================

    public function testListingAsAnAnonymousCallerAnswers401() :void
    {
        $response = $this->controller( $this->model() )->list( $this->anonymousRequest() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::UNAUTHORIZED , 'Authentication required' ) ;
    }

    public function testListingAsAnUnknownCallerAnswers404() :void
    {
        $response = $this->controller( $this->model() , $this->usersModel( null ) )->list( $this->callerRequest() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'User not found' ) ;
    }

    public function testTheListIsScopedToTheCaller() :void
    {
        $listed = null ;

        $model = $this->model() ;

        $model->method( 'list' )->willReturnCallback
        (
            function( array $init ) use ( &$listed ) :array
            {
                $listed = $init ;
                return [] ;
            }
        ) ;

        $response = $this->controller( $model , $this->usersModel( $this->caller() ) )->list( $this->callerRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame
        (
            [ FilterParam::KEY => Schema::AGENT , FilterParam::OP => FilterComparator::EQ , FilterParam::VAL => self::CALLER_KEY ] ,
            $listed[ Arango::FILTER ] ?? null
        ) ;
    }

    /**
     * What the caller sent is theirs : both reads go to the model without the authorizer, so that a field kept for those who
     * hold a permission stays in their own activities.
     *
     * @return void
     */
    public function testTheCallerReadsTheirActivitiesWithoutTheAuthorizer() :void
    {
        $inits = [] ;
        $model = $this->model() ;

        $model->method( 'get' )->willReturnCallback( function( array $init ) use ( &$inits ) :object
        {
            $inits[ 'get' ] = $init ;
            return (object) [ Schema::_KEY => self::ACTIVITY_KEY , Schema::AGENT => self::CALLER_KEY ] ;
        }) ;

        $model->method( 'list' )->willReturnCallback( function( array $init ) use ( &$inits ) :array
        {
            $inits[ 'list' ] = $init ;
            return [] ;
        }) ;

        $controller = $this->controller( $model , $this->usersModel( $this->caller() ) ) ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;
        $resolver = $this->createStub( PermissionSubjectResolverInterface::class ) ;

        new ReflectionProperty( $controller , 'capabilityEnforcer'        )->setValue( $controller , $enforcer ) ;
        new ReflectionProperty( $controller , 'permissionSubjectResolver' )->setValue( $controller , $resolver ) ;

        $controller->get ( $this->callerRequest() , new Response() , [ Arango::ID => self::ACTIVITY_KEY ] ) ;
        $controller->list( $this->callerRequest() , new Response() ) ;

        foreach( [ 'get' , 'list' ] as $method )
        {
            $this->assertArrayHasKey( Arango::AUTHORIZER , $inits[ $method ] , $method ) ;
            $this->assertNull( $inits[ $method ][ Arango::AUTHORIZER ] , $method ) ;
        }
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * A request without authenticated caller.
     *
     * @return ServerRequestInterface
     */
    private function anonymousRequest() :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/me/activities' ) ;
    }

    /**
     * Asserts a failure response with its status and details.
     *
     * @param ResponseInterface $response The answer.
     * @param int               $code     The status it must have.
     * @param string            $details  The message it must carry.
     *
     * @return void
     */
    private function assertFailure( ResponseInterface $response , int $code , string $details ) :void
    {
        $this->assertSame( $code , $response->getStatusCode() ) ;
        $this->assertSame( $details , $this->body( $response )[ Output::DETAILS ] ?? null ) ;
    }

    /**
     * Decodes the JSON body of a response.
     *
     * @param ResponseInterface $response The answer.
     *
     * @return array<string, mixed>
     */
    private function body( ResponseInterface $response ) :array
    {
        return json_decode( (string) $response->getBody() , true ) ?? [] ;
    }

    /**
     * The user document of the caller.
     *
     * @return object
     */
    private function caller() :object
    {
        return (object) [ Schema::_KEY => self::CALLER_KEY , Schema::IDENTIFIER => self::CALLER_ID ] ;
    }

    /**
     * A request carrying the authenticated caller.
     *
     * @return ServerRequestInterface
     */
    private function callerRequest() :ServerRequestInterface
    {
        return $this->anonymousRequest()->withAttribute( RequestAttribute::USER_ID , self::CALLER_ID ) ;
    }

    /**
     * Builds the controller through its constructor.
     *
     * @param Documents      $model      The model of the activities.
     * @param Documents|null $usersModel The model of the users, which gives the key of the caller.
     *
     * @return MeActivitiesController
     */
    private function controller( Documents $model , ?Documents $usersModel = null ) :MeActivitiesController
    {
        return new MeActivitiesController
        (
            ControllerContainer::create() ,
            [
                ModelParam::MODEL                   => $model ,
                MeActivitiesController::USERS_MODEL => $usersModel ,
            ]
        ) ;
    }

    /**
     * An activities model double, the reads left to each test.
     *
     * @return Documents
     */
    private function model() :Documents
    {
        return static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'list' , 'foundRows' ])->getStub() ;
    }

    /**
     * A users model answering the given user to any read.
     *
     * @param object|null $user The user, or `null` for an unknown one.
     *
     * @return Documents
     */
    private function usersModel( ?object $user ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;
        $model->method( 'get' )->willReturn( $user ) ;

        return $model ;
    }
}
