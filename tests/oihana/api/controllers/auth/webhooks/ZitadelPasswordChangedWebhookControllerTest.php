<?php

namespace tests\oihana\api\controllers\auth\webhooks;

use oihana\api\controllers\auth\enums\PasswordLogField;
use oihana\api\controllers\auth\MePasswordController;
use oihana\api\controllers\auth\webhooks\ZitadelPasswordChangedWebhookController;
use oihana\api\enums\Config;
use oihana\api\mail\MailerService;
use oihana\api\webhooks\WebhookIdempotency;
use oihana\api\webhooks\ZitadelSignatureVerifier;
use oihana\arango\models\Documents;
use oihana\arango\enums\Arango;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\HttpStatusCode;

use org\schema\constants\Schema;

use Memcached;

use RuntimeException;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use ReflectionClass;
use ReflectionProperty;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

use tests\oihana\api\auth\casbin\mocks\InMemoryMemcached;
use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\middlewares\RecordingLogger;

use xyz\oihana\schema\auth\Session;
use xyz\oihana\schema\constants\SessionRevocationReason;

/**
 * Tests for {@see ZitadelPasswordChangedWebhookController}.
 *
 * The controller is exercised end-to-end (signature → payload →
 * idempotency → user lookup → session revocation → audit). External
 * dependencies are mocked: the users model, the sessions model, and
 * the idempotency reservation. The signature verifier is real (with
 * a known test secret) so the HMAC contract is exercised for true.
 *
 * Each rejection branch (missing signature / malformed payload /
 * missing aggregate id) is asserted against its expected HTTP status,
 * and the happy path verifies the actual sessions update is called.
 */
#[CoversClass( ZitadelPasswordChangedWebhookController::class )]
#[AllowMockObjectsWithoutExpectations]
class ZitadelPasswordChangedWebhookControllerTest extends TestCase
{
    private const string SECRET = 'webhook-test-secret' ;

    /**
     * The service id the signature verifier is registered under in the container.
     */
    private const string VERIFIER_SERVICE = 'webhooks.zitadel.verifier' ;

    /**
     * The service id the idempotency reservation is registered under in the container.
     */
    private const string IDEMPOTENCY_SERVICE = 'webhooks.idempotency' ;

    private function controller
    (
        ?Documents          $usersModel    = null ,
        ?Documents          $sessionsModel = null ,
        ?WebhookIdempotency $idempotency   = null ,
        ?MailerService      $mailer        = null
    )
    :ZitadelPasswordChangedWebhookController
    {
        $ref        = new ReflectionClass( ZitadelPasswordChangedWebhookController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'validator'         )->setValue( $controller , new Validator() ) ;
        $ref->getProperty( 'usersModel'        )->setValue( $controller , $usersModel ) ;
        $ref->getProperty( 'sessionsModel'     )->setValue( $controller , $sessionsModel ) ;
        $ref->getProperty( 'idempotency'       )->setValue( $controller , $idempotency ) ;
        $ref->getProperty( 'signatureVerifier' )->setValue( $controller , new ZitadelSignatureVerifier( self::SECRET ) ) ;
        $ref->getProperty( 'mailer'            )->setValue( $controller , $mailer ) ;

        return $controller ;
    }

    private function request( string $rawBody , ?string $signatureHeader = null ) :ServerRequestInterface
    {
        $stream  = ( new StreamFactory() )->createStream( $rawBody ) ;
        $request = ( new ServerRequestFactory() )
            ->createServerRequest( 'POST' , '/webhooks/zitadel/password-changed' )
            ->withBody( $stream ) ;

        if( $signatureHeader !== null )
        {
            $request = $request->withHeader( ZitadelSignatureVerifier::DEFAULT_HEADER_NAME , $signatureHeader ) ;
        }

        return $request ;
    }

    private function signatureFor( string $rawBody , ?int $timestamp = null ) :string
    {
        $timestamp = $timestamp ?? time() ;
        $signature = hash_hmac( HashAlgorithm::SHA256 , $timestamp . '.' . $rawBody , self::SECRET ) ;

        return 't=' . $timestamp . ',v1=' . $signature ;
    }

