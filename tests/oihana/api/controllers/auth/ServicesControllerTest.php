<?php

namespace tests\oihana\api\controllers\auth;

use Casbin\Enforcer;
use Closure;
use RuntimeException;
use Stringable;

use oihana\api\auth\ServiceAlerter;
use oihana\api\controllers\auth\ServicesController;
use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\enums\Output;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\files\enums\FileMimeType;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

use ReflectionClass;
use ReflectionMethod;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\http\RefusalAssertionTrait;

use xyz\oihana\schema\auth\Keyfile;
use xyz\oihana\schema\auth\Permission;
use xyz\oihana\schema\auth\Policy;
use xyz\oihana\schema\auth\Role;
use xyz\oihana\schema\auth\Service;
use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\constants\SessionRevocationReason;

/**
 * Guards the Zitadel failures of the admin services surface : none passes in silence.
 *
 * 🚨 Seen on 2026-10-05 : the Zitadel client was missing, `POST /services` answered 200 and left a
 * row with no Zitadel account, and its key rotation answered a bare `500 Failed to rotate service
 * key` — three different causes, one message, no log line.
 *
 * Each failure now has its own status — 503 the client is not configured, 409 the service has no
 * Zitadel account, 502 Zitadel refused — and what Zitadel answered is logged, never sent : the
 * client only learns which side failed.
 *
 * The values are fictional. Mocks are used as stubs unless a call count is the point of the test.
 */
#[CoversClass( ServicesController::class )]
#[AllowMockObjectsWithoutExpectations]
final class ServicesControllerTest extends TestCase
{
    use RefusalAssertionTrait ;

    private const string SERVICE_KEY    = '100001' ;
    private const string UNKNOWN_KEY    = '100002' ;
    private const string USER_ID        = '200001' ;
    private const string OLD_KEY_ID     = '300001' ;
    private const string NEW_KEY_ID     = '300002' ;
    private const string PROJECT_ID     = '400001' ;
    private const string CALLER_KEY     = '500001' ;
    private const string OWNER_KEY      = '500002' ;
    private const string CALLER_ID      = '600001' ;
    private const string POLICY_KEY     = '700001' ;
    private const string API_KEY        = '800001' ;
    private const string API_IDENTIFIER = 'fictional-api' ;

    /**
     * What Zitadel answered when it refused — must reach the log, never the response.
     */
    private const string ZITADEL_ERROR = '{"code":3,"message":"fictional refusal"}' ;

    /**
     * What the controller logged during the test.
     *
     * @var array<int, array{level: mixed, message: string}>
     */
    private array $records = [] ;

    // ---------------------------------------------------------------- creation

    public function testCreationWithoutZitadelAnswers503AndWritesNothing() :void
    {
        $model = $this->documents() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $controller = $this->controller( $model , null ) ;
        $request    = new ServerRequestFactory()->createServerRequest( 'POST' , '/services' )->withParsedBody( [ 'name' => 'fictional-service' ] ) ;

        $response = $controller->post( $request , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'Zitadel client is not configured' ) ;
        $this->assertRefusal( $response , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::ZITADEL_NOT_CONFIGURED ) ;
    }

    /**
     * The end of a creation reads the new `_key` back from the JSON response
     * and injects the keyfile as JSON : a request asking for CBOR is refused
     * before anything is written.
     */
    public function testCreationAskingForCborAnswers406AndWritesNothing() :void
    {
        $model = $this->documents() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->never() )->method( 'createMachineUser' ) ;

        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/services' )
            ->withHeader( HttpHeader::ACCEPT , FileMimeType::CBOR )
            ->withParsedBody( [ 'name' => 'fictional-service' ] ) ;

