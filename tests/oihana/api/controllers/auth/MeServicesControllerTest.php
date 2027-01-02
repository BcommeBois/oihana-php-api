<?php

namespace tests\oihana\api\controllers\auth;

use Casbin\Enforcer;
use RuntimeException;

use oihana\api\auth\ServiceAlerter;
use oihana\api\controllers\auth\MeServicesController;
use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterParam;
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
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use ReflectionClass;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\http\RefusalAssertionTrait;

use xyz\oihana\schema\auth\Keyfile;
use xyz\oihana\schema\auth\Permission;
use xyz\oihana\schema\auth\Policy;
use xyz\oihana\schema\auth\Service;
use xyz\oihana\schema\constants\Oihana;

/**
 * Guards the order of the checks on the self-service surface when Zitadel is not configured.
 *
 * The Zitadel failures themselves live in the shared `ZitadelServiceTrait` and are covered by
 * `ServicesControllerTest`. What is proper to `/me/services` is the order : the caller's identity
 * and the ownership of the service come first, so that a user who does not own a service learns
 * nothing about the Zitadel configuration ; then the 503, before anything is written or deleted.
 *
 * The values are fictional. Mocks are used as stubs unless a call count is the point of the test.
 */
#[CoversClass( MeServicesController::class )]
#[AllowMockObjectsWithoutExpectations]
final class MeServicesControllerTest extends TestCase
{
    use RefusalAssertionTrait ;

    private const string API_KEY     = '800001' ;
    private const string CALLER_ID   = '600001' ;
    private const string CALLER_KEY  = '500001' ;
    private const string DOMAIN      = 'fictional-domain' ;
    private const string NEW_KEY_ID  = '300002' ;
    private const string OTHER_KEY   = '500002' ;
    private const string POLICY_KEY  = '700001' ;
    private const string SERVICE_KEY = '100001' ;
    private const string USER_ID     = '200001' ;

    public function testCreationWithoutZitadelAnswers503AndWritesNothing() :void
    {
        $model = $this->documents() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $request  = $this->request( 'POST' , '/me/services' )->withParsedBody( [ 'name' => 'fictional-service' , 'policies' => [ '700001' ] ] ) ;
        $response = $this->controller( $model )->post( $request , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'Zitadel client is not configured' ) ;
        $this->assertRefusal( $response , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::ZITADEL_NOT_CONFIGURED ) ;
    }

    public function testCreationAskingForCborAnswers406AndWritesNothing() :void
    {
        $model = $this->documents() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $request  = $this->request( 'POST' , '/me/services' )
            ->withHeader( HttpHeader::ACCEPT , FileMimeType::CBOR )
            ->withParsedBody( [ 'name' => 'fictional-service' , 'policies' => [ '700001' ] ] ) ;

        $response = $this->controller( $model )->post( $request , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_ACCEPTABLE , 'This route answers in JSON only' ) ;
    }

    public function testRotatingTheServiceOfSomeoneElseAnswers403BeforeTheZitadelCheck() :void
    {
        $model = $this->documents( $this->service( owner : self::OTHER_KEY ) ) ;

        $request  = $this->request( 'POST' , '/me/services/' . self::SERVICE_KEY . '/rotate-key' ) ;
        $response = $this->controller( $model )->rotateKey( $request , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'This service does not belong to you' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::SERVICE_NOT_OWNED ) ;
    }

    public function testRotatingOwnServiceWithoutZitadelAnswers503() :void
    {
        $request  = $this->request( 'POST' , '/me/services/' . self::SERVICE_KEY . '/rotate-key' ) ;
        $response = $this->controller( $this->documents( $this->service() ) )->rotateKey( $request , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'Zitadel client is not configured' ) ;
        $this->assertRefusal( $response , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::ZITADEL_NOT_CONFIGURED ) ;
    }

