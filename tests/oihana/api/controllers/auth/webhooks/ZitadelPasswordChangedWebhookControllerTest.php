<?php

namespace tests\oihana\api\controllers\auth\webhooks;

use oihana\api\controllers\auth\webhooks\ZitadelPasswordChangedWebhookController;
use oihana\api\mail\MailerService;
use oihana\api\webhooks\WebhookIdempotency;
use oihana\api\webhooks\ZitadelSignatureVerifier;
use oihana\arango\models\Documents;
use oihana\enums\HashAlgorithm;

use RuntimeException;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface;

use ReflectionClass;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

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
}