    private function payload( ?string $aggregateId = '12345' , ?string $eventId = 'evt_abc' ) :string
    {
        $body = [] ;

        if( $eventId !== null )
        {
            $body[ 'id' ] = $eventId ;
        }

        if( $aggregateId !== null )
        {
            $body[ 'aggregateID' ] = $aggregateId ;
        }

        $body[ 'eventType' ] = 'user.human.password.changed' ;

        return json_encode( $body ) ;
    }

    private function usersMock( ?object $getResult = null ) :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' ])
            ->getMock() ;

        $mock->method( 'get' )->willReturn( $getResult ) ;

        return $mock ;
    }

    private function sessionsMock( array $listResult = [] ) :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $mock->method( 'list'   )->willReturn( $listResult ) ;
        $mock->method( 'update' )->willReturn( new stdClass() ) ;

        return $mock ;
    }

    private function idempotencyMock( bool $reserveResult = true ) :WebhookIdempotency
    {
        $mock = $this->getMockBuilder( WebhookIdempotency::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'reserve' ])
            ->getMock() ;

        $mock->method( 'reserve' )->willReturn( $reserveResult ) ;

        return $mock ;
    }

    private function userDoc( string $key = '42' , ?string $email = null , ?string $givenName = null , ?string $familyName = null ) :stdClass
    {
        $u             = new stdClass() ;
        $u->_key       = $key ;
        $u->identifier = '12345' ;

        if( $email !== null )
        {
            $u->email = $email ;
        }

        if( $givenName !== null )
        {
            $u->givenName = $givenName ;
        }

        if( $familyName !== null )
        {
            $u->familyName = $familyName ;
        }

        return $u ;
    }

    private function mailerMock() :MailerService
    {
        return $this->getMockBuilder( MailerService::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'sendTemplate' ])
            ->getMock() ;
    }

    // =========================================================================

    public function testMissingSignatureHeaderReturns401() :void
    {
        $controller = $this->controller() ;
        $body       = $this->payload() ;

        $result = $controller->post( $this->request( $body , null ) , new Response() ) ;

        $this->assertSame( 401 , $result->getStatusCode() ) ;
    }

    public function testBadSignatureReturns401() :void
    {
        $controller = $this->controller() ;
        $body       = $this->payload() ;

        $result = $controller->post
        (
            $this->request( $body , 't=' . time() . ',v1=' . str_repeat( '0' , 64 ) ) ,
            new Response()
        ) ;

        $this->assertSame( 401 , $result->getStatusCode() ) ;
    }

    public function testStaleTimestampReturns401() :void
    {
        $controller = $this->controller() ;
        $body       = $this->payload() ;

        $result = $controller->post
        (
            $this->request( $body , $this->signatureFor( $body , time() - 600 ) ) ,
            new Response()
        ) ;

        $this->assertSame( 401 , $result->getStatusCode() ) ;
    }

    public function testMalformedJsonReturns400() :void
    {
        $controller = $this->controller() ;
        $body       = '{ this is not json' ;

        $result = $controller->post
        (
            $this->request( $body , $this->signatureFor( $body ) ) ,
            new Response()
        ) ;

        $this->assertSame( 400 , $result->getStatusCode() ) ;
    }

    public function testMissingAggregateIdReturns400() :void
    {
        $controller = $this->controller() ;
        $body       = $this->payload( aggregateId: null ) ;

        $result = $controller->post
        (
            $this->request( $body , $this->signatureFor( $body ) ) ,
            new Response()
        ) ;

        $this->assertSame( 400 , $result->getStatusCode() ) ;
    }

    public function testDuplicateEventReturns200WithoutCallingUserModel() :void
    {
        // Idempotency reservation fails → caller must dedupe and not
        // touch the users model nor the sessions model.
        $usersModel = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' ])
            ->getMock() ;

        $usersModel->expects( $this->never() )->method( 'get' ) ;

        $controller = $this->controller
        (
            usersModel  : $usersModel ,
            idempotency : $this->idempotencyMock( reserveResult: false )
        ) ;

        $body = $this->payload() ;

        $result = $controller->post
        (
            $this->request( $body , $this->signatureFor( $body ) ) ,
            new Response()
        ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testUserNotFoundReturns200WithoutTouchingSessions() :void
    {
        // Acknowledge unknown users so Zitadel stops retrying.
        $sessionsModel = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $sessionsModel->expects( $this->never() )->method( 'list'   ) ;
        $sessionsModel->expects( $this->never() )->method( 'update' ) ;

        $controller = $this->controller
        (
            usersModel    : $this->usersMock( null ) ,
            sessionsModel : $sessionsModel ,
            idempotency   : $this->idempotencyMock()
        ) ;

        $body = $this->payload() ;

        $result = $controller->post
        (
            $this->request( $body , $this->signatureFor( $body ) ) ,
            new Response()
        ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testHappyPathRevokesEverySessionAndReturns200() :void
    {
        $session1         = new stdClass() ;
        $session1->_key   = 's1' ;
        $session1->userId = '42' ;
        $session1->active = true ;

        $session2         = new stdClass() ;
        $session2->_key   = 's2' ;
        $session2->userId = '42' ;
        $session2->active = true ;

        $sessionsModel = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $sessionsModel->method( 'list' )->willReturn([ $session1 , $session2 ]) ;

        // Two sessions → two update calls.
        $sessionsModel->expects( $this->exactly( 2 ) )
            ->method( 'update' )
            ->willReturn( new stdClass() ) ;

        $controller = $this->controller
        (
            usersModel    : $this->usersMock( $this->userDoc() ) ,
            sessionsModel : $sessionsModel ,
            idempotency   : $this->idempotencyMock()
        ) ;

        $body = $this->payload() ;

        $result = $controller->post
        (
            $this->request( $body , $this->signatureFor( $body ) ) ,
            new Response()
        ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testHappyPathWithNoActiveSessionsStillReturns200() :void
    {
        $controller = $this->controller
        (
            usersModel    : $this->usersMock( $this->userDoc() ) ,
            sessionsModel : $this->sessionsMock( [] ) ,
            idempotency   : $this->idempotencyMock()
        ) ;

        $body = $this->payload() ;

        $result = $controller->post
        (
            $this->request( $body , $this->signatureFor( $body ) ) ,
            new Response()
        ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testCamelCaseAggregateIdKeyIsRecognised() :void
    {
        // Zitadel V2 typically emits aggregateID (camelCase). Make sure the
        // payload extractor finds it.
        $controller = $this->controller
        (
            usersModel    : $this->usersMock( $this->userDoc() ) ,
            sessionsModel : $this->sessionsMock( [] ) ,
            idempotency   : $this->idempotencyMock()
        ) ;

        $body = json_encode([ 'id' => 'evt_x' , 'aggregateID' => '12345' , 'eventType' => 'user.human.password.changed' ]) ;

        $result = $controller->post
        (
            $this->request( $body , $this->signatureFor( $body ) ) ,
            new Response()
        ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testSnakeCaseAggregateIdKeyIsRecognised() :void
    {
        // Same payload but with snake_case keys, just in case Zitadel
        // emits that variant in some configurations.
        $controller = $this->controller
        (
            usersModel    : $this->usersMock( $this->userDoc() ) ,
            sessionsModel : $this->sessionsMock( [] ) ,
            idempotency   : $this->idempotencyMock()
        ) ;

        $body = json_encode([ 'id' => 'evt_x' , 'aggregate_id' => '12345' , 'event_type' => 'user.human.password.changed' ]) ;

        $result = $controller->post
        (
            $this->request( $body , $this->signatureFor( $body ) ) ,
            new Response()
        ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testHappyPathDispatchesPasswordChangedMail() :void
    {
        $mailer = $this->mailerMock() ;

        $mailer->expects( $this->once() )
            ->method( 'sendTemplate' )
            ->with
            (
                $this->equalTo( 'alice@example.com' ) ,
                $this->equalTo( ZitadelPasswordChangedWebhookController::EMAIL_SUBJECT ) ,
                $this->equalTo( ZitadelPasswordChangedWebhookController::EMAIL_TEMPLATE ) ,
                $this->callback( fn( $vars ) => is_array( $vars ) && ( $vars[ 'firstName' ] ?? null ) === 'Alice' ) ,
                $this->anything()
            ) ;

        $controller = $this->controller
        (
            usersModel    : $this->usersMock( $this->userDoc( email: 'alice@example.com' , givenName: 'Alice' , familyName: 'Martin' ) ) ,
            sessionsModel : $this->sessionsMock( [] ) ,
            idempotency   : $this->idempotencyMock() ,
            mailer        : $mailer
        ) ;

        $body   = $this->payload() ;
        $result = $controller->post( $this->request( $body , $this->signatureFor( $body ) ) , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testUserWithoutEmailSkipsMailButStillReturns200() :void
    {
        $mailer = $this->mailerMock() ;
        $mailer->expects( $this->never() )->method( 'sendTemplate' ) ;

        $controller = $this->controller
        (
            usersModel    : $this->usersMock( $this->userDoc() ) , // no email
            sessionsModel : $this->sessionsMock( [] ) ,
            idempotency   : $this->idempotencyMock() ,
            mailer        : $mailer
        ) ;

        $body   = $this->payload() ;
        $result = $controller->post( $this->request( $body , $this->signatureFor( $body ) ) , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testMailTransportFailureStillReturns200() :void
    {
        // Best-effort contract: a dispatch failure must never escalate to a
        // 500 that would make Zitadel retry the whole revocation.
        $mailer = $this->mailerMock() ;
        $mailer->method( 'sendTemplate' )->willThrowException( new RuntimeException( 'smtp down' ) ) ;

        $controller = $this->controller
        (
            usersModel    : $this->usersMock( $this->userDoc( email: 'bob@example.com' , givenName: 'Bob' ) ) ,
            sessionsModel : $this->sessionsMock( [] ) ,
            idempotency   : $this->idempotencyMock() ,
            mailer        : $mailer
        ) ;

        $body   = $this->payload() ;
        $result = $controller->post( $this->request( $body , $this->signatureFor( $body ) ) , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    // =========================================================================
    // The real constructor
    // =========================================================================

    /**
     * The constructor resolves the verifier and the idempotency reservation by their service
     * id, wires the models, the cache and the mailer, and reads the sender's identity, which
     * the mail then carries.
     */
    public function testTheConstructorWiresItsDependenciesAndTheMailIdentity() :void
    {
        $idempotency = $this->idempotencyMock() ;
        $variables   = null ;

        $mailer = $this->mailerMock() ;
        $mailer->expects( $this->once() )->method( 'sendTemplate' )->willReturnCallback
        (
            function( string $to , string $subject , string $template , array $vars = [] ) use ( &$variables ) :void
            {
                $variables = $vars ;
            }
        ) ;

        $controller = $this->wiredController
        (
            [
                ZitadelPasswordChangedWebhookController::IDEMPOTENCY    => self::IDEMPOTENCY_SERVICE ,
                ZitadelPasswordChangedWebhookController::USERS_MODEL    => $this->usersMock( $this->userDoc( email: 'alice@example.com' , givenName: 'Alice' ) ) ,
                ZitadelPasswordChangedWebhookController::SESSIONS_MODEL => $this->sessionsMock() ,
                ZitadelPasswordChangedWebhookController::MAILER         => $mailer ,
                ZitadelPasswordChangedWebhookController::EMAIL_CONFIG   =>
                [
                    Config::LOGO_URL      => 'https://app.example.com/logo.png' ,
                    Config::COMPANY_NAME  => 'Example' ,
                    Config::LOGIN_URL     => 'https://app.example.com/login' ,
                    Config::SUPPORT_EMAIL => 'support@example.com' ,
                ] ,
            ] ,
            new RecordingLogger() ,
            [ self::IDEMPOTENCY_SERVICE => $idempotency ]
        ) ;

        $this->assertSame( $idempotency , new ReflectionProperty( $controller , 'idempotency' )->getValue( $controller ) ) ;

        $body   = $this->payload() ;
        $result = $controller->post( $this->request( $body , $this->signatureFor( $body ) ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $result->getStatusCode() ) ;

        $this->assertSame( 'Example'                          , $variables[ 'companyName'  ] ?? null ) ;
        $this->assertSame( 'https://app.example.com/logo.png'  , $variables[ 'logoUrl'      ] ?? null ) ;
        $this->assertSame( 'https://app.example.com/login'     , $variables[ 'loginUrl'     ] ?? null ) ;
        $this->assertSame( 'support@example.com'               , $variables[ 'supportEmail' ] ?? null ) ;
    }

    // =========================================================================
    // The remaining branches
    // =========================================================================

    /**
     * Without a response nothing is answered ; without a request the answer is a 500.
     */
    public function testWithoutRequestOrResponse() :void
    {
        $controller = $this->controller() ;

        $this->assertNull( $controller->post( $this->request( $this->payload() ) , null ) ) ;
        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $controller->post( null , new Response() )->getStatusCode() ) ;
    }

    /**
     * An unreadable body is an empty one : once signed, it is still a malformed payload.
     */
    public function testAnUnreadableBodyIsAMalformedPayload() :void
    {
        $stream = $this->createStub( StreamInterface::class ) ;
        $stream->method( 'isReadable' )->willReturn( false ) ;

        $request = $this->request( '' , $this->signatureFor( '' ) )->withBody( $stream ) ;

        $result = $this->controller()->post( $request , new Response() ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $result->getStatusCode() ) ;
    }

    /**
     * Without a users model, the user cannot be resolved : the event is acknowledged.
     */
    public function testWithoutUsersModelTheEventIsAcknowledged() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController( [] , $logger ) ;

        $body   = $this->payload() ;
        $result = $controller->post( $this->request( $body , $this->signatureFor( $body ) ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $result->getStatusCode() ) ;
        $this->assertSame( 'user_not_found' , $logger->lines[ 0 ][ 'context' ][ 'outcome' ] ) ;
    }

    /**
     * A failure while handling the event answers 500, so Zitadel retries, and is logged.
     */
    /**
     * Zitadel gives no number to its events : the same body, received twice, revokes the sessions once.
     */
    public function testTheBodyOfZitadelReceivedTwiceIsHandledOnce() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController
        (
            [ ZitadelPasswordChangedWebhookController::IDEMPOTENCY => new WebhookIdempotency( new InMemoryMemcached() ) ] ,
            $logger
        ) ;

        foreach( [ 1 , 1 , 2 ] as $sequence )
        {
            $body = (string) json_encode
            ([
                'aggregateID'   => '12345' ,
                'aggregateType' => 'user' ,
                'instanceID'    => 'instance-1' ,
                'sequence'      => $sequence ,
                'event_type'    => 'user.human.password.changed' ,
                'created_at'    => '2026-12-29T13:05:02.123456789Z' ,
            ]) ;

            $result = $controller->post( $this->request( $body , $this->signatureFor( $body ) ) , new Response() ) ;

            $this->assertSame( HttpStatusCode::OK , $result->getStatusCode() ) ;
        }

        $this->assertSame( [ 'user_not_found' , 'duplicate' , 'user_not_found' ] , array_column( array_column( $logger->lines , 'context' ) , PasswordLogField::OUTCOME ) ) ;
        $this->assertSame( 'user.human.password.changed' , $logger->lines[ 0 ][ 'context' ][ PasswordLogField::EVENT_TYPE ] ) ;
    }

    /**
     * An event that failed is given back : its next delivery is handled, not taken for a duplicate.
     */
    public function testAnEventThatFailedIsHandledAgain() :void
    {
        $users = $this->createStub( Documents::class ) ;
        $users->method( 'get' )->willThrowException( new RuntimeException( 'read refused' ) ) ;

        $controller = $this->wiredController
        (
            [
                ZitadelPasswordChangedWebhookController::IDEMPOTENCY => new WebhookIdempotency( new InMemoryMemcached() ) ,
                ZitadelPasswordChangedWebhookController::USERS_MODEL => $users ,
            ] ,
            new RecordingLogger()
        ) ;

        $body = $this->payload() ;

        foreach( [ 'first' , 'second' ] as $delivery )
        {
            $result = $controller->post( $this->request( $body , $this->signatureFor( $body ) ) , new Response() ) ;

            $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $result->getStatusCode() , $delivery ) ;
        }
    }

    public function testAFailureAnswers500SoThatZitadelRetries() :void
    {
        $users = $this->createStub( Documents::class ) ;
        $users->method( 'get' )->willThrowException( new RuntimeException( 'read refused' ) ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController( [ ZitadelPasswordChangedWebhookController::USERS_MODEL => $users ] , $logger ) ;

        $body   = $this->payload() ;
        $result = $controller->post( $this->request( $body , $this->signatureFor( $body ) ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $result->getStatusCode() ) ;
        $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Zitadel password-changed webhook failed: read refused' , $logger->lines[ 0 ][ 'message' ] ) ;
        $this->assertSame( 'error' , $logger->lines[ 1 ][ 'context' ][ 'outcome' ] ) ;
    }

    // =========================================================================
    // The keep-current-session reservation
    // =========================================================================

    /**
     * The session reserved by `/me/password` is kept, and its reservation is consumed.
     */
    public function testTheReservedSessionIsKeptAndTheReservationConsumed() :void
    {
        $key = MePasswordController::KEEP_SESSION_KEY_PREFIX . '12345' ;

        $memcached = $this->createMock( Memcached::class ) ;
        $memcached->expects( $this->once() )->method( 'get'    )->with( $key )->willReturn( 's1' ) ;
        $memcached->expects( $this->once() )->method( 'delete' )->with( $key ) ;

        $this->assertSame( [ 's2' ] , $this->revokedWith( $memcached ) ) ;
    }

    /**
     * Without a reservation, every session is revoked.
     */
    public function testWithoutReservationEverySessionIsRevoked() :void
    {
        $memcached = $this->createMock( Memcached::class ) ;
        $memcached->expects( $this->once()  )->method( 'get'    )->willReturn( false ) ;
        $memcached->expects( $this->never() )->method( 'delete' ) ;

        $this->assertSame( [ 's1' , 's2' ] , $this->revokedWith( $memcached ) ) ;
    }

    /**
     * A cache that fails is logged, and every session is revoked.
     */
    public function testAFailingCacheIsLoggedAndEverySessionRevoked() :void
    {
        $memcached = $this->createStub( Memcached::class ) ;
        $memcached->method( 'get' )->willThrowException( new RuntimeException( 'cache down' ) ) ;

        $logger = new RecordingLogger() ;

        $this->assertSame( [ 's1' , 's2' ] , $this->revokedWith( $memcached , $logger ) ) ;

        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Keep-current-session reservation lookup failed for 12345: cache down' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    // =========================================================================
    // Helpers of the real constructor
    // =========================================================================

    /**
     * Runs the happy path with the given cache over two active sessions, and answers the keys
     * of the sessions it revoked.
     *
     * @param Memcached            $memcached The cache.
     * @param RecordingLogger|null $logger    The logger, if the test reads it.
     *
     * @return list<string>
     */
    private function revokedWith( Memcached $memcached , ?RecordingLogger $logger = null ) :array
    {
        $revoked  = [] ;
        $sessions = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' , 'update' ])->getMock() ;
        $sessions->method( 'list' )->willReturn([ (object) [ Schema::_KEY => 's1' ] , (object) [ Schema::_KEY => 's2' ] ]) ;
        $sessions->method( 'update' )->willReturnCallback
        (
            function( array $init ) use ( &$revoked ) :object
            {
                $revoked[] = $init[ Arango::VALUE ] ;

                $this->assertSame( SessionRevocationReason::PASSWORD_CHANGED , $init[ Arango::DOC ][ Session::REVOCATION_REASON ] ?? null ) ;

                return new stdClass() ;
            }
        ) ;

        $controller = $this->wiredController
        (
            [
                ZitadelPasswordChangedWebhookController::MEMCACHED      => $memcached ,
                ZitadelPasswordChangedWebhookController::USERS_MODEL    => $this->usersMock( $this->userDoc() ) ,
                ZitadelPasswordChangedWebhookController::SESSIONS_MODEL => $sessions ,
            ] ,
            $logger ?? new RecordingLogger()
        ) ;

        $body   = $this->payload() ;
        $result = $controller->post( $this->request( $body , $this->signatureFor( $body ) ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $result->getStatusCode() ) ;

        return $revoked ;
    }

    /**
     * A controller built through its real constructor : the signature verifier is resolved
     * from the container by its service id, as the definitions wire it.
     *
     * @param array<string, mixed> $init     The initialization keys.
     * @param RecordingLogger      $logger   The logger.
     * @param array<string, mixed> $services More services of the container.
     */
    private function wiredController( array $init , RecordingLogger $logger , array $services = [] ) :ZitadelPasswordChangedWebhookController
    {
        $container = ControllerContainer::create
        (
            $services +
            [
                LoggerInterface::class => $logger ,
                self::VERIFIER_SERVICE => new ZitadelSignatureVerifier( self::SECRET ) ,
            ]
        ) ;

        return new ZitadelPasswordChangedWebhookController
        (
            $container ,
            $init + [ ZitadelPasswordChangedWebhookController::SIGNATURE_VERIFIER => self::VERIFIER_SERVICE ]
        ) ;
    }
}
