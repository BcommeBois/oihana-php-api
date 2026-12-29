<?php

namespace tests\oihana\api\controllers\auth\webhooks ;

use RuntimeException ;

use DI\Container ;

use oihana\api\auth\enums\LoginAlertOutcome ;
use oihana\api\auth\LoginAlerter ;
use oihana\api\controllers\auth\enums\PasswordLogField ;
use oihana\api\controllers\auth\webhooks\traits\ZitadelWebhookTrait ;
use oihana\api\controllers\auth\webhooks\ZitadelLoginAlertWebhookController ;
use oihana\api\webhooks\WebhookIdempotency ;
use oihana\api\webhooks\ZitadelEvent ;
use oihana\api\webhooks\ZitadelSignatureVerifier ;

use oihana\enums\HashAlgorithm ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\TestWith ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Message\StreamInterface ;
use Psr\Log\LoggerInterface ;
use Psr\Log\LogLevel ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Factory\StreamFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\auth\casbin\mocks\InMemoryMemcached ;
use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\middlewares\RecordingLogger ;

/**
 * The receiver of the wrong passwords and of the locked accounts : what it refuses, what it hands over, and only once.
 */
#[CoversClass( ZitadelLoginAlertWebhookController::class )]
#[CoversTrait( ZitadelWebhookTrait::class )]
final class ZitadelLoginAlertWebhookControllerTest extends TestCase
{
    /**
     * The type of a locked account.
     */
    private const string LOCKED = 'user.locked' ;

    /**
     * The type of a wrong password.
     */
    private const string FAILED = 'user.human.password.check.failed' ;

    /**
     * The secret shared with Zitadel.
     */
    private const string SECRET = 'a-secret-for-the-tests' ;

    /**
     * What the alerter was handed.
     *
     * @var list<string>
     */
    private array $handled = [] ;

    /**
     * What was logged.
     */
    private RecordingLogger $logger ;

    protected function setUp() :void
    {
        $this->handled = [] ;
        $this->logger  = new RecordingLogger() ;
    }

    public function testTheTypeOfTheEventSaysWhatToDo() :void
    {
        $controller = $this->controller() ;

        $this->assertSame( 200 , $this->send( $controller , $this->body( self::FAILED , 1 ) ) ) ;
        $this->assertSame( 200 , $this->send( $controller , $this->body( self::LOCKED , 2 ) ) ) ;
        $this->assertSame( 200 , $this->send( $controller , $this->body( 'user.unlocked' , 3 ) ) ) ;

        $this->assertSame( [ 'failed account-1' , 'locked account-1' ] , $this->handled ) ;
        $this->assertSame( [ 'counted' , 'alerted' , 'ignored' ] , $this->outcomes() ) ;
        $this->assertSame( self::FAILED , $this->logger->lines[ 0 ][ 'context' ][ PasswordLogField::EVENT_TYPE   ] ) ;
        $this->assertSame( 'account-1'  , $this->logger->lines[ 0 ][ 'context' ][ PasswordLogField::AGGREGATE_ID ] ) ;
    }

    public function testTheSameEventIsHandledOnce() :void
    {
        $controller = $this->controller() ;

        $this->assertSame( 200 , $this->send( $controller , $this->body( self::FAILED , 1 ) ) ) ;
        $this->assertSame( 200 , $this->send( $controller , $this->body( self::FAILED , 1 ) ) ) ;
        $this->assertSame( 200 , $this->send( $controller , $this->body( self::FAILED , 2 ) ) ) ;

        $this->assertCount( 2 , $this->handled ) ;
        $this->assertSame( [ 'counted' , 'duplicate' , 'counted' ] , $this->outcomes() ) ;
    }

    public function testWithoutAMemoryOrWithoutARankEveryEventIsHandled() :void
    {
        $this->send( $controller = $this->controller( idempotency : null ) , $this->body( self::FAILED , 1 ) ) ;
        $this->send( $controller , $this->body( self::FAILED , 1 ) ) ;
        $this->assertCount( 2 , $this->handled ) ;

        $this->send( $controller = $this->controller() , '{"aggregateID":"account-1","event_type":"user.locked"}' ) ;
        $this->send( $controller , '{"aggregateID":"account-1","event_type":"user.locked"}' ) ;
        $this->assertCount( 4 , $this->handled ) ;
    }

