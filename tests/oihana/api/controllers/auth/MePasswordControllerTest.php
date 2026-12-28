<?php

namespace tests\oihana\api\controllers\auth;

use Memcached;

use oihana\api\controllers\auth\MePasswordController;
use oihana\api\controllers\auth\enums\MePasswordChangeOutcome;
use oihana\api\middlewares\AuditLog;
use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\enums\http\RequestAttribute;
use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\ZitadelClient;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use ReflectionClass;
use ReflectionProperty;
use RuntimeException;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\middlewares\RecordingLogger;

/**
 * Tests for {@see MePasswordController}.
 *
 * The controller proxies a Zitadel `setPasswordWithCurrentPassword` call
 * and is responsible for translating Zitadel failure modes (wrong current
 * password / password unchanged / password-policy violation / Bearer KO /
 * transport error) into a stable API contract (204 / 400 / 401 / 502).
 *
 * The cases below pin the mapping so a future change to the heuristic
 * cannot silently break the contract the NextJS UI relies on.
 *
 * Discrimination relies primarily on stable Zitadel error IDs
 * (`COMMAND-3M0fs` / `COMMAND-Aesh5`) extracted from the production
 * response body — see {@see \oihana\zitadel\enums\ZitadelErrorId} for
 * the catalogue and the source-repo audit notes.
 */
#[CoversClass( MePasswordController::class )]
#[AllowMockObjectsWithoutExpectations]
class MePasswordControllerTest extends TestCase
{
    private const string IDENTIFIER = '370443895894471629' ;
    private const string SESSION_KEY = 'session-abc-123' ;

    /**
     * Builds the controller with mocked dependencies, bypassing the
     * DI-heavy constructor so each test can target the mapping logic.
     *
     * `auditLogsModel` is left null on purpose: the controller's
     * `writeAudit()` short-circuits when the model is missing, which
     * keeps these tests focused on the HTTP-mapping behaviour.
     */
    private function createController
    (
        ?ZitadelClient $zitadelClient = null ,
        ?Memcached     $memcached     = null
    )
    :MePasswordController
    {
        $ref        = new ReflectionClass( MePasswordController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'auditLogsModel' )->setValue( $controller , null ) ;
        $ref->getProperty( 'memcached'      )->setValue( $controller , $memcached ) ;
        $ref->getProperty( 'zitadelClient'  )->setValue( $controller , $zitadelClient ) ;

        return $controller ;
    }

    /**
     * Forges a ZitadelClient stub whose `setPasswordWithCurrentPassword`
     * returns the given structured result.
     */
    private function createZitadelClient( array $result ) :ZitadelClient
    {
        $zitadel = $this->createMock( ZitadelClient::class ) ;

        $zitadel->method( 'setPasswordWithCurrentPassword' )->willReturn( $result ) ;

        return $zitadel ;
    }

    /**
     * Forges a request with a fully populated change-password body and
     * the JWT attributes the middleware would normally pose.
     */
    private function createRequest
    (
        ?array  $body       = null ,
        ?string $identifier = self::IDENTIFIER ,
        ?string $sessionKey = self::SESSION_KEY
    )
    :ServerRequestInterface
    {
        $body ??=
        [
            'currentPassword' => 'CurrentP@ss1!' ,
            'newPassword'     => 'NewP@ssw0rd!' ,
        ] ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'POST' , '/me/password' ) ;

        $request->getBody()->write( json_encode( $body ) ) ;
        $request->getBody()->rewind() ;

        $request = $request->withParsedBody( $body ) ;

        if( $identifier !== null )
        {
            $request = $request->withAttribute( RequestAttribute::USER_ID , $identifier ) ;
        }