        $response = $this->controller( $model , $zitadel )->post( $request , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_ACCEPTABLE , 'This route answers in JSON only' ) ;
    }

    public function testCreationRefusedByZitadelDeletesTheRowAndAnswers502() :void
    {
        $model = $this->documents() ;
        $model->expects( $this->once() )->method( 'delete' )->with( [ Arango::VALUE => self::SERVICE_KEY ] ) ;

        $zitadel = $this->zitadel( status : HttpStatusCode::BAD_REQUEST ) ;
        $zitadel->method( 'createMachineUser' )->willReturn( null ) ;

        $response = $this->completeServiceCreation( $this->controller( $model , $zitadel ) , $this->createdResponse() ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_GATEWAY , 'Zitadel refused the service creation' ) ;
        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
        $this->assertLogged( LogLevel::WARNING , 'HTTP 400' ) ;
        $this->assertLogged( LogLevel::WARNING , 'fictional refusal' ) ;
    }

    public function testCreationWhoseKeyCannotBeReadAnswers500WithoutCallingZitadel() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->never() )->method( 'createMachineUser' ) ;

        $response = $this->completeServiceCreation
        (
            $this->controller( $this->documents() , $zitadel ) ,
            new Response()->withBody( new StreamFactory()->createStream( 'not a JSON body' ) )
        ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'The created service could not be read back' ) ;
        $this->assertLogged( LogLevel::ERROR , 'fictional-service' ) ;
    }

    public function testCreationAcceptedByZitadelInjectsTheKeyfile() :void
    {
        $model = $this->documents() ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'createMachineUser'  )->willReturn( (object) [ 'userId' => self::USER_ID ] ) ;
        $zitadel->method( 'grantUserOnProject' )->willReturn( (object) [] ) ;
        $zitadel->method( 'createUserKey'      )->willReturn( $this->mintedKey() ) ;

        $response = $this->completeServiceCreation( $this->controller( $model , $zitadel ) , $this->createdResponse() ) ;

        $this->assertKeyfileServed( $response ) ;
    }

    // ---------------------------------------------------------------- rotation

    public function testRotatingAnUnknownServiceAnswers404() :void
    {
        $response = $this->rotate( $this->controller( $this->documents( null ) , $this->zitadel() ) ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Service not found' ) ;
    }

    public function testRotatingWithoutZitadelAnswers503() :void
    {
        $response = $this->rotate( $this->controller( $this->documents( $this->service() ) , null ) ) ;

        $this->assertFailure( $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'Zitadel client is not configured' ) ;
        $this->assertRefusal( $response , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::ZITADEL_NOT_CONFIGURED ) ;
    }

    public function testRotatingAServiceWithoutZitadelAccountAnswers409() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->never() )->method( 'createUserKey' ) ;

        $response = $this->rotate( $this->controller( $this->documents( $this->service( identifier : null ) ) , $zitadel ) ) ;

        $this->assertFailure( $response , HttpStatusCode::CONFLICT , 'The service is not linked to a Zitadel account' ) ;
        $this->assertRefusal( $response , HttpStatusCode::CONFLICT , ApiReason::SERVICE_NOT_LINKED ) ;
    }

    public function testRotationRefusedByZitadelAnswers502AndKeepsThePreviousKey() :void
    {
        $model = $this->documents( $this->service() ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        $zitadel = $this->zitadel( status : HttpStatusCode::NOT_FOUND ) ;
        $zitadel->method( 'createUserKey' )->willReturn( null ) ;
        $zitadel->expects( $this->never() )->method( 'deleteUserKey' ) ;

        $response = $this->rotate( $this->controller( $model , $zitadel ) ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_GATEWAY , 'The key rotation failed, the previous key stays valid' ) ;
        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
        $this->assertLogged( LogLevel::WARNING , 'HTTP 404' ) ;
    }

    public function testANewKeyThatCannotBeRecordedIsDeletedAndThePreviousOneKept() :void
    {
        $model = $this->documents( $this->service() ) ;
        $model->method( 'update' )->willThrowException( new RuntimeException( 'fictional write failure' ) ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
        $zitadel->expects( $this->once() )->method( 'deleteUserKey' )->with( self::USER_ID , self::NEW_KEY_ID )->willReturn( true ) ;

        $response = $this->rotate( $this->controller( $model , $zitadel ) ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_GATEWAY , 'The key rotation failed, the previous key stays valid' ) ;
        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
        $this->assertLogged( LogLevel::WARNING , 'fictional write failure' ) ;
        $this->assertLogged( LogLevel::WARNING , 'it was deleted on Zitadel' ) ;
    }

    public function testANewKeyForARowThatIsGoneIsDeletedAndThePreviousOneKept() :void
    {
        $model = $this->documents( $this->service() ) ;
        $model->method( 'update' )->willReturn( null ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
        $zitadel->expects( $this->once() )->method( 'deleteUserKey' )->with( self::USER_ID , self::NEW_KEY_ID )->willReturn( true ) ;

        $response = $this->rotate( $this->controller( $model , $zitadel ) ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_GATEWAY , 'The key rotation failed, the previous key stays valid' ) ;
        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
        $this->assertLogged( LogLevel::WARNING , 'the service row is gone' ) ;
    }

    public function testASuccessfulRotationRecordsTheNewKeyThenRevokesThePreviousOne() :void
    {
        $order = [] ;

        $model = $this->documents( $this->service() ) ;
        $model->expects( $this->once() )->method( 'update' )->willReturnCallback( function() use ( &$order ) :object
        {
            $order[] = 'record' ;
            return $this->service() ;
        }) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
        $zitadel->expects( $this->once() )->method( 'deleteUserKey' )->with( self::USER_ID , self::OLD_KEY_ID )->willReturnCallback( function() use ( &$order ) :bool
        {
            $order[] = 'revoke' ;
            return true ;
        }) ;

        $response = $this->rotate( $this->controller( $model , $zitadel ) ) ;

        $this->assertKeyfileServed( $response ) ;
        $this->assertSame( [ 'record' , 'revoke' ] , $order ) ;
    }

    // ---------------------------------------------------------------- deletion

    public function testDeletingALinkedServiceWithoutZitadelAnswers503AndDeletesNothing() :void
    {
        $model = $this->documents( $this->service() ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $controller = $this->controller( $model , null ) ;
        $request    = new ServerRequestFactory()->createServerRequest( 'DELETE' , '/services/' . self::SERVICE_KEY ) ;

        $response = $controller->delete( $request , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'Zitadel client is not configured' ) ;
        $this->assertRefusal( $response , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::ZITADEL_NOT_CONFIGURED ) ;
    }

    public function testAZitadelAccountAlreadyGoneIsNotAWarning() :void
    {
        $zitadel = $this->zitadel( status : HttpStatusCode::NOT_FOUND ) ;
        $zitadel->method( 'deleteServiceAccount' )->willReturn( false ) ;

        $this->deleteServiceFromZitadel( $this->controller( $this->documents() , $zitadel ) , $this->service() ) ;

        $this->assertLogged( LogLevel::INFO , 'already gone' ) ;
        $this->assertNotLogged( LogLevel::WARNING ) ;
    }

    public function testAZitadelAccountZitadelRefusesToDeleteIsLoggedAsStayingOnZitadel() :void
    {
        $zitadel = $this->zitadel( status : HttpStatusCode::INTERNAL_SERVER_ERROR ) ;
        $zitadel->method( 'deleteServiceAccount' )->willReturn( false ) ;

        $this->deleteServiceFromZitadel( $this->controller( $this->documents() , $zitadel ) , $this->service() ) ;

        $this->assertLogged( LogLevel::WARNING , 'stays on Zitadel' ) ;
        $this->assertLogged( LogLevel::WARNING , 'HTTP 500' ) ;
        $this->assertNotLogged( LogLevel::INFO ) ;
    }

    public function testAServiceWithoutZitadelAccountIsNotSentToZitadel() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->never() )->method( 'deleteServiceAccount' ) ;

        $this->deleteServiceFromZitadel( $this->controller( $this->documents() , $zitadel ) , $this->service( identifier : null ) ) ;

        $this->assertSame( [] , $this->records ) ;
    }

    // ---------------------------------------------------------------- expiration of an edit

    /**
     * The removal an administrator asks for : the null stays in the body, where
     * `Arango::KEEP_NULL` lets it reach the document.
     */
    public function testAnEditNamingTheExpirationNullKeepsTheNull() :void
    {
        $body = $this->prepareExpirationPatch( [ 'name' => 'fictional-service' , 'expiresAt' => null ] ) ;

        $this->assertArrayHasKey( 'expiresAt' , $body , 'an explicit null must stay in the body' ) ;
        $this->assertNull( $body[ 'expiresAt' ] ) ;
        $this->assertSame( 'fictional-service' , $body[ 'name' ] ) ;
    }

    /**
     * An empty string is not a removal : the field leaves the body, the stored value stays.
     */
    public function testAnEditWithAnEmptyExpirationLeavesTheFieldOut() :void
    {
        $this->assertSame
        (
            [ 'name' => 'fictional-service' ] ,
            $this->prepareExpirationPatch( [ 'name' => 'fictional-service' , 'expiresAt' => '' ] )
        ) ;
    }

    /**
     * The default duration belongs to the creation : an edit never falls back on it.
     */
    public function testAnEditNeverFallsBackOnTheDefaultDuration() :void
    {
        $this->assertSame( [] , $this->prepareExpirationPatch( [ 'expiresAt' => '' ] , 'P1Y' ) ) ;

        $body = $this->prepareExpirationPatch( [ 'expiresAt' => null ] , 'P1Y' ) ;

        $this->assertArrayHasKey( 'expiresAt' , $body ) ;
        $this->assertNull( $body[ 'expiresAt' ] ) ;
    }

    public function testAnEditWithADateStoresItInUtc() :void
    {
        $this->assertSame
        (
            [ 'expiresAt' => '2031-01-01T10:00:00Z' ] ,
            $this->prepareExpirationPatch( [ 'expiresAt' => '2031-01-01T12:00:00+02:00' ] )
        ) ;
    }

    public function testAnEditWithADurationStoresADateToCome() :void
    {
        $body = $this->prepareExpirationPatch( [ 'expiresAt' => 'P30D' ] ) ;

        $this->assertIsString( $body[ 'expiresAt' ] ?? null ) ;
        $this->assertGreaterThan( time() , strtotime( $body[ 'expiresAt' ] ) ) ;
    }

    /**
     * A body that never names the expiration is not prepared at all : `patch()` hands it to the
     * parent as it came.
     */
    public function testAnEditThatNeverNamesTheExpirationIsNotPrepared() :void
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'exist' , 'get' , 'update' ] )
            ->getMock() ;

        $model->method( 'exist' )->willReturn( false ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        $controller = $this->getMockBuilder( ServicesController::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'prepareExpirationPatch' ] )
            ->getMock() ;

        new ReflectionClass( ServicesController::class )->getProperty( 'model' )->setValue( $controller , $model ) ;

        $controller->expects( $this->never() )->method( 'prepareExpirationPatch' ) ;

        $request = new ServerRequestFactory()
            ->createServerRequest( 'PATCH' , '/services/' . self::SERVICE_KEY )
            ->withParsedBody( [ 'name' => 'fictional-service' ] ) ;

        $response = $controller->patch( $request , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::NOT_FOUND , $response->getStatusCode() ) ;
    }

    // ---------------------------------------------------------------- unreadable expiration

    /**
     * 🚨 A typo used to be left out in silence : `P30` created a service that never expired, and
     * `tomorrow` was turned into a date. Each of these is now refused, before anything is written.
     */
    #[DataProvider( 'unreadableExpirations' )]
    public function testACreationWithAnUnreadableExpirationAnswers400AndWritesNothing( mixed $expiresAt ) :void
    {
        $model = $this->documents() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->never() )->method( 'createMachineUser' ) ;

        $request = new ServerRequestFactory()
            ->createServerRequest( 'POST' , '/services' )
            ->withParsedBody( [ 'name' => 'fictional-service' , 'expiresAt' => $expiresAt ] ) ;

        $this->assertUnreadableExpiration( $this->controller( $model , $zitadel )->post( $request , new Response() ) ) ;
    }

    #[DataProvider( 'unreadableExpirations' )]
    public function testAnEditWithAnUnreadableExpirationAnswers400AndWritesNothing( mixed $expiresAt ) :void
    {
        $model = $this->documents() ;
        $model->expects( $this->never() )->method( 'update' ) ;

        $request = new ServerRequestFactory()
            ->createServerRequest( 'PATCH' , '/services/' . self::SERVICE_KEY )
            ->withParsedBody( [ 'expiresAt' => $expiresAt ] ) ;

        $this->assertUnreadableExpiration
        (
            $this->controller( $model , null )->patch( $request , new Response() , [ Arango::ID => self::SERVICE_KEY ] )
        ) ;
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unreadableExpirations() :array
    {
        return
        [
            'a truncated duration'       => [ 'P30'                    ] ,
            'a date without a time'      => [ '2031-01-01'             ] ,
            'a date that does not exist' => [ '2031-13-45T00:00:00Z'   ] ,
            'a relative date'            => [ 'tomorrow'               ] ,
            'an offset'                  => [ '+1 week'                ] ,
            'free text'                  => [ 'fictional'              ] ,
            'spaces around a duration'   => [ ' P30D '                 ] ,
            'a number'                   => [ 30                       ] ,
            'a boolean'                  => [ false                    ] ,
            'a fractional duration'      => [ 'PT1.5S'                 ] ,
            'a duration too large'       => [ 'P99999999999999999999Y' ] ,
        ] ;
    }

    // ---------------------------------------------------------------- creation through the constructor

    /**
     * The whole creation, the controller built by its constructor : the API named by its identifier,
     * the caller written as the creator over a forged one, the default duration applied, the policy
     * checked then attached but never written on the row, and the keyfile served with its connection
     * settings, trailing slashes removed.
     */
    public function testACompleteCreationWritesTheRowAttachesThePolicyAndServesTheKeyfile() :void
    {
        $inserted = null ;

        $model = $this->model() ;
        $model->expects( $this->once() )->method( 'insert' )->willReturnCallback( function( array $init ) use ( &$inserted ) :object
        {
            $inserted = $init[ Arango::DOC ] ?? null ;
            return $this->service( identifier : null ) ;
        }) ;
        $model->method( 'get'    )->willReturn( $this->service( identifier : null ) ) ;
        $model->method( 'update' )->willReturn( $this->service() ) ;

        $edges = $this->edges() ;
        $edges->expects( $this->once() )->method( 'insertEdge' )->with( self::SERVICE_KEY , self::POLICY_KEY ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->once() )->method( 'createMachineUser' )->with( ServicesController::ZITADEL_SERVICE_PREFIX . self::SERVICE_KEY , 'fictional-service' )->willReturn( (object) [ Oihana::USER_ID => self::USER_ID ] ) ;
        $zitadel->method( 'grantUserOnProject' )->willReturn( (object) [] ) ;
        $zitadel->method( 'createUserKey'      )->willReturn( $this->mintedKey() ) ;

        $controller = $this->built
        (
            $model ,
            $zitadel ,
            [
                ServicesController::APIS_MODEL           => $this->apis() ,
                ServicesController::DEFAULT_EXPIRATION   => 'P1Y' ,
                ServicesController::ENFORCER             => Enforcer::class ,
                ServicesController::POLICIES_MODEL       => $this->policies() ,
                ServicesController::SERVICE_HAS_POLICIES => $edges ,
                ServicesController::USERS_MODEL          => $this->users( callerLevel : 50 , ownerLevel : 10 ) ,
            ] ,
            [ Enforcer::class => $this->enforcer( [ [ 'n_' . self::CALLER_ID , '' , '/things' , 'GET' , 'allow' ] ] ) ]
        ) ;

        $response = $controller->post
        (
            $this->request
            (
                'POST' ,
                '/services' ,
                [
                    Schema::NAME        => 'fictional-service' ,
                    Schema::IS_PART_OF  => self::API_IDENTIFIER ,
                    Schema::OWNER       => self::OWNER_KEY ,
                    Service::CREATED_BY => 'forged' ,
                    Service::POLICIES   => [ self::POLICY_KEY ] ,
                ]
            ) ,
            new Response()
        ) ;

        $this->assertKeyfileServed( $response ) ;

        $keyfile = $this->servedKeyfile( $response ) ;

        $this->assertSame( 'https://auth.example.com' , $keyfile[ Keyfile::ISSUER       ] ?? null ) ;
        $this->assertSame( 'https://api.example.com'  , $keyfile[ Keyfile::API_BASE_URL ] ?? null ) ;
        $this->assertSame( self::PROJECT_ID           , $keyfile[ Keyfile::AUDIENCE     ] ?? null ) ;

        $this->assertIsArray( $inserted ) ;
        $this->assertSame( self::API_KEY   , $inserted[ Schema::IS_PART_OF  ] ?? null ) ;
        $this->assertSame( self::CALLER_ID , $inserted[ Service::CREATED_BY ] ?? null ) ;
        $this->assertArrayNotHasKey( Service::POLICIES , $inserted ) ;
        $this->assertIsString( $inserted[ Service::EXPIRES_AT ] ?? null ) ;
        $this->assertGreaterThan( strtotime( '+364 days' ) , strtotime( $inserted[ Service::EXPIRES_AT ] ) ) ;
        $this->assertLessThan   ( strtotime( '+367 days' ) , strtotime( $inserted[ Service::EXPIRES_AT ] ) ) ;
    }

    /**
     * An explicit duration is resolved into a date ; the default duration is not consulted.
     */
    public function testACreationWithADurationStoresADateToCome() :void
    {
        $inserted = $this->insertedBy( [ Schema::NAME => 'fictional-service' , Service::EXPIRES_AT => 'P30D' ] ) ;

        $this->assertIsString( $inserted[ Service::EXPIRES_AT ] ?? null ) ;
        $this->assertGreaterThan( strtotime( '+29 days' ) , strtotime( $inserted[ Service::EXPIRES_AT ] ) ) ;
        $this->assertLessThan   ( strtotime( '+31 days' ) , strtotime( $inserted[ Service::EXPIRES_AT ] ) ) ;
    }

    /**
     * No expiration in the body and no default duration : the service is written without one, and
     * a body with no name is created on Zitadel as `unnamed`.
     */
    public function testACreationWithoutExpirationNorDefaultStoresNone() :void
    {
        $inserted = $this->insertedBy( [ Service::EXPIRES_AT => '' ] , expectedName : 'unnamed' ) ;

        $this->assertArrayNotHasKey( Service::EXPIRES_AT , $inserted ) ;
        $this->assertArrayNotHasKey( Service::CREATED_BY , $inserted , 'no caller, no creator' ) ;
    }

    public function testACreationForAnOwnerWhoOutranksTheCallerAnswers403AndWritesNothing() :void
    {
        $model = $this->model() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $controller = $this->built( $model , $this->zitadel() , [ ServicesController::USERS_MODEL => $this->users( callerLevel : 10 , ownerLevel : 50 ) ] ) ;

        $response = $controller->post( $this->request( 'POST' , '/services' , [ Schema::NAME => 'fictional-service' , Schema::OWNER => self::OWNER_KEY ] ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot act on a user whose role level is greater than or equal to yours' ) ;
        $this->assertSame( ApiReason::LEVEL_HIERARCHY_VIOLATION , $this->decoded( $response )[ Output::REASON ] ?? null ) ;
    }

    /**
     * An unknown owner is not the guard's business : the body validation reports it.
     */
    public function testACreationForAnUnknownOwnerLeavesTheLevelGuardOut() :void
    {
        $inserted = $this->insertedBy
        (
            [ Schema::NAME => 'fictional-service' , Schema::OWNER => self::OWNER_KEY ] ,
            init : [ ServicesController::USERS_MODEL => $this->users( callerLevel : 10 , ownerLevel : null ) ]
        ) ;

        $this->assertSame( self::OWNER_KEY , $inserted[ Schema::OWNER ] ?? null ) ;
    }

    public function testACreationWithAPolicyTheCallerDoesNotHoldAnswers403AndWritesNothing() :void
    {
        $model = $this->model() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $controller = $this->built
        (
            $model ,
            $this->zitadel() ,
            [
                ServicesController::ENFORCER       => Enforcer::class ,
                ServicesController::POLICIES_MODEL => $this->policies() ,
            ] ,
            [ Enforcer::class => $this->enforcer( [] ) ]
        ) ;

        $response = $controller->post( $this->request( 'POST' , '/services' , [ Schema::NAME => 'fictional-service' , Service::POLICIES => [ self::POLICY_KEY ] ] ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'You do not have permission "things:list" required by policy "fictional-policy"' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::PERMISSION_NOT_HELD , [ ApiRefusalField::PERMISSION => 'things:list' , ApiRefusalField::POLICY => 'fictional-policy' ] ) ;
    }

    public function testACreationTheDatabaseDoesNotWriteIsNeverSentToZitadel() :void
    {
        $model = $this->model() ;
        $model->method( 'insert' )->willReturn( null ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->never() )->method( 'createMachineUser' ) ;

        $response = $this->built( $model , $zitadel )->post( $this->request( 'POST' , '/services' , [ Schema::NAME => 'fictional-service' ] ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'The document was not created' ) ;
    }

    public function testACreationWhoseApiLookupThrowsAnswers500() :void
    {
        $apis = $this->documentsWith( [ 'get' ] ) ;
        $apis->method( 'get' )->willThrowException( new RuntimeException( 'fictional read failure' ) ) ;

        $controller = $this->built( $this->model() , $this->zitadel() , [ ServicesController::APIS_MODEL => $apis ] ) ;

        $response = $controller->post( $this->request( 'POST' , '/services' , [ Schema::NAME => 'fictional-service' , Schema::IS_PART_OF => self::API_IDENTIFIER ] ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'fictional read failure' ) ;
    }

    // ---------------------------------------------------------------- deletion through the constructor

    public function testDeletingAProtectedServiceAnswers403AndDeletesNothing() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->service( protected : true ) ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $response = $this->built( $model , $this->zitadel() )->delete( $this->request( 'DELETE' , '/services/' . self::SERVICE_KEY ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot delete the protected service "fictional-service"' ) ;
    }

    /**
     * 🚨 A protected service named by the `id` query parameter is refused like one named by
     * the route : neither Zitadel nor the row is touched.
     */
    public function testDeletingAProtectedServiceNamedByTheQueryStringAnswers403() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->service( protected : true ) ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->never() )->method( 'deleteServiceAccount' ) ;

        $request  = $this->request( 'DELETE' , '/services' )->withQueryParams( [ Arango::ID => self::SERVICE_KEY ] ) ;
        $response = $this->built( $model , $zitadel )->delete( $request , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot delete the protected service "fictional-service"' ) ;
    }

    public function testDeletingALinkedServiceRemovesItsZitadelAccountThenItsRow() :void
    {
        $order = [] ;

        $model = $this->model() ;
        $model->method( 'get'   )->willReturn( $this->service() ) ;
        $model->method( 'exist' )->willReturn( true ) ;
        $model->expects( $this->once() )->method( 'delete' )->willReturnCallback( function() use ( &$order ) :object
        {
            $order[] = 'row' ;
            return $this->service() ;
        }) ;

        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->once() )->method( 'deleteServiceAccount' )->with( self::USER_ID )->willReturnCallback( function() use ( &$order ) :bool
        {
            $order[] = 'zitadel' ;
            return true ;
        }) ;

        $response = $this->built( $model , $zitadel )->delete( $this->request( 'DELETE' , '/services/' . self::SERVICE_KEY ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [ 'zitadel' , 'row' ] , $order ) ;
        $this->assertLogged( LogLevel::INFO , 'Zitadel Service Account deleted' ) ;
    }

    /**
     * Several services at once : an id no row answers is skipped, the others are deleted.
     */
    public function testDeletingSeveralServicesSkipsTheUnknownOnes() :void
    {
        $model = $this->model() ;
        $model->method( 'get'    )->willReturnCallback( fn( array $init ) :?object => ( $init[ Arango::VALUE ] ?? null ) === self::SERVICE_KEY ? $this->service() : null ) ;
        $model->method( 'exist'  )->willReturn( true ) ;
        $model->method( 'delete' )->willReturn( [ $this->service() ] ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->once() )->method( 'deleteServiceAccount' )->with( self::USER_ID )->willReturn( true ) ;

        $response = $this->built( $model , $zitadel )->delete
        (
            $this->request( 'DELETE' , '/services' ) ,
            new Response() ,
            [ Arango::ID => [ self::SERVICE_KEY , self::UNKNOWN_KEY ] ]
        ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [ self::SERVICE_KEY ] , $this->decoded( $response )[ Output::RESULT ] ?? null ) ;
    }

    public function testDeletingWithoutAnIdAnswers400() :void
    {
        $model = $this->model() ;
        $model->expects( $this->never() )->method( 'get' ) ;

        $response = $this->built( $model , $this->zitadel() )->delete( $this->request( 'DELETE' , '/services' ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'No document ID provided.' ) ;
    }

    public function testAZitadelDeletionThatThrowsIsLoggedAndTheRowIsStillDeleted() :void
    {
        $model = $this->model() ;
        $model->method( 'get'   )->willReturn( $this->service() ) ;
        $model->method( 'exist' )->willReturn( true ) ;
        $model->expects( $this->once() )->method( 'delete' )->willReturn( $this->service() ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'deleteServiceAccount' )->willThrowException( new RuntimeException( 'fictional transport failure' ) ) ;

        $response = $this->built( $model , $zitadel )->delete( $this->request( 'DELETE' , '/services/' . self::SERVICE_KEY ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertLogged( LogLevel::WARNING , 'stays on Zitadel: fictional transport failure' ) ;
    }

    public function testADeletionWhoseLookupThrowsAnswers500() :void
    {
        $response = $this->built( $this->failingModel() , $this->zitadel() )->delete( $this->request( 'DELETE' , '/services/' . self::SERVICE_KEY ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'fictional read failure' ) ;
    }

    // ---------------------------------------------------------------- edition through the constructor

    public function testDeactivatingAProtectedServiceAnswers403AndWritesNothing() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->service( protected : true ) ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        $response = $this->built( $model , null )->patch( $this->request( 'PATCH' , '/services/' . self::SERVICE_KEY , [ Schema::ACTIVE => false ] ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot deactivate the protected service "fictional-service"' ) ;
    }

    /**
     * A deactivation writes its audit fields once the edit succeeded : when, by whom, and why.
     */
    public function testADeactivationWritesWhoDisabledTheServiceAndWhy() :void
    {
        $updates = [] ;

        $model = $this->model() ;
        $model->method( 'get'    )->willReturn( $this->service() ) ;
        $model->method( 'exist'  )->willReturn( true ) ;
        $model->expects( $this->exactly( 2 ) )->method( 'update' )->willReturnCallback( function( array $init ) use ( &$updates ) :object
        {
            $updates[] = $init ;
            return $this->service() ;
        }) ;

        $response = $this->built( $model , null )->patch
        (
            $this->request( 'PATCH' , '/services/' . self::SERVICE_KEY , [ Schema::ACTIVE => false , Service::DISABLED_REASON => 'fictional-reason' ] ) ,
            new Response() ,
            [ Arango::ID => self::SERVICE_KEY ]
        ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

        $audit = $updates[ 1 ] ?? [] ;

        $this->assertSame( Schema::_KEY     , $audit[ Arango::KEY   ] ?? null ) ;
        $this->assertSame( self::SERVICE_KEY , $audit[ Arango::VALUE ] ?? null ) ;
        $this->assertSame( self::CALLER_ID   , $audit[ Arango::DOC   ][ Service::DISABLED_BY     ] ?? null ) ;
        $this->assertSame( 'fictional-reason' , $audit[ Arango::DOC  ][ Service::DISABLED_REASON ] ?? null ) ;
        $this->assertIsString( $audit[ Arango::DOC ][ Service::DISABLED_AT ] ?? null ) ;
    }

    /**
     * The audit write is best-effort : when it fails, the deactivation stands and the failure is
     * logged. With no reason in the body, the reason is the default one.
     */
    public function testADeactivationWhoseAuditWriteFailsIsLoggedAndStands() :void
    {
        $updates = [] ;

        $model = $this->model() ;
        $model->method( 'get'    )->willReturn( $this->service() ) ;
        $model->method( 'exist'  )->willReturn( true ) ;
        $model->method( 'update' )->willReturnCallback( function( array $init ) use ( &$updates ) :object
        {
            $updates[] = $init ;

            if( count( $updates ) > 1 )
            {
                throw new RuntimeException( 'fictional write failure' ) ;
            }

            return $this->service() ;
        }) ;

        $response = $this->built( $model , null )->patch
        (
            $this->request( 'PATCH' , '/services/' . self::SERVICE_KEY , [ Schema::ACTIVE => false ] ) ,
            new Response() ,
            [ Arango::ID => self::SERVICE_KEY ]
        ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( SessionRevocationReason::ADMIN_REVOKED , $updates[ 1 ][ Arango::DOC ][ Service::DISABLED_REASON ] ?? null ) ;
        $this->assertLogged( LogLevel::WARNING , 'Failed to write disable audit fields on service ' . self::SERVICE_KEY . ': fictional write failure' ) ;
    }

    public function testAnEditWithADurationWritesADateToCome() :void
    {
        $written = null ;

        $model = $this->model() ;
        $model->method( 'get'    )->willReturn( $this->service() ) ;
        $model->method( 'exist'  )->willReturn( true ) ;
        $model->expects( $this->once() )->method( 'update' )->willReturnCallback( function( array $init ) use ( &$written ) :object
        {
            $written = $init[ Arango::DOC ] ?? null ;
            return $this->service() ;
        }) ;

        $response = $this->built( $model , null )->patch
        (
            $this->request( 'PATCH' , '/services/' . self::SERVICE_KEY , [ Service::EXPIRES_AT => 'P30D' ] ) ,
            new Response() ,
            [ Arango::ID => self::SERVICE_KEY ]
        ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertIsArray( $written ) ;
        $this->assertIsString( $written[ Service::EXPIRES_AT ] ?? null ) ;
        $this->assertGreaterThan( time() , strtotime( $written[ Service::EXPIRES_AT ] ) ) ;
    }

    public function testADeactivationWhoseLookupThrowsAnswers500() :void
    {
        $response = $this->built( $this->failingModel() , null )->patch
        (
            $this->request( 'PATCH' , '/services/' . self::SERVICE_KEY , [ Schema::ACTIVE => false ] ) ,
            new Response() ,
            [ Arango::ID => self::SERVICE_KEY ]
        ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'fictional read failure' ) ;
    }

    public function testARotationWhoseLookupThrowsAnswers500() :void
    {
        $response = $this->rotate( $this->built( $this->failingModel() , $this->zitadel() ) ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'fictional read failure' ) ;
    }

    // ---------------------------------------------------------------- the level of the owner

    /**
     * The three writes of a service : its new key, its edit, its removal.
     *
     * @return array<string, array{0:string}>
     */
    public static function writes() :array
    {
        return [ 'a new key' => [ 'rotateKey' ] , 'an edit' => [ 'patch' ] , 'a removal' => [ 'delete' ] ] ;
    }

    #[DataProvider( 'writes' )]
    public function testAServiceWhoseOwnerIsNotBelowTheCallerIsNotWritten( string $write ) :void
    {
        foreach( [ 50 , 10 ] as $callerLevel )
        {
            $response = $this->writtenBy( $write , $this->users( callerLevel : $callerLevel , ownerLevel : 50 ) , written : false ) ;

            $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot act on a user whose role level is greater than or equal to yours' ) ;
            $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::LEVEL_HIERARCHY_VIOLATION , [ ApiRefusalField::ACTOR_LEVEL => $callerLevel , ApiRefusalField::TARGET_LEVEL => 50 ] ) ;
        }
    }

    #[DataProvider( 'writes' )]
    public function testAServiceWhoseOwnerIsBelowTheCallerIsWritten( string $write ) :void
    {
        $response = $this->writtenBy( $write , $this->users( callerLevel : 100 , ownerLevel : 50 ) ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    /**
     * Nobody is above their own level : the owner of a service keeps it in hand.
     */
    #[DataProvider( 'writes' )]
    public function testTheOwnerOfAServiceWritesIt( string $write ) :void
    {
        $response = $this->writtenBy( $write , $this->users( callerLevel : 50 , ownerLevel : 50 , ownerIdentifier : self::CALLER_ID ) ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    /**
     * No account, no level : a service whose owner is gone, or that never had one, can still be written.
     */
    #[DataProvider( 'writes' )]
    public function testAServiceWithoutAnAccountToCompareIsWritten( string $write ) :void
    {
        foreach( [ self::OWNER_KEY , null ] as $owner )
        {
            $response = $this->writtenBy( $write , $this->users( callerLevel : 10 , ownerLevel : null ) , owner : $owner ) ;

            $this->assertInstanceOf( ResponseInterface::class , $response ) ;
            $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        }
    }

    /**
     * Several services at once : one the caller cannot touch refuses the whole request, before Zitadel is asked anything.
     */
    public function testOneServiceOutOfReachRefusesTheRemovalOfAll() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturnCallback( fn( array $init ) :object => $this->service( owner : ( $init[ Arango::VALUE ] ?? null ) === self::SERVICE_KEY ? self::CALLER_KEY : self::OWNER_KEY ) ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->never() )->method( 'deleteServiceAccount' ) ;

        $users = $this->documentsWith( [ 'get' ] ) ;
        $users->method( 'get' )->willReturnCallback( fn( array $init ) :object => in_array( $init[ Arango::VALUE ] ?? null , [ self::CALLER_ID , self::CALLER_KEY ] , true )
            ? (object) [ Schema::_KEY => self::CALLER_KEY , Schema::IDENTIFIER => self::CALLER_ID , User::ROLES => [ (object) [ Role::LEVEL => 50 ] ] ]
            : (object) [ Schema::_KEY => self::OWNER_KEY  , Schema::IDENTIFIER => self::USER_ID   , User::ROLES => [ (object) [ Role::LEVEL => 50 ] ] ] ) ;

        $request  = $this->request( 'DELETE' , '/services' )->withQueryParams( [ Arango::ID => self::SERVICE_KEY . ',' . self::UNKNOWN_KEY ] ) ;
        $response = $this->built( $model , $zitadel , [ ServicesController::USERS_MODEL => $users ] )->delete( $request , new Response() ) ;

        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::LEVEL_HIERARCHY_VIOLATION , [ ApiRefusalField::ACTOR_LEVEL => 50 , ApiRefusalField::TARGET_LEVEL => 50 ] ) ;
    }

    // ---------------------------------------------------------------- helpers

    // ---------------------------------------------------------------- the alerts

    public function testACreatedServiceIsToldOnceItWorks() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'createMachineUser'  )->willReturn( (object) [ Oihana::USER_ID => self::USER_ID ] ) ;
        $zitadel->method( 'grantUserOnProject' )->willReturn( (object) [] ) ;
        $zitadel->method( 'createUserKey'      )->willReturn( $this->mintedKey() ) ;

        $alerter = $this->createMock( ServiceAlerter::class ) ;
        $alerter->expects( $this->once() )->method( 'onCreated' )->with( self::SERVICE_KEY ) ;

        $controller = $this->built( $this->documents() , $zitadel , [ ServicesController::SERVICE_ALERTER => $alerter ] ) ;

        $this->assertKeyfileServed( $this->completeServiceCreation( $controller , $this->createdResponse() ) ) ;
    }

    public function testACreationRefusedByZitadelIsNotTold() :void
    {
        $zitadel = $this->zitadel( status : HttpStatusCode::NOT_FOUND ) ;
        $zitadel->method( 'createMachineUser' )->willReturn( null ) ;

        $alerter = $this->createMock( ServiceAlerter::class ) ;
        $alerter->expects( $this->never() )->method( 'onCreated' ) ;

        $controller = $this->built( $this->documents() , $zitadel , [ ServicesController::SERVICE_ALERTER => $alerter ] ) ;

        $this->completeServiceCreation( $controller , $this->createdResponse() ) ;
    }

    public function testARenewedKeyIsToldAndWhetherTheEarlierOneIsGone() :void
    {
        foreach( [ true , false ] as $deleted )
        {
            $model = $this->documents( $this->service() ) ;
            $model->method( 'update' )->willReturn( $this->service() ) ;

            $zitadel = $this->zitadel() ;
            $zitadel->method( 'createUserKey' )->willReturn( $this->mintedKey() ) ;
            $zitadel->method( 'deleteUserKey' )->willReturn( $deleted ) ;
            $zitadel->method( 'listUserKeys'  )->willReturn( [] ) ;

            $alerter = $this->createMock( ServiceAlerter::class ) ;
            $alerter->expects( $this->once() )->method( 'onKeyRenewed' )->with( self::SERVICE_KEY , $deleted ) ;

            $this->assertKeyfileServed( $this->rotate( $this->built( $model , $zitadel , [ ServicesController::SERVICE_ALERTER => $alerter ] ) ) ) ;
        }
    }

    public function testAKeyThatCouldNotBeRenewedIsNotTold() :void
    {
        $zitadel = $this->zitadel( status : HttpStatusCode::NOT_FOUND ) ;
        $zitadel->method( 'createUserKey' )->willReturn( null ) ;

        $alerter = $this->createMock( ServiceAlerter::class ) ;
        $alerter->expects( $this->never() )->method( 'onKeyRenewed' ) ;

        $response = $this->rotate( $this->built( $this->documents( $this->service() ) , $zitadel , [ ServicesController::SERVICE_ALERTER => $alerter ] ) ) ;

        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
    }

    /**
     * The service is read before it is written, for the two to be compared.
     */
    public function testAChangeIsToldWithWhatTheServiceAllowedBefore() :void
    {
        $order  = [] ;
        $before = (object) [ Service::ALLOWED_IPS => [ '192.0.2.1' ] ] ;

        $model = $this->model() ;
        $model->method( 'get'    )->willReturn( $this->service() ) ;
        $model->method( 'exist'  )->willReturn( true ) ;
        $model->method( 'update' )->willReturnCallback( function() use ( &$order ) :object { $order[] = 'update' ; return $this->service() ; } ) ;

        $alerter = $this->createMock( ServiceAlerter::class ) ;
        $alerter->expects( $this->once() )->method( 'snapshot'  )->with( self::SERVICE_KEY )->willReturnCallback( static function() use ( &$order , $before ) :object { $order[] = 'snapshot' ; return $before ; } ) ;
        $alerter->expects( $this->once() )->method( 'onChanged' )->with( self::SERVICE_KEY , $before )->willReturnCallback( static function() use ( &$order ) :void { $order[] = 'told' ; } ) ;

        $response = $this->built( $model , null , [ ServicesController::SERVICE_ALERTER => $alerter ] )
                         ->patch( $this->request( 'PATCH' , '/services/' . self::SERVICE_KEY , [ Schema::NAME => 'another-name' ] ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [ 'snapshot' , 'update' , 'told' ] , $order ) ;
    }

    public function testAChangeThatIsRefusedIsNotTold() :void
    {
        $model = $this->model() ;
        $model->method( 'get'   )->willReturn( null ) ;
        $model->method( 'exist' )->willReturn( false ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        $alerter = $this->createMock( ServiceAlerter::class ) ;
        $alerter->expects( $this->never() )->method( 'onChanged' ) ;

        $response = $this->built( $model , null , [ ServicesController::SERVICE_ALERTER => $alerter ] )
                         ->patch( $this->request( 'PATCH' , '/services/' . self::UNKNOWN_KEY , [ Schema::NAME => 'another-name' ] ) , new Response() , [ Arango::ID => self::UNKNOWN_KEY ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::NOT_FOUND , $response->getStatusCode() ) ;
    }

    /**
     * The `apis` model : the fictional API is found by its identifier, never by a `_key`.
     */
    private function apis() :Documents&MockObject
    {
        $apis = $this->documentsWith( [ 'get' ] ) ;

        $apis->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => ( $init[ Arango::KEY ] ?? null ) === Schema::IDENTIFIER
                ? (object) [ Schema::_KEY => self::API_KEY ]
                : null
        ) ;

        return $apis ;
    }

    /**
     * A failure : its status, its `details`, a single JSON envelope, and nothing Zitadel said.
     */
    private function assertFailure( mixed $response , int $status , string $details ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( $status , $response->getStatusCode() ) ;

        $raw  = (string) $response->getBody() ;
        $body = json_decode( $raw , true ) ;

        $this->assertIsArray( $body , 'the failure must be a single JSON envelope' ) ;
        $this->assertSame( $details , $body[ 'details' ] ?? null ) ;
        $this->assertStringNotContainsString( 'fictional refusal' , $raw ) ;
    }

    /**
     * A success carrying the new key : its `keyId`, and the private key of its keyfile.
     */
    private function assertKeyfileServed( mixed $response ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

        $body    = json_decode( (string) $response->getBody() , true ) ;
        $result  = is_array( $body ) && is_array( $body[ 'result' ] ?? null ) ? $body[ 'result' ] : [] ;
        $keyfile = is_array( $result[ 'keyfile' ] ?? null ) ? $result[ 'keyfile' ] : [] ;

        $this->assertSame( self::NEW_KEY_ID , $result[ 'keyId' ] ?? null ) ;
        $this->assertSame( 'fictional-private-key' , $keyfile[ 'key' ] ?? null ) ;
    }

    private function assertLogged( string $level , string $fragment ) :void
    {
        foreach( $this->records as $record )
        {
            if( $record[ 'level' ] === $level && str_contains( $record[ 'message' ] , $fragment ) )
            {
                $this->addToAssertionCount( 1 ) ;
                return ;
            }
        }

        $this->fail( "no $level log line contains \"$fragment\"" ) ;
    }

    private function assertNotLogged( string $level ) :void
    {
        $this->assertSame( [] , array_filter( $this->records , fn( array $record ) :bool => $record[ 'level' ] === $level ) ) ;
    }

    /**
     * The refusal of an unreadable `expiresAt` : 400, its reason, its message under the field.
     */
    private function assertUnreadableExpiration( mixed $response ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertSame( ApiReason::EXPIRATION_INVALID , $body[ 'reason' ] ?? null ) ;
        $this->assertIsString( $body[ 'details' ] ?? null ) ;
        $this->assertSame( $body[ 'details' ] , $body[ 'errors' ][ 'expiresAt' ] ?? null ) ;
    }

    /**
     * A controller built by its constructor, with its Zitadel settings — trailing slashes included —
     * and a recording logger.
     *
     * @param array<string, mixed> $init    The init entries on top of the model, the client and the settings.
     * @param array<string, mixed> $entries The container entries the init names, such as the enforcer.
     */
    private function built( Documents $model , ?ZitadelClient $zitadel , array $init = [] , array $entries = [] ) :ServicesController
    {
        $controller = new ServicesController
        (
            ControllerContainer::create( $entries ) ,
            [
                Arango::MODEL                          => $model ,
                ServicesController::API_BASE_URL       => 'https://api.example.com/' ,
                ServicesController::ZITADEL_CLIENT     => $zitadel ,
                ServicesController::ZITADEL_ISSUER     => 'https://auth.example.com/' ,
                ServicesController::ZITADEL_PROJECT_ID => self::PROJECT_ID ,
            ]
            + $init
        ) ;

        $controller->setLogger( $this->logger() ) ;

        return $controller ;
    }

    /**
     * Calls the protected end of a creation, as `post()` does after a successful insert.
     */
    private function completeServiceCreation( ServicesController $controller , ResponseInterface $created ) :mixed
    {
        return new ReflectionMethod( $controller , 'completeServiceCreation' )->invoke
        (
            $controller ,
            new ServerRequestFactory()->createServerRequest( 'POST' , '/services' ) ,
            $created ,
            'fictional-service' ,
            []
        ) ;
    }

    /**
     * A controller built without its DI constructor, with its Zitadel settings and a recording logger.
     */
    private function controller( Documents $model , ?ZitadelClient $zitadel ) :ServicesController
    {
        $reflection = new ReflectionClass( ServicesController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $reflection->getProperty( 'model'            )->setValue( $controller , $model ) ;
        $reflection->getProperty( 'zitadelClient'    )->setValue( $controller , $zitadel ) ;
        $reflection->getProperty( 'apiBaseUrl'       )->setValue( $controller , 'https://api.example.com' ) ;
        $reflection->getProperty( 'zitadelIssuer'    )->setValue( $controller , 'https://auth.example.com' ) ;
        $reflection->getProperty( 'zitadelProjectId' )->setValue( $controller , self::PROJECT_ID ) ;

        $controller->setLogger( $this->logger() ) ;

        return $controller ;
    }

    /**
     * The response of a successful insert, as `parent::post()` writes it.
     */
    private function createdResponse() :ResponseInterface
    {
        $body = json_encode( [ 'status' => 'success' , 'result' => [ '_key' => self::SERVICE_KEY , 'name' => 'fictional-service' ] ] ) ;

        return new Response()->withBody( new StreamFactory()->createStream( (string) $body ) ) ;
    }

    /**
     * The JSON body of a response, as an array.
     *
     * @return array<array-key, mixed>
     */
    private function decoded( mixed $response ) :array
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $body ) ? $body : [] ;
    }

    private function deleteServiceFromZitadel( ServicesController $controller , object $service ) :void
    {
        new ReflectionMethod( $controller , 'deleteServiceFromZitadel' )->invoke( $controller , $service ) ;
    }

    /**
     * The services model, `get()` answering the given document.
     */
    private function documents( ?object $service = null ) :Documents&MockObject
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' , 'insert' , 'update' , 'delete' ] )
            ->getMock() ;

        $model->method( 'get' )->willReturn( $service ) ;

        return $model ;
    }

    /**
     * A Documents model whose given methods are doubled.
     *
     * @param list<string> $methods The doubled methods.
     */
    private function documentsWith( array $methods ) :Documents&MockObject
    {
        return $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( $methods )
            ->getMock() ;
    }

    /**
     * The `service_has_policies` edges model.
     */
    private function edges() :Edges&MockObject
    {
        return $this->getMockBuilder( Edges::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'insertEdge' ] )
            ->getMock() ;
    }

    /**
     * A Casbin enforcer granting the caller the given permission rows.
     *
     * @param list<list<string>> $permissions The rows `[ subject , domain , object , action , effect ]`.
     */
    private function enforcer( array $permissions ) :Enforcer
    {
        $enforcer = $this->createStub( Enforcer::class ) ;

        $enforcer->method( 'getImplicitPermissionsForUser' )->willReturn( $permissions ) ;

        return $enforcer ;
    }

    /**
     * The services model, every lookup throwing.
     */
    private function failingModel() :Documents&MockObject
    {
        $model = $this->model() ;

        $model->method( 'get' )->willThrowException( new RuntimeException( 'fictional read failure' ) ) ;

        return $model ;
    }

    /**
     * Posts the body as an anonymous caller, Zitadel accepting, and returns the document handed to the insert.
     *
     * @param array<string, mixed> $body         The request body.
     * @param string               $expectedName The name the Machine User must be created with.
     * @param array<string, mixed> $init         The init entries of the controller.
     *
     * @return array<array-key, mixed>
     */
    private function insertedBy( array $body , string $expectedName = 'fictional-service' , array $init = [] ) :array
    {
        $inserted = null ;

        $model = $this->model() ;
        $model->method( 'insert' )->willReturnCallback( function( array $init ) use ( &$inserted ) :object
        {
            $inserted = $init[ Arango::DOC ] ?? null ;
            return $this->service( identifier : null ) ;
        }) ;
        $model->method( 'get'    )->willReturn( $this->service( identifier : null ) ) ;
        $model->method( 'update' )->willReturn( $this->service() ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->once() )->method( 'createMachineUser' )->with( $this->anything() , $expectedName )->willReturn( (object) [ Oihana::USER_ID => self::USER_ID ] ) ;
        $zitadel->method( 'grantUserOnProject' )->willReturn( (object) [] ) ;
        $zitadel->method( 'createUserKey'      )->willReturn( $this->mintedKey() ) ;

        $response = $this->built( $model , $zitadel , $init )->post( $this->request( 'POST' , '/services' , $body , caller : null ) , new Response() ) ;

        $this->assertKeyfileServed( $response ) ;
        $this->assertIsArray( $inserted ) ;

        return $inserted ;
    }

    /**
     * A logger keeping its lines in `$records`.
     */
    private function logger() :AbstractLogger
    {
        return new class( $this->record( ... ) ) extends AbstractLogger
        {
            public function __construct( private readonly Closure $record ) {}

            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                ( $this->record )( $level , (string) $message ) ;
            }
        } ;
    }

    /**
     * A key as `ZitadelClient::createUserKey()` returns it.
     */
    private function mintedKey() :object
    {
        return (object)
        [
            'keyId'   => self::NEW_KEY_ID ,
            'keyfile' =>
            [
                'type'   => 'serviceaccount' ,
                'keyId'  => self::NEW_KEY_ID ,
                'key'    => 'fictional-private-key' ,
                'userId' => self::USER_ID ,
            ] ,
        ] ;
    }

    /**
     * The services model of a controller built by its constructor : every call a route makes is doubled.
     */
    private function model() :Documents&MockObject
    {
        return $this->documentsWith( [ 'delete' , 'exist' , 'get' , 'insert' , 'update' ] ) ;
    }

    /**
     * The `policies` model : one policy granting the listing of the things.
     */
    private function policies() :Documents&MockObject
    {
        $policies = $this->documentsWith( [ 'get' ] ) ;

        $policies->method( 'get' )->willReturn
        (
            (object)
            [
                Schema::NAME        => 'fictional-policy' ,
                Policy::PERMISSIONS =>
                [
                    (object)
                    [
                        Permission::SUBJECT => 'things:list' ,
                        Permission::OBJECT  => '/things' ,
                        Permission::ACTION  => 'GET' ,
                    ] ,
                ] ,
            ]
        ) ;

        return $policies ;
    }

    /**
     * Calls the protected preparation of the `expiresAt` of an edit, as `patch()` does.
     *
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    private function prepareExpirationPatch( array $body , ?string $defaultExpiration = null ) :array
    {
        $controller = $this->controller( $this->documents() , null ) ;

        new ReflectionClass( ServicesController::class )
            ->getProperty( 'defaultExpiration' )
            ->setValue( $controller , $defaultExpiration ) ;

        return new ReflectionMethod( $controller , 'prepareExpirationPatch' )->invoke( $controller , $body ) ;
    }

    private function record( mixed $level , string $message ) :void
    {
        $this->records[] = [ 'level' => $level , 'message' => $message ] ;
    }

    /**
     * A request, its body parsed, sent by the caller unless told otherwise.
     *
     * @param array<string, mixed>|null $body The parsed body.
     */
    private function request( string $method , string $path , ?array $body = null , ?string $caller = self::CALLER_ID ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( $method , $path )->withParsedBody( $body ) ;

        return $caller === null ? $request : $request->withAttribute( RequestAttribute::USER_ID , $caller ) ;
    }

    private function rotate( ServicesController $controller ) :mixed
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/services/' . self::SERVICE_KEY . '/rotate-key' ) ;

        return $controller->rotateKey( $request , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;
    }

    /**
     * The keyfile a success carries.
     *
     * @return array<array-key, mixed>
     */
    private function servedKeyfile( mixed $response ) :array
    {
        $keyfile = $this->decoded( $response )[ Output::RESULT ][ Service::KEYFILE ] ?? null ;

        return is_array( $keyfile ) ? $keyfile : [] ;
    }

    /**
     * A service document, linked to Zitadel unless told otherwise.
     */
    private function service( ?string $identifier = self::USER_ID , bool $protected = false , ?string $owner = null ) :object
    {
        return (object)
        [
            Schema::_KEY       => self::SERVICE_KEY ,
            Schema::NAME       => 'fictional-service' ,
            Schema::IDENTIFIER => $identifier ,
            Service::KEY_ID    => self::OLD_KEY_ID ,
            Service::CLIENT_ID => self::OLD_KEY_ID ,
            Service::PROTECTED => $protected ,
            Schema::OWNER      => $owner ,
        ] ;
    }

    /**
     * The `users` model : the caller found by its identifier, the owner by its `_key`, each with one role.
     *
     * @param int      $callerLevel     The level of the caller's role.
     * @param int|null $ownerLevel      The level of the owner's role, null when no owner exists.
     * @param string   $ownerIdentifier The Zitadel account of the owner.
     */
    private function users( int $callerLevel , ?int $ownerLevel , string $ownerIdentifier = self::USER_ID ) :Documents&MockObject
    {
        $users = $this->documentsWith( [ 'get' ] ) ;

        $users->method( 'get' )->willReturnCallback( function( array $init ) use ( $callerLevel , $ownerLevel , $ownerIdentifier ) :?object
        {
            if( ( $init[ Arango::KEY ] ?? null ) === Schema::IDENTIFIER )
            {
                return (object) [ Schema::_KEY => self::CALLER_KEY , User::ROLES => [ (object) [ Role::LEVEL => $callerLevel ] ] ] ;
            }

            return $ownerLevel === null ? null : (object) [ Schema::_KEY => self::OWNER_KEY , Schema::IDENTIFIER => $ownerIdentifier , User::ROLES => [ (object) [ Role::LEVEL => $ownerLevel ] ] ] ;
        }) ;

        return $users ;
    }

    /**
     * Sends one of the writes of a service, as the caller, and holds it to what must reach the row and Zitadel.
     *
     * @param string      $write   The method of the controller.
     * @param Documents   $users   The users model.
     * @param string|null $owner   The key of the owner of the service.
     * @param bool        $written Whether the service must be written.
     */
    private function writtenBy( string $write , Documents $users , ?string $owner = self::OWNER_KEY , bool $written = true ) :mixed
    {
        $service = $this->service( owner : $owner ) ;

        $model = $this->model() ;
        $model->method( 'get'   )->willReturn( $service ) ;
        $model->method( 'exist' )->willReturn( true ) ;
        $model->expects( $written && $write !== 'delete' ? $this->once() : $this->never() )->method( 'update' )->willReturn( $service ) ;
        $model->expects( $written && $write === 'delete' ? $this->once() : $this->never() )->method( 'delete' )->willReturn( $service ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->expects( $written && $write === 'rotateKey' ? $this->once() : $this->never() )->method( 'createUserKey'        )->willReturn( $this->mintedKey() ) ;
        $zitadel->expects( $written && $write === 'delete'    ? $this->once() : $this->never() )->method( 'deleteServiceAccount' )->willReturn( true ) ;

        $request = $this->request( $write === 'patch' ? 'PATCH' : 'POST' , '/services/' . self::SERVICE_KEY , [ Schema::NAME => 'another-name' ] ) ;

        return $this->built( $model , $zitadel , [ ServicesController::USERS_MODEL => $users ] )->{ $write }( $request , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;
    }

    /**
     * A Zitadel client whose last refused call answered the given status and the fictional error.
     */
    private function zitadel( int $status = 0 ) :ZitadelClient&MockObject
    {
        $zitadel = $this->createMock( ZitadelClient::class ) ;

        $zitadel->method( 'getLastServiceErrorStatus' )->willReturn( $status ) ;
        $zitadel->method( 'getLastServiceErrorBody'   )->willReturn( $status > 0 ? self::ZITADEL_ERROR : null ) ;

        return $zitadel ;
    }

}