    public function testDeletingOwnLinkedServiceWithoutZitadelAnswers503AndDeletesNothing() :void
    {
        $model = $this->documents( $this->service() ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $request  = $this->request( 'DELETE' , '/me/services/' . self::SERVICE_KEY ) ;
        $response = $this->controller( $model )->delete( $request , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::SERVICE_UNAVAILABLE , 'Zitadel client is not configured' ) ;
        $this->assertRefusal( $response , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::ZITADEL_NOT_CONFIGURED ) ;
    }

    // ---------------------------------------------------------------- quota

    public function testTheQuotaComesFromTheSettings() :void
    {
        $model = $this->model() ;
        $model->method( 'list' )->willReturn( [ $this->service() , $this->service() ] ) ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $response = $this->built( $model , [ MeServicesController::SELF_SERVICE_QUOTA => 2 ] )->post( $this->creation() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Maximum services limit reached (2). Delete an existing service before creating a new one.' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::SERVICE_LIMIT_REACHED , [ ApiRefusalField::LIMIT => 2 ] ) ;
    }

    /**
     * A quota that is not a positive integer is ignored : the default one applies.
     */
    public function testAQuotaThatIsNotAPositiveIntegerKeepsTheDefault() :void
    {
        $model = $this->model() ;
        $model->method( 'list' )->willReturn( array_fill( 0 , 5 , $this->service() ) ) ;

        $response = $this->built( $model , [ MeServicesController::SELF_SERVICE_QUOTA => '2' ] )->post( $this->creation() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Maximum services limit reached (5). Delete an existing service before creating a new one.' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::SERVICE_LIMIT_REACHED , [ ApiRefusalField::LIMIT => 5 ] ) ;
    }

    /**
     * Reached through reflection : the constructor never sets a quota below 1, so only a subclass can
     * switch it off.
     */
    public function testASwitchedOffQuotaCountsNothing() :void
    {
        $model = $this->creatingModel() ;
        $model->expects( $this->never() )->method( 'list' ) ;

        $controller = $this->built( $model ) ;

        new ReflectionClass( MeServicesController::class )->getProperty( 'selfServiceQuota' )->setValue( $controller , 0 ) ;

        $this->assertKeyfileServed( $controller->post( $this->creation() , new Response() ) ) ;
    }

    // ---------------------------------------------------------------- list and read

    public function testListingAsAnUnknownCallerAnswers401() :void
    {
        $model = $this->model() ;
        $model->expects( $this->never() )->method( 'list' ) ;

        $response = $this->built( $model , users : $this->users( null ) )->list( $this->request( 'GET' , '/me/services' ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::UNAUTHORIZED , 'User not found' ) ;
    }

    public function testTheListIsScopedToTheCaller() :void
    {
        $listed = null ;

        $model = $this->model() ;
        $model->expects( $this->once() )->method( 'list' )->willReturnCallback( function( array $init ) use ( &$listed ) :array
        {
            $listed = $init ;
            return [ $this->service() ] ;
        }) ;

        $response = $this->built( $model )->list( $this->request( 'GET' , '/me/services' ) , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame
        (
            [ FilterParam::KEY => Schema::OWNER , FilterParam::OP => FilterComparator::EQ , FilterParam::VAL => self::CALLER_KEY ] ,
            $listed[ Arango::FILTER ] ?? null
        ) ;
    }

    public function testReadingTheServiceOfSomeoneElseAnswers403() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->service( owner : self::OTHER_KEY ) ) ;

        $response = $this->built( $model )->get( $this->request( 'GET' , '/me/services/' . self::SERVICE_KEY ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'This service does not belong to you' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::SERVICE_NOT_OWNED ) ;
    }

    public function testReadingAnUnknownServiceAnswers404() :void
    {
        $response = $this->built( $this->model() )->get( $this->request( 'GET' , '/me/services/' . self::SERVICE_KEY ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Service not found' ) ;
    }

    /**
     * No id in the route is a malformed request : 400, before any read of the services.
     */
    public function testReadingWithoutAnIdAnswers400() :void
    {
        $model = $this->model() ;
        $model->expects( $this->never() )->method( 'get' ) ;

        $response = $this->built( $model )->get( $this->request( 'GET' , '/me/services' ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'Missing service id' ) ;
    }

    /**
     * A request without an authenticated caller is answered 401 by the list, the creation
     * and the reading, instead of failing on the type of the missing identifier.
     */
    public function testEveryRouteWithoutACallerAnswers401() :void
    {
        $model = $this->model() ;
        $model->expects( $this->never() )->method( 'get' ) ;

        $controller = $this->built( $model ) ;
        $anonymous  = fn( ServerRequestInterface $request ) :ServerRequestInterface => $request->withoutAttribute( RequestAttribute::USER_ID ) ;

        $this->assertFailure( $controller->list( $anonymous( $this->request( 'GET' , '/me/services' ) ) , new Response() ) , HttpStatusCode::UNAUTHORIZED , 'User not found' ) ;
        $this->assertFailure( $controller->post( $anonymous( $this->creation() ) , new Response() ) , HttpStatusCode::UNAUTHORIZED , 'User not found' ) ;
        $this->assertFailure
        (
            $controller->get( $anonymous( $this->request( 'GET' , '/me/services/' . self::SERVICE_KEY ) ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ,
            HttpStatusCode::UNAUTHORIZED ,
            'User not found'
        ) ;
    }

    /**
     * A refusal of the ownership check is written on the response the route received : its
     * headers are kept.
     */
    public function testARefusalKeepsTheHeadersOfTheReceivedResponse() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( null ) ;

        $response = $this->built( $model )->get
        (
            $this->request( 'GET' , '/me/services/' . self::SERVICE_KEY ) ,
            new Response()->withHeader( 'X-Request-Id' , 'fictional-request' ) ,
            [ Arango::ID => self::SERVICE_KEY ]
        ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Service not found' ) ;
        $this->assertSame( 'fictional-request' , $response->getHeaderLine( 'X-Request-Id' ) ) ;
    }

    public function testReadingOwnServiceAnswersIt() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->service() ) ;

        $response = $this->built( $model )->get( $this->request( 'GET' , '/me/services/' . self::SERVICE_KEY ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( self::SERVICE_KEY , $this->decoded( $response )[ Output::RESULT ][ Schema::_KEY ] ?? null ) ;
    }

    // ---------------------------------------------------------------- creation through the constructor

    public function testCreatingAsAnUnknownCallerAnswers401() :void
    {
        $model = $this->model() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $response = $this->built( $model , users : $this->users( null ) )->post( $this->creation() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::UNAUTHORIZED , 'User not found' ) ;
    }

    public function testCreatingWithoutPoliciesAnswers400() :void
    {
        $model = $this->model() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $response = $this->built( $model )->post( $this->creation( [] ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'Request must contain a non-empty "policies" array' ) ;
    }

    public function testCreatingWithoutTheRightToCreateAnswers403() :void
    {
        $model = $this->model() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $enforcer = $this->createMock( Enforcer::class ) ;
        $enforcer->expects( $this->once() )->method( 'enforce' )->with( 'n_' . self::CALLER_ID , self::DOMAIN , '/me/services' , 'POST' )->willReturn( false ) ;

        $response = $this->built( $model , [ MeServicesController::ENFORCER => Enforcer::class ] , [ Enforcer::class => $enforcer ] )->post( $this->creation() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Permission denied for service creation' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::PERMISSION_DENIED ) ;
    }

    public function testCreatingWithAPolicyTheCallerDoesNotHoldAnswers403() :void
    {
        $model = $this->model() ;
        $model->method( 'list' )->willReturn( [] ) ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $response = $this->built
        (
            $model ,
            [
                MeServicesController::ENFORCER       => Enforcer::class ,
                MeServicesController::POLICIES_MODEL => $this->policies() ,
            ] ,
            [ Enforcer::class => $this->enforcer( [] ) ]
        )
        ->post( $this->creation() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'You do not have permission "things:list" required by policy "fictional-policy"' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::PERMISSION_NOT_HELD , [ ApiRefusalField::PERMISSION => 'things:list' , ApiRefusalField::POLICY => 'fictional-policy' ] ) ;
    }

    /**
     * The owner, the state and the creator are the server's, whatever the body says ; the policies
     * are not written on the row but attached as edges, then the keyfile is served.
     */
    public function testACreationWritesTheCallerAsOwnerAndAttachesThePolicies() :void
    {
        $inserted = null ;

        $model = $this->creatingModel() ;
        $model->method( 'list'   )->willReturn( [] ) ;
        $model->method( 'insert' )->willReturnCallback( function( array $init ) use ( &$inserted ) :object
        {
            $inserted = $init[ Arango::DOC ] ?? null ;
            return $this->service() ;
        }) ;

        $edges = $this->getMockBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' ] )->getMock() ;
        $edges->expects( $this->once() )->method( 'insertEdge' )->with( self::SERVICE_KEY , self::POLICY_KEY ) ;

        $response = $this->built
        (
            $model ,
            [
                MeServicesController::ENFORCER             => Enforcer::class ,
                MeServicesController::POLICIES_MODEL       => $this->policies() ,
                MeServicesController::SERVICE_HAS_POLICIES => $edges ,
            ] ,
            [ Enforcer::class => $this->enforcer( [ [ 'n_' . self::CALLER_ID , self::DOMAIN , '/things' , 'GET' , 'allow' ] ] ) ]
        )
        ->post
        (
            $this->creation
            (
                [ self::POLICY_KEY ] ,
                [ Schema::OWNER => self::OTHER_KEY , Schema::ACTIVE => false , Service::CREATED_BY => 'forged' ]
            ) ,
            new Response()
        ) ;

        $this->assertKeyfileServed( $response ) ;
        $this->assertIsArray( $inserted ) ;
        $this->assertSame( self::CALLER_KEY , $inserted[ Schema::OWNER       ] ?? null ) ;
        $this->assertTrue( $inserted[ Schema::ACTIVE ] ?? null ) ;
        $this->assertSame( self::CALLER_ID  , $inserted[ Service::CREATED_BY ] ?? null ) ;
        $this->assertArrayNotHasKey( Service::POLICIES , $inserted ) ;
    }

    /**
     * The service belongs to the active API, whatever API the body names.
     */
    public function testACreationBelongsToTheActiveApiWhateverTheBodyNames() :void
    {
        $init = [ MeServicesController::APIS_MODEL => $this->apis() , MeServicesController::DEFAULT_IDENTIFIER => 'example-api' ] ;

        $this->assertSame( self::API_KEY , $this->insertedBy( [] , $init )[ Schema::IS_PART_OF ] ?? null ) ;
        $this->assertSame( self::API_KEY , $this->insertedBy( [ Schema::IS_PART_OF => 'other-api' ] , $init )[ Schema::IS_PART_OF ] ?? null ) ;
    }

    /**
     * Without a model of the APIs there is no link to write, and the value of the body is not stored in its place.
     */
    public function testACreationWithoutTheModelOfTheApisLeavesTheParentApiOut() :void
    {
        $this->assertArrayNotHasKey( Schema::IS_PART_OF , $this->insertedBy( [ Schema::IS_PART_OF => 'other-api' ] ) ) ;
    }

    public function testACreationWithADurationStoresADateToCome() :void
    {
        $expiresAt = $this->insertedBy( [ Service::EXPIRES_AT => 'P30D' ] , [ MeServicesController::DEFAULT_EXPIRATION => 'P1Y' ] )[ Service::EXPIRES_AT ] ?? null ;

        $this->assertIsString( $expiresAt ) ;
        $this->assertGreaterThan( strtotime( '+29 days' ) , strtotime( $expiresAt ) ) ;
        $this->assertLessThan   ( strtotime( '+31 days' ) , strtotime( $expiresAt ) ) ;
    }

    public function testACreationWithADateStoresItInUtc() :void
    {
        $this->assertSame( '2031-01-01T10:00:00Z' , $this->insertedBy( [ Service::EXPIRES_AT => '2031-01-01T12:00:00+02:00' ] )[ Service::EXPIRES_AT ] ?? null ) ;
    }

    /**
     * No expiration in the body : the default duration of the services applies, and nothing is stored without one.
     */
    public function testACreationWithoutExpirationTakesTheDefaultDuration() :void
    {
        $expiresAt = $this->insertedBy( [] , [ MeServicesController::DEFAULT_EXPIRATION => 'P1Y' ] )[ Service::EXPIRES_AT ] ?? null ;

        $this->assertIsString( $expiresAt ) ;
        $this->assertGreaterThan( strtotime( '+364 days' ) , strtotime( $expiresAt ) ) ;

        $this->assertArrayNotHasKey( Service::EXPIRES_AT , $this->insertedBy( [ Service::EXPIRES_AT => '' ] ) ) ;
    }

    #[DataProvider( 'unreadableExpirations' )]
    public function testACreationWithAnUnreadableExpirationAnswers400AndWritesNothing( mixed $expiresAt ) :void
    {
        $model = $this->model() ;
        $model->expects( $this->never() )->method( 'insert' ) ;

        $response = $this->built( $model )->post( $this->creation( fields : [ Service::EXPIRES_AT => $expiresAt ] ) , new Response() ) ;
        $body     = $this->decoded( $response ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;
        $this->assertSame( ApiReason::EXPIRATION_INVALID , $body[ Output::REASON ] ?? null ) ;
        $this->assertSame( $body[ Output::DETAILS ] ?? '' , $body[ Output::ERRORS ][ Service::EXPIRES_AT ] ?? null ) ;
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unreadableExpirations() :array
    {
        return
        [
            'a truncated duration'  => [ 'P30'        ] ,
            'a date without a time' => [ '2031-01-01' ] ,
            'a relative date'       => [ 'tomorrow'   ] ,
            'a number'              => [ 30           ] ,
            'a boolean'             => [ false        ] ,
        ] ;
    }

    public function testACreationWhoseQuotaCountThrowsAnswers500() :void
    {
        $model = $this->model() ;
        $model->method( 'list' )->willThrowException( new RuntimeException( 'fictional read failure' ) ) ;

        $response = $this->built( $model )->post( $this->creation() , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'fictional read failure' ) ;
    }

    // ---------------------------------------------------------------- deletion through the constructor

    public function testDeletingTheServiceOfSomeoneElseAnswers403() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->service( owner : self::OTHER_KEY ) ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $response = $this->built( $model )->delete( $this->request( 'DELETE' , '/me/services/' . self::SERVICE_KEY ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'This service does not belong to you' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::SERVICE_NOT_OWNED ) ;
    }

    public function testDeletingOwnProtectedServiceAnswers403() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->service( protected : true ) ) ;
        $model->expects( $this->never() )->method( 'delete' ) ;

        $response = $this->built( $model )->delete( $this->request( 'DELETE' , '/me/services/' . self::SERVICE_KEY ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot delete the protected service "fictional-service"' ) ;
    }

    public function testDeletingOwnServiceRemovesItsZitadelAccountThenItsRow() :void
    {
        $model = $this->model() ;
        $model->method( 'get'   )->willReturn( $this->service() ) ;
        $model->method( 'exist' )->willReturn( true ) ;
        $model->expects( $this->once() )->method( 'delete' )->willReturn( $this->service() ) ;

        $zitadel = $this->createMock( ZitadelClient::class ) ;
        $zitadel->expects( $this->once() )->method( 'deleteServiceAccount' )->with( self::USER_ID )->willReturn( true ) ;

        $response = $this->built( $model , [ MeServicesController::ZITADEL_CLIENT => $zitadel ] )->delete( $this->request( 'DELETE' , '/me/services/' . self::SERVICE_KEY ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( self::SERVICE_KEY , $this->decoded( $response )[ Output::RESULT ] ?? null ) ;
    }

    public function testADeletionWhoseLookupThrowsAnswers500() :void
    {
        $response = $this->built( $this->failingModel() )->delete( $this->request( 'DELETE' , '/me/services/' . self::SERVICE_KEY ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'fictional read failure' ) ;
    }

    // ---------------------------------------------------------------- edition through the constructor

    public function testEditingTheServiceOfSomeoneElseAnswers403() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->service( owner : self::OTHER_KEY ) ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        $response = $this->built( $model )->patch( $this->request( 'PATCH' , '/me/services/' . self::SERVICE_KEY )->withParsedBody( [ Schema::NAME => 'renamed' ] ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'This service does not belong to you' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::SERVICE_NOT_OWNED ) ;
    }

    public function testDeactivatingOwnProtectedServiceAnswers403() :void
    {
        $model = $this->model() ;
        $model->method( 'get' )->willReturn( $this->service( protected : true ) ) ;
        $model->expects( $this->never() )->method( 'update' ) ;

        $response = $this->built( $model )->patch( $this->request( 'PATCH' , '/me/services/' . self::SERVICE_KEY )->withParsedBody( [ Schema::ACTIVE => false ] ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot deactivate the protected service "fictional-service"' ) ;
    }

    /**
     * The protection guards the deactivation only : renaming one's own protected service is written.
     */
    public function testRenamingOwnProtectedServiceWritesTheEdit() :void
    {
        $model = $this->model() ;
        $model->method( 'get'   )->willReturn( $this->service( protected : true ) ) ;
        $model->method( 'exist' )->willReturn( true ) ;
        $model->expects( $this->once() )->method( 'update' )->willReturn( $this->service( protected : true ) ) ;

        $response = $this->built( $model )->patch( $this->request( 'PATCH' , '/me/services/' . self::SERVICE_KEY )->withParsedBody( [ Schema::NAME => 'renamed' ] ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testDeactivatingOwnServiceWritesTheEdit() :void
    {
        $written = null ;

        $model = $this->model() ;
        $model->method( 'get'   )->willReturn( $this->service() ) ;
        $model->method( 'exist' )->willReturn( true ) ;
        $model->expects( $this->once() )->method( 'update' )->willReturnCallback( function( array $init ) use ( &$written ) :object
        {
            $written = $init[ Arango::DOC ] ?? null ;
            return $this->service() ;
        }) ;

        $response = $this->built( $model )->patch( $this->request( 'PATCH' , '/me/services/' . self::SERVICE_KEY )->withParsedBody( [ Schema::ACTIVE => false ] ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [ Schema::ACTIVE => false ] , $written ) ;
    }

    public function testAnEditWhoseLookupThrowsAnswers500() :void
    {
        $response = $this->built( $this->failingModel() )->patch( $this->request( 'PATCH' , '/me/services/' . self::SERVICE_KEY )->withParsedBody( [ Schema::ACTIVE => false ] ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'fictional read failure' ) ;
    }

    public function testARotationWhoseLookupThrowsAnswers500() :void
    {
        $response = $this->built( $this->failingModel() )->rotateKey( $this->request( 'POST' , '/me/services/' . self::SERVICE_KEY . '/rotate-key' ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'fictional read failure' ) ;
    }

    // ---------------------------------------------------------------- helpers

    // ---------------------------------------------------------------- the alerts

    public function testAChangeOfMyServiceIsToldWithWhatItAllowedBefore() :void
    {
        $before = (object) [ Service::ALLOWED_IPS => [ '192.0.2.1' ] ] ;

        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'exist' , 'get' , 'update' ] )->getMock() ;
        $model->method( 'get'    )->willReturn( $this->service() ) ;
        $model->method( 'exist'  )->willReturn( true ) ;
        $model->method( 'update' )->willReturn( $this->service() ) ;

        $alerter = $this->createMock( ServiceAlerter::class ) ;
        $alerter->expects( $this->once() )->method( 'snapshot'  )->with( self::SERVICE_KEY )->willReturn( $before ) ;
        $alerter->expects( $this->once() )->method( 'onChanged' )->with( self::SERVICE_KEY , $before ) ;

        $response = $this->built( $model , [ MeServicesController::SERVICE_ALERTER => $alerter ] )
                         ->patch( $this->request( 'PATCH' , '/me/services/' . self::SERVICE_KEY )->withParsedBody( [ Service::ALLOWED_IPS => [] ] ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testAChangeOfTheServiceOfSomeoneElseIsNotTold() :void
    {
        $alerter = $this->createMock( ServiceAlerter::class ) ;
        $alerter->expects( $this->never() )->method( 'onChanged' ) ;

        $response = $this->built( $this->documents( $this->service( owner : 'another-account' ) ) , [ MeServicesController::SERVICE_ALERTER => $alerter ] )
                         ->patch( $this->request( 'PATCH' , '/me/services/' . self::SERVICE_KEY )->withParsedBody( [ Service::ALLOWED_IPS => [] ] ) , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertGreaterThanOrEqual( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;
    }

    /**
     * The `apis` model, knowing the active API by its identifier.
     */
    private function apis() :Documents&Stub
    {
        $apis = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' ] )->getStub() ;

        $apis->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => ( $init[ Arango::KEY ] ?? null ) === Schema::IDENTIFIER && ( $init[ Arango::VALUE ] ?? null ) === 'example-api'
                ? (object) [ Schema::_KEY => self::API_KEY ]
                : null
        ) ;

        return $apis ;
    }

    /**
     * A Zitadel client accepting the three calls of a creation.
     */
    private function acceptingZitadel() :ZitadelClient&Stub
    {
        $zitadel = $this->createStub( ZitadelClient::class ) ;

        $zitadel->method( 'createMachineUser'  )->willReturn( (object) [ Oihana::USER_ID => self::USER_ID ] ) ;
        $zitadel->method( 'grantUserOnProject' )->willReturn( (object) [] ) ;
        $zitadel->method( 'createUserKey'      )->willReturn
        (
            (object)
            [
                Service::KEY_ID  => self::NEW_KEY_ID ,
                Service::KEYFILE => [ Keyfile::KEY_ID => self::NEW_KEY_ID , Keyfile::KEY => 'fictional-private-key' ] ,
            ]
        ) ;

        return $zitadel ;
    }

    private function assertFailure( mixed $response , int $status , string $details ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( $status , $response->getStatusCode() ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertSame( $details , $body[ 'details' ] ?? null ) ;
    }

    /**
     * A success carrying the new key : its `keyId`, and the private key of its keyfile.
     */
    private function assertKeyfileServed( mixed $response ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

        $result = $this->decoded( $response )[ Output::RESULT ] ?? [] ;

        $this->assertSame( self::NEW_KEY_ID , $result[ Service::KEY_ID ] ?? null ) ;
        $this->assertSame( 'fictional-private-key' , $result[ Service::KEYFILE ][ Keyfile::KEY ] ?? null ) ;
    }

    /**
     * A controller built by its constructor : the services model, the caller resolving to `CALLER_KEY`
     * unless told otherwise, and a Zitadel client accepting a creation.
     *
     * @param array<string, mixed> $init    The init entries on top of the defaults.
     * @param array<string, mixed> $entries The container entries the init names, such as the enforcer.
     */
    private function built( Documents $model , array $init = [] , array $entries = [] , ?Documents $users = null ) :MeServicesController
    {
        return new MeServicesController
        (
            ControllerContainer::create( $entries ) ,
            $init +
            [
                Arango::MODEL                        => $model ,
                MeServicesController::DOMAIN         => self::DOMAIN ,
                MeServicesController::USERS_MODEL    => $users ?? $this->users( (object) [ Schema::_KEY => self::CALLER_KEY ] ) ,
                MeServicesController::ZITADEL_CLIENT => $this->acceptingZitadel() ,
            ]
        ) ;
    }

    /**
     * A controller built without its DI constructor and without a Zitadel client, the caller resolving
     * to `CALLER_KEY`.
     */
    private function controller( Documents $model , ?ZitadelClient $zitadel = null ) :MeServicesController
    {
        $users = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' ] )
            ->getMock() ;

        $users->method( 'get' )->willReturn( (object) [ '_key' => self::CALLER_KEY ] ) ;

        $reflection = new ReflectionClass( MeServicesController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $reflection->getProperty( 'model'         )->setValue( $controller , $model ) ;
        $reflection->getProperty( 'usersModel'    )->setValue( $controller , $users ) ;
        $reflection->getProperty( 'zitadelClient' )->setValue( $controller , $zitadel ) ;

        return $controller ;
    }

    /**
     * The services model of a creation that goes through : the row written, read back and linked.
     */
    private function creatingModel() :Documents&MockObject
    {
        $model = $this->model() ;

        $model->method( 'get'    )->willReturn( $this->service() ) ;
        $model->method( 'update' )->willReturn( $this->service() ) ;
        $model->method( 'insert' )->willReturn( $this->service() ) ;

        return $model ;
    }

    /**
     * A creation request of the caller : its policies, and the given fields.
     *
     * @param list<string>         $policies The policies of the body.
     * @param array<string, mixed> $fields   The other fields of the body.
     */
    private function creation( array $policies = [ self::POLICY_KEY ] , array $fields = [] ) :ServerRequestInterface
    {
        return $this->request( 'POST' , '/me/services' )->withParsedBody( [ Schema::NAME => 'fictional-service' , Service::POLICIES => $policies ] + $fields ) ;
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

    /**
     * The services model, `get()` answering the given document.
     */
    private function documents( ?object $service = null ) :Documents&MockObject
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' , 'insert' , 'delete' ] )
            ->getMock() ;

        $model->method( 'get' )->willReturn( $service ) ;

        return $model ;
    }

    /**
     * A Casbin enforcer letting the caller create, and granting it the given permission rows.
     *
     * @param list<list<string>> $permissions The rows `[ subject , domain , object , action , effect ]`.
     */
    private function enforcer( array $permissions ) :Enforcer&Stub
    {
        $enforcer = $this->createStub( Enforcer::class ) ;

        $enforcer->method( 'enforce' )->willReturn( true ) ;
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
     * The row a creation with these fields writes.
     *
     * @param array<string, mixed> $fields The fields of the body, on top of its name and its policies.
     * @param array<string, mixed> $init   The init entries of the controller.
     *
     * @return array<array-key, mixed>
     */
    private function insertedBy( array $fields , array $init = [] ) :array
    {
        $inserted = null ;

        $model = $this->model() ;
        $model->method( 'get'    )->willReturn( $this->service() ) ;
        $model->method( 'list'   )->willReturn( [] ) ;
        $model->method( 'update' )->willReturn( $this->service() ) ;
        $model->method( 'insert' )->willReturnCallback( function( array $init ) use ( &$inserted ) :object
        {
            $inserted = $init[ Arango::DOC ] ?? null ;
            return $this->service() ;
        }) ;

        $this->built
        (
            $model ,
            $init +
            [
                MeServicesController::ENFORCER             => Enforcer::class ,
                MeServicesController::POLICIES_MODEL       => $this->policies() ,
                MeServicesController::SERVICE_HAS_POLICIES => static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ 'insertEdge' ] )->getStub() ,
            ] ,
            [ Enforcer::class => $this->enforcer( [ [ 'n_' . self::CALLER_ID , self::DOMAIN , '/things' , 'GET' , 'allow' ] ] ) ]
        )
        ->post( $this->creation( fields : $fields ) , new Response() ) ;

        $this->assertIsArray( $inserted , 'the creation must reach the database' ) ;

        return $inserted ;
    }

    /**
     * The services model of a controller built by its constructor : every call a route makes is doubled.
     */
    private function model() :Documents&MockObject
    {
        return $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'delete' , 'exist' , 'foundRows' , 'get' , 'insert' , 'list' , 'update' ] )
            ->getMock() ;
    }

    /**
     * The `policies` model : one policy granting the listing of the things.
     */
    private function policies() :Documents&Stub
    {
        $policies = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' ] )->getStub() ;

        $policies->method( 'get' )->willReturn
        (
            (object)
            [
                Schema::NAME        => 'fictional-policy' ,
                Policy::PERMISSIONS =>
                [
                    (object) [ Permission::SUBJECT => 'things:list' , Permission::OBJECT => '/things' , Permission::ACTION => 'GET' ] ,
                ] ,
            ]
        ) ;

        return $policies ;
    }

    private function request( string $method , string $path ) :ServerRequestInterface
    {
        return new ServerRequestFactory()
            ->createServerRequest( $method , $path )
            ->withAttribute( RequestAttribute::USER_ID , self::CALLER_ID ) ;
    }

    /**
     * A service document linked to Zitadel, owned by the caller unless told otherwise, not protected unless told so.
     */
    private function service( string $owner = self::CALLER_KEY , bool $protected = false ) :object
    {
        return (object)
        [
            Schema::_KEY       => self::SERVICE_KEY ,
            Schema::NAME       => 'fictional-service' ,
            Schema::IDENTIFIER => self::USER_ID ,
            Schema::OWNER      => $owner ,
            Service::PROTECTED => $protected ,
        ] ;
    }

    /**
     * The `users` model, answering the given user to any read.
     */
    private function users( ?object $user ) :Documents&Stub
    {
        $users = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' ] )->getStub() ;

        $users->method( 'get' )->willReturn( $user ) ;

        return $users ;
    }

}
