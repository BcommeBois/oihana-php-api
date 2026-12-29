<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\PasswordResetConfirmController;
use oihana\api\controllers\auth\enums\PasswordResetConfirmOutcome;
use oihana\api\middlewares\AuditLog;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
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

use stdClass;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\middlewares\RecordingLogger;

use xyz\oihana\schema\auth\Session;
use xyz\oihana\schema\constants\Oihana;
use xyz\oihana\schema\constants\SessionRevocationReason;

/**
 * Tests for {@see PasswordResetConfirmController}.
 *
 * Pins the contract:
 * - Outcome mapping (success 204 / 400 password_policy / 410 invalid_code /
 *   502 zitadel_*) — identical to {@see InvitationAcceptPasswordController}
 *   because the same Zitadel endpoint is proxied.
 * - Side-effects on success: the matching `password_resets` document is
 *   marked as `consumed` AND the user's active sessions are revoked inline
 *   (via {@see \oihana\api\controllers\auth\traits\SessionsRevokerTrait}).
 * - Side-effects on failure: nothing changes.
 */
#[CoversClass( PasswordResetConfirmController::class )]
#[AllowMockObjectsWithoutExpectations]
class PasswordResetConfirmControllerTest extends TestCase
{
    private function createController
    (
        ZitadelClient $zitadelClient ,
        ?Documents    $passwordResetsModel = null ,
        ?Documents    $sessionsModel       = null
    )
    :PasswordResetConfirmController
    {
        $ref        = new ReflectionClass( PasswordResetConfirmController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'auditLogsModel'      )->setValue( $controller , null ) ;
        $ref->getProperty( 'passwordResetsModel' )->setValue( $controller , $passwordResetsModel ) ;
        $ref->getProperty( 'sessionsModel'       )->setValue( $controller , $sessionsModel ) ;
        $ref->getProperty( 'zitadelClient'       )->setValue( $controller , $zitadelClient ) ;

        return $controller ;
    }

    private function createZitadelClient( array $result ) :ZitadelClient
    {
        $zitadel = $this->createMock( ZitadelClient::class ) ;

        $zitadel->method( 'setPasswordWithVerificationCode' )->willReturn( $result ) ;

        return $zitadel ;
    }

    private function createRequest( ?array $body = null ) :ServerRequestInterface
    {
        $body ??=
        [
            'userId'           => 'zitadel-sub-42' ,
            'verificationCode' => 'W0UX8R' ,
            'password'         => 'NewP@ssw0rd!' ,
        ] ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'POST' , '/password-reset/confirm' ) ;