    public function testAFailureAnswers500AndTheNextDeliveryIsHandled() :void
    {
        $alerter = static::getStubBuilder( LoginAlerter::class )->disableOriginalConstructor()->onlyMethods([ 'onAccountLocked' ])->getStub() ;
        $alerter->method( 'onAccountLocked' )->willReturnCallback( function() :string
        {
            $this->handled[] = 'locked' ;

            return count( $this->handled ) === 1 ? throw new RuntimeException( 'out of order' ) : LoginAlertOutcome::ALERTED ;
        } ) ;

        $controller = $this->controller( $alerter ) ;

        $this->assertSame( 500 , $this->send( $controller , $this->body( self::LOCKED , 1 ) ) ) ;
        $this->assertSame( LogLevel::ERROR , $this->logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Zitadel login-alert webhook failed: out of order' , $this->logger->lines[ 0 ][ 'message' ] ) ;

        $this->assertSame( 200 , $this->send( $controller , $this->body( self::LOCKED , 1 ) ) ) ;
        $this->assertCount( 2 , $this->handled ) ;
    }

    #[TestWith([ '{"aggregateID":"account-1","event_type":"user.locked","sequence":1}' , 'A Zitadel event cannot be released : cache down' ])]
    #[TestWith([ '{"aggregateID":"account-1","event_type":"user.locked"}'              , null ])]
    public function testAReleaseThatFailsIsLogged( string $body , ?string $warning ) :void
    {
        $alerter = static::getStubBuilder( LoginAlerter::class )->disableOriginalConstructor()->onlyMethods([ 'onAccountLocked' ])->getStub() ;
        $alerter->method( 'onAccountLocked' )->willThrowException( new RuntimeException( 'out of order' ) ) ;

        $idempotency = static::getStubBuilder( WebhookIdempotency::class )->disableOriginalConstructor()->onlyMethods([ 'release' , 'reserve' ])->getStub() ;
        $idempotency->method( 'reserve' )->willReturn( true ) ;
        $idempotency->method( 'release' )->willThrowException( new RuntimeException( 'cache down' ) ) ;

        $this->assertSame( 500 , $this->send( $this->controller( $alerter , $idempotency ) , $body ) ) ;

        $warnings = array_filter( $this->logger->lines , static fn( array $line ) :bool => $line[ 'level' ] === LogLevel::WARNING ) ;

        $this->assertSame( $warning === null ? [] : [ $warning ] , array_values( array_column( $warnings , 'message' ) ) ) ;
    }

    public function testARequestZitadelDidNotSignIsRefused() :void
    {
        $body       = $this->body( self::LOCKED , 1 ) ;
        $controller = $this->controller() ;

        $this->assertSame( 401 , $this->send( $controller , $body , null ) ) ;
        $this->assertSame( 401 , $this->send( $controller , $body , $this->signature( $body , 'another-secret' ) ) ) ;
        $this->assertSame( 401 , $this->send( $controller , $body , $this->signature( $body , self::SECRET , time() - 600 ) ) ) ;
        $this->assertSame( 401 , $this->send( $controller , $body , $this->signature( $this->body( self::LOCKED , 2 ) ) ) ) ;

        $this->assertSame( [] , $this->handled ) ;
        $this->assertStringEndsWith( 'missing_header' , $this->outcomes()[ 0 ] ) ;
        $this->assertStringEndsWith( 'bad_signature'  , $this->outcomes()[ 1 ] ) ;
    }

    public function testEveryRequestIsRefusedWithoutAVerifierOrWithoutASecret() :void
    {
        $body = $this->body( self::LOCKED , 1 ) ;

        $this->assertSame( 401 , $this->send( $this->controller( verifier : null ) , $body ) ) ;
        $this->assertSame( 401 , $this->send( $this->controller( verifier : new ZitadelSignatureVerifier( '' ) ) , $body , $this->signature( $body , '' ) ) ) ;
        $this->assertSame( [] , $this->handled ) ;
    }

    public function testABodyThatNamesNoAccountIsRefused() :void
    {
        $this->assertSame( 400 , $this->send( $this->controller() , '{"event_type":"user.locked"}' ) ) ;
        $this->assertSame( [ 'malformed_payload' ] , $this->outcomes() ) ;
    }

    public function testABodyThatCannotBeReadIsEmpty() :void
    {
        $stream = $this->createStub( StreamInterface::class ) ;
        $stream->method( 'isReadable' )->willReturn( false ) ;

        $request = $this->request( '' , $this->signature( '' ) )->withBody( $stream ) ;

        $this->assertSame( 400 , $this->controller()->post( $request , new Response() )?->getStatusCode() ) ;
    }

    public function testTheBodyIsPutBackAtItsBeginning() :void
    {
        $body    = $this->body( self::LOCKED , 1 ) ;
        $request = $this->request( $body , $this->signature( $body ) ) ;

        $this->controller()->post( $request , new Response() ) ;

        $this->assertSame( $body , $request->getBody()->getContents() ) ;
    }

    public function testWithoutAnAlerterEveryEventIsIgnored() :void
    {
        $controller = new ZitadelLoginAlertWebhookController
        (
            $this->container() ,
            [ ZitadelLoginAlertWebhookController::SIGNATURE_VERIFIER => new ZitadelSignatureVerifier( self::SECRET ) ]
        ) ;

        $this->assertSame( 200 , $this->send( $controller , $this->body( self::LOCKED , 1 ) ) ) ;
        $this->assertSame( [ 'ignored' ] , $this->outcomes() ) ;
    }

    public function testWithoutRequestOrResponse() :void
    {
        $this->assertNull( $this->controller()->post() ) ;
        $this->assertSame( 500 , $this->controller()->post( null , new Response() )?->getStatusCode() ) ;
    }

    /**
     * The body Zitadel sends.
     *
     * @param string $type     The type of the event.
     * @param int    $sequence The rank of the event.
     *
     * @return string The body, in JSON.
     */
    private function body( string $type , int $sequence ) :string
    {
        return (string) json_encode
        ([
            'aggregateID'   => 'account-1' ,
            'aggregateType' => 'user' ,
            'instanceID'    => 'instance-1' ,
            'sequence'      => $sequence ,
            'event_type'    => $type ,
            'created_at'    => '2026-12-29T13:05:02.123456789Z' ,
        ]) ;
    }

    /**
     * The container of the receiver.
     *
     * @return Container
     */
    private function container() :Container
    {
        return ControllerContainer::create( [ LoggerInterface::class => $this->logger ] ) ;
    }

    /**
     * Builds the receiver.
     *
     * @param LoginAlerter|null                   $alerter     The alerter ; one that keeps what it is handed by default.
     * @param WebhookIdempotency|false|null       $idempotency What handles an event once ; `null` for none.
     * @param ZitadelSignatureVerifier|false|null $verifier    What checks the signature ; `null` for none.
     *
     * @return ZitadelLoginAlertWebhookController
     */
    private function controller
    (
        ?LoginAlerter                       $alerter     = null ,
        WebhookIdempotency|false|null       $idempotency = false ,
        ZitadelSignatureVerifier|false|null $verifier    = false
    )
    :ZitadelLoginAlertWebhookController
    {
        if( $alerter === null )
        {
            $alerter = static::getStubBuilder( LoginAlerter::class )->disableOriginalConstructor()->onlyMethods([ 'onAccountLocked' , 'onPasswordFailed' ])->getStub() ;

            $alerter->method( 'onAccountLocked'  )->willReturnCallback( fn( ZitadelEvent $event ) => $this->keep( 'locked' , $event , LoginAlertOutcome::ALERTED ) ) ;
            $alerter->method( 'onPasswordFailed' )->willReturnCallback( fn( ZitadelEvent $event ) => $this->keep( 'failed' , $event , LoginAlertOutcome::COUNTED ) ) ;
        }

        return new ZitadelLoginAlertWebhookController
        (
            $this->container() ,
            [
                ZitadelLoginAlertWebhookController::IDEMPOTENCY        => $idempotency === false ? new WebhookIdempotency( new InMemoryMemcached() ) : $idempotency ,
                ZitadelLoginAlertWebhookController::LOGIN_ALERTER      => $alerter ,
                ZitadelLoginAlertWebhookController::SIGNATURE_VERIFIER => $verifier === false ? new ZitadelSignatureVerifier( self::SECRET ) : $verifier ,
            ]
        ) ;
    }

    /**
     * Keeps what the alerter is handed.
     *
     * @param string       $what    The method called.
     * @param ZitadelEvent $event   The event.
     * @param string       $outcome What it answers.
     *
     * @return string The outcome.
     */
    private function keep( string $what , ZitadelEvent $event , string $outcome ) :string
    {
        $this->handled[] = $what . ' ' . $event->aggregateId ;

        return $outcome ;
    }

    /**
     * How each request ended, as logged.
     *
     * @return list<string>
     */
    private function outcomes() :array
    {
        return array_column( array_column( $this->logger->lines , 'context' ) , PasswordLogField::OUTCOME ) ;
    }

    /**
     * Builds a request.
     *
     * @param string      $body      The body.
     * @param string|null $signature The header of the signature ; `null` for none.
     *
     * @return ServerRequestInterface
     */
    private function request( string $body , ?string $signature ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()
            ->createServerRequest( 'POST' , '/webhooks/zitadel/user-locked' )
            ->withBody( new StreamFactory()->createStream( $body ) ) ;

        return $signature === null ? $request : $request->withHeader( ZitadelSignatureVerifier::DEFAULT_HEADER_NAME , $signature ) ;
    }

    /**
     * Sends a body to a receiver.
     *
     * @param ZitadelLoginAlertWebhookController $controller The receiver.
     * @param string                             $body       The body.
     * @param string|false|null                  $signature  The header of the signature ; the right one by default, `null` for none.
     *
     * @return int|null The status of the answer.
     */
    private function send( ZitadelLoginAlertWebhookController $controller , string $body , string|false|null $signature = false ) :?int
    {
        return $controller->post( $this->request( $body , $signature === false ? $this->signature( $body ) : $signature ) , new Response() )?->getStatusCode() ;
    }

    /**
     * Signs a body as Zitadel does.
     *
     * @param string   $body   The body.
     * @param string   $secret The secret.
     * @param int|null $time   When it is signed ; now by default.
     *
     * @return string The header.
     */
    private function signature( string $body , string $secret = self::SECRET , ?int $time = null ) :string
    {
        $time ??= time() ;

        return 't=' . $time . ',v1=' . hash_hmac( HashAlgorithm::SHA256 , $time . '.' . $body , $secret ) ;
    }
}