        if( $sessionKey !== null )
        {
            $request = $request->withAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY , $sessionKey ) ;
        }

        return $request ;
    }

    private function decodeBody( ResponseInterface $response ) :array
    {
        $raw = (string) $response->getBody() ;

        if( $raw === '' )
        {
            return [] ;
        }

        $decoded = json_decode( $raw , true ) ;

        return is_array( $decoded ) ? $decoded : [] ;
    }

    // =========================================================================
    // Happy path
    // =========================================================================

    public function testSuccessReturns204() :void
    {
        $zitadel    = $this->createZitadelClient( ZitadelOutput::success( 200 ) ) ;
        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 204 , $response->getStatusCode() ) ;
        $this->assertSame( '' , (string) $response->getBody() ) ;
    }

    public function testSuccessReservesKeepCurrentSessionInMemcached() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::success( 200 ) ) ;

        $memcached = $this->createMock( Memcached::class ) ;
        $memcached->expects( $this->once() )
            ->method( 'set' )
            ->with
            (
                $this->equalTo( MePasswordController::KEEP_SESSION_KEY_PREFIX . self::IDENTIFIER ) ,
                $this->equalTo( self::SESSION_KEY ) ,
                $this->equalTo( MePasswordController::KEEP_SESSION_TTL )
            )
            ->willReturn( true ) ;

        $controller = $this->createController( zitadelClient : $zitadel , memcached : $memcached ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 204 , $response->getStatusCode() ) ;
    }

    public function testNoMemcachedReservationWhenSessionKeyAttributeMissing() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::success( 200 ) ) ;

        $memcached = $this->createMock( Memcached::class ) ;
        $memcached->expects( $this->never() )->method( 'set' ) ;

        $controller = $this->createController( zitadelClient : $zitadel , memcached : $memcached ) ;
        $request    = $this->createRequest( sessionKey : null ) ;

        $response = $controller->post( $request , new Response() ) ;

        $this->assertSame( 204 , $response->getStatusCode() ) ;
    }

    // =========================================================================
    // Caller-side errors
    // =========================================================================

    public function testMissingCurrentPasswordReturns400BadRequest() :void
    {
        $zitadel    = $this->createZitadelClient([ 'success' => false , 'status' => 0 , 'body' => null , 'rawBody' => '' , 'error' => null ]) ;
        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $request = $this->createRequest( body : [ 'newPassword' => 'NewP@ssw0rd!' ] ) ;

        $response = $controller->post( $request , new Response() ) ;
        $body     = $this->decodeBody( $response ) ;

        $this->assertSame( 400 , $response->getStatusCode() ) ;
        $this->assertSame( 'error' , $body[ 'status' ] ?? null ) ;
        $this->assertSame( MePasswordChangeOutcome::BAD_REQUEST , $body[ 'reason' ] ?? null ) ;
        $this->assertStringContainsString( 'Missing required field' , $body[ 'details' ] ?? '' ) ;
    }

    public function testMissingNewPasswordReturns400BadRequest() :void
    {
        $zitadel    = $this->createZitadelClient([ 'success' => false , 'status' => 0 , 'body' => null , 'rawBody' => '' , 'error' => null ]) ;
        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $request = $this->createRequest( body : [ 'currentPassword' => 'CurrentP@ss1!' ] ) ;

        $response = $controller->post( $request , new Response() ) ;

        $this->assertSame( 400 , $response->getStatusCode() ) ;
    }

    public function testNoJwtReturns401() :void
    {
        $zitadel    = $this->createZitadelClient( ZitadelOutput::success( 200 ) ) ;
        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $request = $this->createRequest( identifier : null , sessionKey : null ) ;

        $response = $controller->post( $request , new Response() ) ;

        $this->assertSame( 401 , $response->getStatusCode() ) ;
    }

    // =========================================================================
    // Wrong current password — must yield 401
    // =========================================================================

    public function testWrongCurrentPasswordIdMapsTo401() :void
    {
        $rawBody = '{"code":3,"message":"Password is invalid (COMMAND-3M0fs)"}' ;

        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            400 ,
            json_decode( $rawBody ) ,
            $rawBody
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;
        $body     = $this->decodeBody( $response ) ;

        $this->assertSame( 401 , $response->getStatusCode() ) ;
        $this->assertSame( 'Current password is incorrect.' , $body[ 'details' ] ?? null ) ;
        $this->assertSame( MePasswordChangeOutcome::WRONG_CURRENT_PASSWORD , $body[ 'reason' ] ?? null ) ;
    }

    public function testPasswordNotChangedIdMapsTo401() :void
    {
        $rawBody = '{"code":9,"message":"Password not changed (COMMAND-Aesh5)"}' ;

        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            400 ,
            json_decode( $rawBody ) ,
            $rawBody
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 401 , $response->getStatusCode() ) ;
    }

    public function testWrongCurrentPasswordKeywordFallbackMapsTo401() :void
    {
        // Defensive — if Zitadel ever strips the (KIND-XXXX) tag, the
        // keyword fallback should still flag the 400 as a wrong-current
        // password attempt rather than a password-policy violation.
        $rawBody = '{"code":3,"message":"Password is invalid"}' ;

        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            400 ,
            json_decode( $rawBody ) ,
            $rawBody
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 401 , $response->getStatusCode() ) ;
    }

    // =========================================================================
    // Password policy violation — Zitadel message forwarded verbatim
    // =========================================================================

    public function testPasswordPolicyViolationReturns400WithZitadelMessage() :void
    {
        $rawBody = '{"code":3,"message":"Password length must be at least 12 (COMMA-LengthH)"}' ;

        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            400 ,
            json_decode( $rawBody ) ,
            $rawBody
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;
        $body     = $this->decodeBody( $response ) ;

        $this->assertSame( 400 , $response->getStatusCode() ) ;
        $this->assertSame( 'Password length must be at least 12 (COMMA-LengthH)' , $body[ 'details' ] ?? null ) ;
        $this->assertSame( MePasswordChangeOutcome::PASSWORD_POLICY , $body[ 'reason' ] ?? null ) ;
    }

    // =========================================================================
    // Identity-provider side errors — 502 family
    // =========================================================================

    public function testTransportErrorReturns502() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure( ZitadelError::TRANSPORT_ERROR , 0 ) ) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 502 , $response->getStatusCode() ) ;
    }

    public function testNoTokenReturns502() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure( ZitadelError::NO_TOKEN , 0 ) ) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 502 , $response->getStatusCode() ) ;
    }

    public function testZitadel5xxReturns502() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            503 ,
            null ,
            '{"code":14,"message":"Service unavailable"}'
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 502 , $response->getStatusCode() ) ;
    }

    // =========================================================================
    // The new password is the one already stored
    // =========================================================================

    /**
     * The body the identity provider really answers for that case : a bare
     * internal error, naming no failure mode.
     */
    private const string UNNAMED_INTERNAL_ERROR =
        '{"code":13, "message":"An internal error occurred (COMMAND-CahN2)", "details":[{"@type":"type.googleapis.com/zitadel.v1.ErrorDetail", "id":"COMMAND-CahN2", "message":"An internal error occurred"}]}' ;

    /**
     * A body where the same password is sent twice.
     *
     * @return array<string, string>
     */
    private function sameTwice( string $password = 'CurrentP@ss1!' ) :array
    {
        return [ 'currentPassword' => $password , 'newPassword' => $password ] ;
    }

    /**
     * 🚨 The regression this compensation exists for : a slip of the hand used to
     * answer `502`, a server error, because the provider stopped naming the refusal.
     */
    public function testTheSamePasswordTwiceAnswers401WhenTheRefusalNamesNothing() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            500 ,
            null ,
            self::UNNAMED_INTERNAL_ERROR
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest( $this->sameTwice() ) , new Response() ) ;

        $this->assertSame( 401 , $response->getStatusCode() ) ;

        $body = $this->decodeBody( $response ) ;

        $this->assertSame( MePasswordChangeOutcome::PASSWORD_NOT_CHANGED , $body[ 'reason' ] ?? null ) ;
    }

    /**
     * The reason is its own, not the wrong-current-password one : the journal has
     * to keep somebody probing an account apart from somebody mistyping a form.
     */
    public function testTheSamePasswordTwiceIsNotJournalledAsAWrongCurrentPassword() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            500 ,
            null ,
            self::UNNAMED_INTERNAL_ERROR
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest( $this->sameTwice() ) , new Response() ) ;

        $this->assertNotSame
        (
            MePasswordChangeOutcome::WRONG_CURRENT_PASSWORD ,
            $this->decodeBody( $response )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * An unexpected status reads the same way — the compensation is keyed on the
     * refusal naming nothing, not on one status.
     */
    public function testTheSamePasswordTwiceAlsoAnswers401OnAnUnexpectedStatus() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            418 ,
            null ,
            self::UNNAMED_INTERNAL_ERROR
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest( $this->sameTwice() ) , new Response() ) ;

        $this->assertSame( 401 , $response->getStatusCode() ) ;
    }

    /**
     * 🚨 A real outage stays an outage. Two different passwords carry no claim
     * about the stored one, so nothing is reinterpreted.
     */
    public function testAServerFaultStaysA502WhenThePasswordsDiffer() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            500 ,
            null ,
            self::UNNAMED_INTERNAL_ERROR
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 502 , $response->getStatusCode() ) ;
    }

    /**
     * 🚨 A provider that was never reached refused nothing, so there is nothing to
     * read — even when the two passwords are the same.
     */
    public function testAnUnreachableProviderStaysA502EvenOnTheSamePasswordTwice() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure( ZitadelError::TRANSPORT_ERROR ) ) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest( $this->sameTwice() ) , new Response() ) ;

        $this->assertSame( 502 , $response->getStatusCode() ) ;
    }

    /**
     * 🚨 A policy violation keeps its own answer and its own message. The stored
     * password passed the policy when it was posed, but a policy tightened since
     * refuses it — and saying which rule it breaks helps more than « unchanged ».
     */
    public function testAPolicyViolationKeepsItsMessageOnTheSamePasswordTwice() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            400 ,
            null ,
            '{"message":"Errors.User.PasswordComplexityPolicy.MinLength (COMMAND-Zzz111)"}'
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest( $this->sameTwice() ) , new Response() ) ;

        $this->assertSame( 400 , $response->getStatusCode() ) ;
        $this->assertSame( MePasswordChangeOutcome::PASSWORD_POLICY , $this->decodeBody( $response )[ 'reason' ] ?? null ) ;
    }

    /**
     * And a refusal the provider still names keeps that name, same password or not.
     */
    public function testAWrongCurrentPasswordKeepsItsOwnReason() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            400 ,
            null ,
            '{"message":"Errors.User.Password.Invalid (COMMAND-3M0fs)"}'
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest( $this->sameTwice() ) , new Response() ) ;

        $this->assertSame( 401 , $response->getStatusCode() ) ;
        $this->assertSame( MePasswordChangeOutcome::WRONG_CURRENT_PASSWORD , $this->decodeBody( $response )[ 'reason' ] ?? null ) ;
    }

    public function testZitadelBearerKoReturns502() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            401 ,
            null ,
            '{"code":16,"message":"unauthenticated"}'
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 502 , $response->getStatusCode() ) ;
    }

    /**
     * 🚨 A Zitadel refusal that says nothing about our service account is **still** a 502
     * here, and that is what tells this surface apart from the other two.
     *
     * On the invitation and the reset, a 401 usually means the verification code was
     * refused, so they answer 410 and invite the person to ask for a new link. `/me` has no
     * verification code at all : whatever the body says, a refusal from Zitadel is our
     * problem, not the caller's. The test above only exercised the keyword branch.
     */
    public function testAZitadelRefusalWithoutTheKeywordIsStillA502Here() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            401 ,
            null ,
            '{"code":7,"message":"Permission denied"}'
        )) ;

        $controller = $this->createController( zitadelClient : $zitadel ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 502 , $response->getStatusCode() ) ;
    }

    // =========================================================================
    // The real constructor and the failures of the flow
    // =========================================================================

    /**
     * With the days of the definition, the audit entry carries the date it is removed.
     */
    public function testTheAuditEntryCarriesTheDateItIsRemoved() :void
    {
        $audited = null ;
        $audit   = $this->createStub( Documents::class ) ;
        $audit->method( 'insert' )->willReturnCallback( function( array $init ) use ( &$audited ) :object
        {
            $audited = $init[ Arango::DOC ] ;
            return (object) $audited ;
        }) ;

        $controller = $this->wiredController
        (
            [
                MePasswordController::AUDIT_LOGS_MODEL => $audit ,
                MePasswordController::PURGE_AFTER      => 10 ,
                MePasswordController::ZITADEL_CLIENT   => $this->createStub( ZitadelClient::class ) ,
            ] ,
            new RecordingLogger()
        ) ;

        $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertEqualsWithDelta( time() + 864000 , strtotime( (string) ( $audited[ AuditLog::PURGE_AT ] ?? '' ) ) , 60 ) ;
    }

    /**
     * The constructor wires the audit model, the cache and the client.
     */
    public function testTheConstructorWiresItsDependencies() :void
    {
        $audit     = $this->createStub( Documents::class ) ;
        $memcached = $this->createStub( Memcached::class ) ;
        $zitadel   = $this->createStub( ZitadelClient::class ) ;

        $controller = $this->wiredController
        (
            [
                MePasswordController::AUDIT_LOGS_MODEL => $audit ,
                MePasswordController::MEMCACHED        => $memcached ,
                MePasswordController::ZITADEL_CLIENT   => $zitadel ,
            ] ,
            new RecordingLogger()
        ) ;

        $this->assertSame( $audit     , new ReflectionProperty( $controller , 'auditLogsModel' )->getValue( $controller ) ) ;
        $this->assertSame( $memcached , $controller->memcached ) ;
        $this->assertSame( $zitadel   , new ReflectionProperty( $controller , 'zitadelClient'  )->getValue( $controller ) ) ;
    }

    /**
     * A client that throws answers 502 with the `error` outcome, and is logged.
     */
    public function testAThrowingClientAnswers502() :void
    {
        $zitadel = $this->createStub( ZitadelClient::class ) ;
        $zitadel->method( 'setPasswordWithCurrentPassword' )->willThrowException( new RuntimeException( 'connection reset' ) ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController( [ MePasswordController::ZITADEL_CLIENT => $zitadel ] , $logger ) ;

        $response = $controller->post( $this->createRequest( sessionKey: null ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::BAD_GATEWAY , $response->getStatusCode() ) ;
        $this->assertSame( MePasswordChangeOutcome::ERROR , $this->decodeBody( $response )[ Output::REASON ] ?? null ) ;
        $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Me password-change flow failed: connection reset' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * A cache that refuses the reservation is logged, and the password change still goes
     * through.
     */
    public function testAFailedReservationIsLoggedAndTheChangeStillGoes() :void
    {
        $memcached = $this->createStub( Memcached::class ) ;
        $memcached->method( 'set' )->willThrowException( new RuntimeException( 'cache down' ) ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController
        (
            [
                MePasswordController::MEMCACHED      => $memcached ,
                MePasswordController::ZITADEL_CLIENT => $this->createZitadelClient( ZitadelOutput::success( HttpStatusCode::OK ) ) ,
            ] ,
            $logger
        ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::NO_CONTENT , $response->getStatusCode() ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Keep-current-session reservation failed for ' . self::IDENTIFIER . ': cache down' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * A controller built through its real constructor, its logger handed over by the
     * container.
     *
     * @param array<string, mixed> $init   The initialization keys.
     * @param RecordingLogger      $logger The logger.
     */
    private function wiredController( array $init , RecordingLogger $logger ) :MePasswordController
    {
        return new MePasswordController( ControllerContainer::create([ LoggerInterface::class => $logger ]) , $init ) ;
    }
}