        return $request->withParsedBody( $body ) ;
    }

    private function createPasswordResetsMock
    (
        array $listResult   = [] ,
        bool  $expectUpdate = false
    )
    :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $mock->method( 'list' )->willReturn( $listResult ) ;

        if( $expectUpdate )
        {
            $mock->expects( $this->atLeastOnce() )
                ->method( 'update' )
                ->willReturn( new stdClass() ) ;
        }
        else
        {
            $mock->method( 'update' )->willReturn( new stdClass() ) ;
        }

        return $mock ;
    }

    private function createSessionsMock( array $listResult = [] , bool $expectUpdate = false ) :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $mock->method( 'list' )->willReturn( $listResult ) ;

        if( $expectUpdate )
        {
            $mock->expects( $this->once() )
                ->method( 'update' )
                ->willReturn( new stdClass() ) ;
        }
        else
        {
            $mock->method( 'update' )->willReturn( new stdClass() ) ;
        }

        return $mock ;
    }

    private function resetDoc( string $key = 'reset-1' , string $object = '42' ) :stdClass
    {
        $r               = new stdClass() ;
        $r->_key         = $key ;
        $r->object       = $object ;
        $r->actionStatus = 'pending' ;

        return $r ;
    }

    private function sessionDoc( string $key = 's1' ) :stdClass
    {
        $s         = new stdClass() ;
        $s->_key   = $key ;
        $s->userId = '42' ;
        $s->active = true ;

        return $s ;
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

    public function testMissingRequiredFieldReturns400() :void
    {
        $zitadel    = $this->createMock( ZitadelClient::class ) ;
        $controller = $this->createController( $zitadel ) ;

        $response = $controller->post( $this->createRequest([ 'userId' => 'x' ]) , new Response() ) ;

        $this->assertSame( 400 , $response->getStatusCode() ) ;
        $this->assertSame( 'bad_request' , $this->decodeBody( $response )[ 'reason' ] ?? null ) ;
    }

    public function testSuccessfulSetReturns204AndMarksConsumedAndRevokesSessions() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::success
        (
            200 ,
            (object) [ 'details' => (object) [] ] ,
            '{"details":{}}'
        )) ;

        $passwordResetsModel = $this->createPasswordResetsMock
        (
            listResult  : [ $this->resetDoc() ] ,
            expectUpdate: true
        ) ;

        $sessionsModel = $this->createSessionsMock
        (
            listResult  : [ $this->sessionDoc() ] ,
            expectUpdate: true
        ) ;

        $controller = $this->createController( $zitadel , $passwordResetsModel , $sessionsModel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 204 , $response->getStatusCode() ) ;
    }

    /**
     * Each session closed says that the password changed.
     */
    public function testTheClosedSessionsSayThatThePasswordChanged() :void
    {
        $written  = [] ;
        $sessions = $this->createStub( Documents::class ) ;

        $sessions->method( 'list'   )->willReturn([ $this->sessionDoc( 's1' ) , $this->sessionDoc( 's2' ) ]) ;
        $sessions->method( 'update' )->willReturnCallback( function( array $init ) use ( &$written ) :stdClass
        {
            $written[ $init[ Arango::VALUE ] ] = $init[ Arango::DOC ][ Session::REVOCATION_REASON ] ?? null ;
            return new stdClass() ;
        }) ;

        $controller = $this->createController
        (
            $this->createZitadelClient( ZitadelOutput::success( 200 ) ) ,
            $this->createPasswordResetsMock( listResult : [ $this->resetDoc() ] ) ,
            $sessions
        ) ;

        $this->assertSame( 204 , $controller->post( $this->createRequest() , new Response() )->getStatusCode() ) ;
        $this->assertSame( [ 's1' => SessionRevocationReason::PASSWORD_CHANGED , 's2' => SessionRevocationReason::PASSWORD_CHANGED ] , $written ) ;
    }

    /**
     * 🚨 The reset row is looked up **once** on a successful set.
     *
     * It used to be read twice by its token hash : once to stamp it consumed, once to find
     * whose sessions to revoke. Two queries for one row, on the one path that matters. The
     * row is now read once and handed to both steps.
     *
     * 🔑 The second read was never a bug — the lookup filters on the token hash alone, never
     * on the status, so it still found the row after it had been stamped. It was a wasted
     * query, and this pins that it stays gone.
     */
    public function testTheResetRowIsReadOnceOnSuccess() :void
    {
        $resets = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $resets->expects( $this->once() )
            ->method( 'list' )
            ->willReturn([ $this->resetDoc() ]) ;

        $resets->method( 'update' )->willReturn( new stdClass() ) ;

        $controller = $this->createController
        (
            $this->createZitadelClient( ZitadelOutput::success
            (
                200 ,
                (object) [ 'details' => (object) [] ] ,
                '{"details":{}}'
            )) ,
            $resets ,
            $this->createSessionsMock([ $this->sessionDoc() ] , expectUpdate: true )
        ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 204 , $response->getStatusCode() ) ;
    }

    public function testSuccessWithoutMatchingResetDocStillReturns204() :void
    {
        // Edge case: success path but the password_resets row was already
        // cleaned up or never existed (defense). 204 still returned, the
        // markConsumed + session revocation are best-effort no-ops.
        $zitadel = $this->createZitadelClient( ZitadelOutput::success
        (
            200 ,
            (object) [ 'details' => (object) [] ] ,
            '{"details":{}}'
        )) ;

        $passwordResetsModel = $this->createPasswordResetsMock( listResult: [] ) ;
        $sessionsModel       = $this->createSessionsMock() ;

        $controller = $this->createController( $zitadel , $passwordResetsModel , $sessionsModel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 204 , $response->getStatusCode() ) ;
    }

    public function testExpiredVerificationCodeMapsTo410AndDoesNotMutate() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            400 ,
            (object) [ 'message' => 'Code is expired (CODE-QvUQ4P)' ] ,
            '{"code":9,"message":"Code is expired (CODE-QvUQ4P)","details":[]}'
        )) ;

        $passwordResetsModel = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $passwordResetsModel->expects( $this->never() )->method( 'update' ) ;

        $sessionsModel = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'list' , 'update' ])
            ->getMock() ;

        $sessionsModel->expects( $this->never() )->method( 'update' ) ;

        $controller = $this->createController( $zitadel , $passwordResetsModel , $sessionsModel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 410 , $response->getStatusCode() ) ;
        $this->assertSame( 'invalid_code' , $this->decodeBody( $response )[ 'reason' ] ?? null ) ;
    }

    public function testInvalidVerificationCodeMapsTo410() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            400 ,
            (object) [ 'message' => 'Code is invalid (CODE-woT0xc)' ] ,
            '{"code":3,"message":"Code is invalid (CODE-woT0xc)","details":[]}'
        )) ;

        $controller = $this->createController( $zitadel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 410 , $response->getStatusCode() ) ;
        $this->assertSame( 'invalid_code' , $this->decodeBody( $response )[ 'reason' ] ?? null ) ;
    }

    public function testCodeNotFoundMapsTo410() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            400 ,
            (object) [ 'message' => 'Code not found (COMMAND-2M9fs)' ] ,
            '{"code":9,"message":"Code not found (COMMAND-2M9fs)","details":[]}'
        )) ;

        $controller = $this->createController( $zitadel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 410 , $response->getStatusCode() ) ;
    }

    public function testCodeMessageWithoutIdStillMapsTo410() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            400 ,
            (object) [ 'message' => 'Code is expired' ] ,
            '{"code":9,"message":"Code is expired","details":[]}'
        )) ;

        $controller = $this->createController( $zitadel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 410 , $response->getStatusCode() ) ;
    }

    public function testPasswordPolicyViolationMapsTo400WithZitadelMessage() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            400 ,
            (object) [ 'message' => 'Password is too short (COMMA-HuJf6)' ] ,
            '{"code":3,"message":"Password is too short (COMMA-HuJf6)","details":[]}'
        )) ;

        $controller = $this->createController( $zitadel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 400 , $response->getStatusCode() ) ;

        $body = $this->decodeBody( $response ) ;

        $this->assertSame( 'password_policy' , $body[ 'reason' ] ?? null ) ;
        $this->assertSame( 'Password is too short (COMMA-HuJf6)' , $body[ 'details' ] ?? null ) ;
    }

    public function testTransportErrorMapsTo502() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure( ZitadelError::TRANSPORT_ERROR , 0 ) ) ;

        $controller = $this->createController( $zitadel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 502 , $response->getStatusCode() ) ;
        $this->assertSame( 'zitadel_unreachable' , $this->decodeBody( $response )[ 'reason' ] ?? null ) ;
    }

    public function testZitadelUnauthenticatedMapsTo502() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            401 ,
            (object) [ 'message' => 'unauthenticated' ] ,
            '{"code":16,"message":"unauthenticated","details":[]}'
        )) ;

        $controller = $this->createController( $zitadel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 502 , $response->getStatusCode() ) ;
        $this->assertSame( 'zitadel_unauthenticated' , $this->decodeBody( $response )[ 'reason' ] ?? null ) ;
    }

    /**
     * 🚨 The other half of the 401 branch, and it was covered by nothing.
     *
     * Zitadel answers 401 for two unrelated reasons : the verification code was already
     * used or has expired — by far the frequent one — or our own service account is no
     * longer accepted. Only the second is a 502 ; the first is a **410**, because the
     * person can fix it by asking for a new link. The body tells them apart, and the test
     * above only pinned the service-account half.
     */
    public function testAZitadelRefusalThatIsNotTheServiceAccountMapsTo410() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            401 ,
            (object) [ 'message' => 'Code is expired' ] ,
            '{"code":9,"message":"Code is expired","details":[]}'
        )) ;

        $controller = $this->createController( $zitadel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 410 , $response->getStatusCode() ) ;
        $this->assertSame( 'invalid_code' , $this->decodeBody( $response )[ 'reason' ] ?? null ) ;
    }

    /**
     * And a 403 travels the same branch as a 401.
     */
    public function testAForbiddenFromZitadelMapsTo410TheSameWay() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            403 ,
            (object) [ 'message' => 'Code is invalid' ] ,
            '{"code":7,"message":"Code is invalid","details":[]}'
        )) ;

        $controller = $this->createController( $zitadel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 410 , $response->getStatusCode() ) ;
    }

    public function testZitadel5xxMapsTo502() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            503 ,
            (object) [ 'message' => 'service unavailable' ] ,
            '{"code":14,"message":"service unavailable"}'
        )) ;

        $controller = $this->createController( $zitadel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 502 , $response->getStatusCode() ) ;
        $this->assertSame( 'zitadel_5xx' , $this->decodeBody( $response )[ 'reason' ] ?? null ) ;
    }

    // =========================================================================
    // The real constructor and the failures of the flow
    // =========================================================================

    /**
     * The constructor wires the audit, password-resets and sessions models and the client.
     */
    public function testTheConstructorWiresItsDependencies() :void
    {
        $audit    = $this->createStub( Documents::class ) ;
        $resets   = $this->createPasswordResetsMock() ;
        $sessions = $this->createSessionsMock() ;
        $zitadel  = $this->createStub( ZitadelClient::class ) ;

        $controller = $this->wiredController
        (
            [
                PasswordResetConfirmController::AUDIT_LOGS_MODEL      => $audit ,
                PasswordResetConfirmController::PASSWORD_RESETS_MODEL => $resets ,
                PasswordResetConfirmController::SESSIONS_MODEL        => $sessions ,
                PasswordResetConfirmController::ZITADEL_CLIENT        => $zitadel ,
            ] ,
            new RecordingLogger()
        ) ;

        $this->assertSame( $audit    , new ReflectionProperty( $controller , 'auditLogsModel'      )->getValue( $controller ) ) ;
        $this->assertSame( $resets   , new ReflectionProperty( $controller , 'passwordResetsModel' )->getValue( $controller ) ) ;
        $this->assertSame( $sessions , new ReflectionProperty( $controller , 'sessionsModel'       )->getValue( $controller ) ) ;
        $this->assertSame( $zitadel  , new ReflectionProperty( $controller , 'zitadelClient'       )->getValue( $controller ) ) ;
    }

    /**
     * A client that throws answers 502 with the `error` outcome : the failure is logged and
     * audited, and nothing is consumed.
     */
    public function testAThrowingClientAnswers502AndIsAudited() :void
    {
        $zitadel = $this->createStub( ZitadelClient::class ) ;
        $zitadel->method( 'setPasswordWithVerificationCode' )->willThrowException( new RuntimeException( 'connection reset' ) ) ;

        $resets = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' , 'update' ])->getMock() ;
        $resets->expects( $this->never() )->method( 'update' ) ;

        $audited = null ;
        $audit   = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'insert' ])->getMock() ;
        $audit->expects( $this->once() )->method( 'insert' )->willReturnCallback
        (
            function( array $init ) use ( &$audited ) :object
            {
                $audited = $init[ Arango::DOC ] ;
                return (object) $audited ;
            }
        ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController
        (
            [
                PasswordResetConfirmController::AUDIT_LOGS_MODEL      => $audit ,
                PasswordResetConfirmController::PASSWORD_RESETS_MODEL => $resets ,
                PasswordResetConfirmController::PURGE_AFTER           => 10 ,
                PasswordResetConfirmController::ZITADEL_CLIENT        => $zitadel ,
            ] ,
            $logger
        ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::BAD_GATEWAY , $response->getStatusCode() ) ;
        $this->assertSame( PasswordResetConfirmOutcome::ERROR , $this->decodeBody( $response )[ Output::REASON ] ?? null ) ;

        $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Password-reset confirm flow failed: connection reset' , $logger->lines[ 0 ][ 'message' ] ) ;

        $this->assertSame( PasswordResetConfirmOutcome::ERROR  , $audited[ Oihana::OUTCOME     ] ?? null ) ;
        $this->assertSame( HttpStatusCode::BAD_GATEWAY         , $audited[ Oihana::STATUS_CODE ] ?? null ) ;
        $this->assertSame( PasswordResetConfirmController::EVENT , $audited[ Oihana::EVENT     ] ?? null ) ;
        $this->assertEqualsWithDelta( time() + 864000 , strtotime( (string) ( $audited[ AuditLog::PURGE_AT ] ?? '' ) ) , 60 ) ;
    }

    /**
     * A row that cannot be stamped consumed is logged, and the password change still answers
     * 204 : Zitadel has already recorded it.
     */
    public function testAFailedConsumeIsLoggedAndTheChangeStillSucceeds() :void
    {
        $resets = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' , 'update' ])->getMock() ;
        $resets->method( 'list' )->willReturn([ $this->resetDoc() ]) ;
        $resets->expects( $this->once() )->method( 'update' )->willThrowException( new RuntimeException( 'write refused' ) ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController
        (
            [
                PasswordResetConfirmController::PASSWORD_RESETS_MODEL => $resets ,
                PasswordResetConfirmController::SESSIONS_MODEL        => $this->createSessionsMock( [ $this->sessionDoc() ] , true ) ,
                PasswordResetConfirmController::ZITADEL_CLIENT        => $this->createZitadelClient( ZitadelOutput::success( HttpStatusCode::OK ) ) ,
            ] ,
            $logger
        ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::NO_CONTENT , $response->getStatusCode() ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Failed to mark password_reset reset-1 as consumed: write refused' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * Zitadel has changed the password, then the reset row cannot be read : the change is
     * still answered 204 and audited as a success, the failed read is logged, and no
     * session is revoked under an empty user key.
     */
    public function testAFailedReadOfTheRowAfterTheChangeStillAnswers204() :void
    {
        $resets = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' , 'update' ])->getMock() ;
        $resets->method( 'list' )->willThrowException( new RuntimeException( 'database unreachable' ) ) ;
        $resets->expects( $this->never() )->method( 'update' ) ;

        $sessions = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' , 'update' ])->getMock() ;
        $sessions->expects( $this->never() )->method( 'list' ) ;

        $audited = null ;
        $audit   = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'insert' ])->getMock() ;
        $audit->expects( $this->once() )->method( 'insert' )->willReturnCallback
        (
            function( array $init ) use ( &$audited ) :object
            {
                $audited = $init[ Arango::DOC ] ;
                return (object) $audited ;
            }
        ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController
        (
            [
                PasswordResetConfirmController::AUDIT_LOGS_MODEL      => $audit ,
                PasswordResetConfirmController::PASSWORD_RESETS_MODEL => $resets ,
                PasswordResetConfirmController::SESSIONS_MODEL        => $sessions ,
                PasswordResetConfirmController::ZITADEL_CLIENT        => $this->createZitadelClient( ZitadelOutput::success( HttpStatusCode::OK ) ) ,
            ] ,
            $logger
        ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::NO_CONTENT , $response->getStatusCode() ) ;

        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Password-reset confirm: the reset row could not be read: database unreachable' , $logger->lines[ 0 ][ 'message' ] ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 1 ][ 'level' ] ) ;
        $this->assertSame
        (
            'Password-reset confirm: no reset row names the user, their sessions are left to the password-changed webhook.' ,
            $logger->lines[ 1 ][ 'message' ]
        ) ;

        $this->assertSame( PasswordResetConfirmOutcome::SUCCESS , $audited[ Oihana::OUTCOME     ] ?? null ) ;
        $this->assertSame( HttpStatusCode::NO_CONTENT           , $audited[ Oihana::STATUS_CODE ] ?? null ) ;
    }

    /**
     * A reset row that names no user leaves the sessions alone : no revocation is run under
     * an empty user key.
     */
    public function testARowWithoutAUserRevokesNoSession() :void
    {
        $row         = $this->resetDoc() ;
        $row->object = '' ;

        $sessions = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' , 'update' ])->getMock() ;
        $sessions->expects( $this->never() )->method( 'list' ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController
        (
            [
                PasswordResetConfirmController::PASSWORD_RESETS_MODEL => $this->createPasswordResetsMock( [ $row ] , true ) ,
                PasswordResetConfirmController::SESSIONS_MODEL        => $sessions ,
                PasswordResetConfirmController::ZITADEL_CLIENT        => $this->createZitadelClient( ZitadelOutput::success( HttpStatusCode::OK ) ) ,
            ] ,
            $logger
        ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::NO_CONTENT , $response->getStatusCode() ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
    }

    /**
     * A controller built through its real constructor, its logger handed over by the
     * container.
     *
     * @param array<string, mixed> $init   The initialization keys.
     * @param RecordingLogger      $logger The logger.
     */
    private function wiredController( array $init , RecordingLogger $logger ) :PasswordResetConfirmController
    {
        return new PasswordResetConfirmController( ControllerContainer::create([ LoggerInterface::class => $logger ]) , $init ) ;
    }
}
