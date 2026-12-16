<?php

namespace tests\oihana\api\controllers\auth;

use Closure;
use RuntimeException;
use Stringable;

use oihana\api\controllers\auth\ServicesController;
use oihana\api\enums\ApiReason;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\files\enums\FileMimeType;
use oihana\zitadel\ZitadelClient;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

use ReflectionClass;
use ReflectionMethod;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;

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
    private const string SERVICE_KEY = '100001' ;
    private const string USER_ID     = '200001' ;
    private const string OLD_KEY_ID  = '300001' ;
    private const string NEW_KEY_ID  = '300002' ;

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
    }

    public function testRotatingAServiceWithoutZitadelAccountAnswers409() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->never() )->method( 'createUserKey' ) ;

        $response = $this->rotate( $this->controller( $this->documents( $this->service( identifier : null ) ) , $zitadel ) ) ;

        $this->assertFailure( $response , HttpStatusCode::CONFLICT , 'The service is not linked to a Zitadel account' ) ;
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
            ->onlyMethods( [ 'exist' , 'update' ] )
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
            'a truncated duration'       => [ 'P30'                  ] ,
            'a date without a time'      => [ '2031-01-01'           ] ,
            'a date that does not exist' => [ '2031-13-45T00:00:00Z' ] ,
            'a relative date'            => [ 'tomorrow'             ] ,
            'an offset'                  => [ '+1 week'              ] ,
            'free text'                  => [ 'fictional'            ] ,
            'spaces around a duration'   => [ ' P30D '               ] ,
            'a number'                   => [ 30                     ] ,
            'a boolean'                  => [ false                  ] ,
        ] ;
    }

    // ---------------------------------------------------------------- helpers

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
        $reflection->getProperty( 'zitadelProjectId' )->setValue( $controller , '400001' ) ;

        $controller->setLogger( new class( $this->record( ... ) ) extends AbstractLogger
        {
            public function __construct( private readonly Closure $record ) {}

            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                ( $this->record )( $level , (string) $message ) ;
            }
        }) ;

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

    private function rotate( ServicesController $controller ) :mixed
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/services/' . self::SERVICE_KEY . '/rotate-key' ) ;

        return $controller->rotateKey( $request , new Response() , [ Arango::ID => self::SERVICE_KEY ] ) ;
    }

    /**
     * A service document, linked to Zitadel unless told otherwise.
     */
    private function service( ?string $identifier = self::USER_ID ) :object
    {
        return (object)
        [
            '_key'       => self::SERVICE_KEY ,
            'name'       => 'fictional-service' ,
            'identifier' => $identifier ,
            'keyId'      => self::OLD_KEY_ID ,
            'clientId'   => self::OLD_KEY_ID ,
            'protected'  => false ,
        ] ;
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
