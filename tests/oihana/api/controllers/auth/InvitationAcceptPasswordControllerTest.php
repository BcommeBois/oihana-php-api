<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\InvitationAcceptPasswordController;
use oihana\api\controllers\auth\enums\InvitationAcceptPasswordOutcome;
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
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LogLevel;

use ReflectionClass;

use ReflectionException;
use RuntimeException;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\middlewares\RecordingLogger;

use xyz\oihana\schema\constants\Oihana;

/**
 * Tests for {@see InvitationAcceptPasswordController}.
 *
 * The controller proxies a Zitadel set-password call and is responsible
 * for translating Zitadel failure modes (expired code / invalid code /
 * password-policy violation / Bearer KO / transport error) into a stable
 * API contract (204 / 400 / 410 / 502).
 *
 * The cases below pin the mapping so a future change to the heuristic
 * cannot silently break the contract the NextJS UI relies on.
 *
 * Discrimination relies primarily on stable Zitadel error IDs
 * (`CODE-QvUQ4P`, `CODE-woT0xc`, `COMMAND-2M9fs`) extracted from the
 * production response body — see {@see \oihana\zitadel\enums\ZitadelErrorId}
 * for the catalogue and the source-repo audit notes.
 *
 * The last case builds the controller with its real constructor, an audit
 * model that records its entries and a Zitadel client that throws : the
 * caller gets a `502`, the journal an error, and the audit one entry — none
 * of them carrying the password.
 */
#[CoversClass( InvitationAcceptPasswordController::class )]
#[AllowMockObjectsWithoutExpectations]
class InvitationAcceptPasswordControllerTest extends TestCase
{
    /**
     * Builds the controller with mocked dependencies, bypassing the
     * DI-heavy constructor so each test can target the mapping logic.
     *
     * `auditLogsModel` is left null on purpose: the controller's
     * `writeAudit()` short-circuits when the model is missing, which
     * keeps these tests focused on the HTTP-mapping behaviour.
     *
     * @throws ReflectionException
     */
    private function createController( ZitadelClient $zitadelClient ) :InvitationAcceptPasswordController
    {
        $ref        = new ReflectionClass( InvitationAcceptPasswordController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'auditLogsModel' )->setValue( $controller , null ) ;
        $ref->getProperty( 'zitadelClient'  )->setValue( $controller , $zitadelClient ) ;

        return $controller ;
    }

    /**
     * Forges a ZitadelClient stub whose `setPasswordWithVerificationCode`
     * returns the given structured result.
     */
    private function createZitadelClient( array $result ) :ZitadelClient
    {
        $zitadel = $this->createMock( ZitadelClient::class ) ;

        $zitadel->method( 'setPasswordWithVerificationCode' )->willReturn( $result ) ;

        return $zitadel ;
    }

    /**
     * Forges a request with a fully populated invitation accept-password body.
     */
    private function createRequest( ?array $body = null ) :ServerRequestInterface
    {
        $body ??=
        [
            'userId'           => '370443895894471629' ,
            'verificationCode' => 'W0UX8R' ,
            'password'         => 'NewP@ssw0rd!' ,
        ] ;

        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/invitations/accept-password' ) ;

        $request->getBody()->write( json_encode( $body ) ) ;
        $request->getBody()->rewind() ;

        return $request->withParsedBody( $body ) ;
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
    // Bug 2026-04-28 — expired verification code must yield 410 Gone
    // =========================================================================

    /**
     * Real Zitadel response captured by the NextJS UI on 2026-04-28.
     * Before the fix the controller flagged this as `password_policy`
     * (400) because the message did not contain the substring
     * "verification code". After the fix the `(CODE-QvUQ4P)` ID is
     * extracted via {@see \oihana\zitadel\enums\ZitadelErrorId::extractErrorId}
     * and matched to {@see \oihana\zitadel\enums\ZitadelErrorId::VERIFICATION_CODE_FAILURE_IDS},
     * surfacing as 410.
     *
     * @throws ReflectionException
     */
    public function testExpiredVerificationCodeMapsTo410() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure
        (
            ZitadelError::HTTP_ERROR ,
            400 ,
            (object) [ 'message' => 'Code is expired (CODE-QvUQ4P)' ] ,
            '{"code":9,"message":"Code is expired (CODE-QvUQ4P)","details":[]}'
        )) ;

        $controller = $this->createController( $zitadel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 410 , $response->getStatusCode() ) ;
        $this->assertSame( 'Verification code is invalid or has expired.' , $this->decodeBody( $response )[ 'details' ] ?? null ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testInvalidVerificationCodeMapsTo410() :void
    {
        // CODE-woT0xc : Errors.User.Code.Invalid (decrypted code mismatch).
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
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testCodeNotFoundMapsTo410() :void
    {
        // COMMAND-2M9fs : Errors.User.Code.NotFound (consumed or never issued).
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

    /**
     * Defense-in-depth fallback: future Zitadel release strips the ID
     * tag but keeps a code-related message. The keyword fallback should
     * still trigger the 410 mapping.
     *
     * @throws ReflectionException
     */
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

    // =========================================================================
    // Password policy violation must remain 400 with Zitadel message verbatim
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testPasswordPolicyViolationMapsTo400WithZitadelMessage() :void
    {
        // COMMA-* IDs come from internal/command/policy_password_complexity_model.go;
        // the human-readable message does not contain "code" so the
        // verification-code heuristic must NOT trip.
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

        $this->assertSame( 'Password is too short (COMMA-HuJf6)' , $body[ 'details' ] ?? null ) ;
    }

    // =========================================================================
    // Other branches — quick smoke coverage
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testSuccessfulSetPasswordReturns204() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::success
        (
            200 ,
            (object) [ 'details' => (object) [] ] ,
            '{"details":{}}'
        )) ;

        $controller = $this->createController( $zitadel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 204 , $response->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     * @throws Exception
     */
    public function testMissingRequiredFieldReturns400() :void
    {
        // No Zitadel call should be made — controller short-circuits.
        $zitadel    = $this->createMock( ZitadelClient::class ) ;
        $controller = $this->createController( $zitadel ) ;

        $response = $controller->post( $this->createRequest([ 'userId' => 'x' ]) , new Response() ) ;

        $this->assertSame( 400 , $response->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testTransportErrorMapsTo502() :void
    {
        $zitadel = $this->createZitadelClient( ZitadelOutput::failure( ZitadelError::TRANSPORT_ERROR , 0 ) ) ;

        $controller = $this->createController( $zitadel ) ;
        $response   = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( 502 , $response->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testZitadelUnauthenticatedMapsTo502() :void
    {
        // Bearer service account rejected by Zitadel — config issue.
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
    }

    /**
     * 🚨 The other half of the 401 branch, and it was covered by nothing.
     *
     * Zitadel answers 401 for two unrelated reasons : the verification code was already
     * used or has expired — by far the frequent one — or our own service account is no
     * longer accepted. Only the second is a 502 ; the first is a **410**, because the
     * person can fix it by asking for a new link. The body tells them apart, and the test
     * above only pinned the service-account half.
     * @return void
     * @throws ReflectionException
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
    }

    /**
     * And a 403 travels the same branch as a 401.
     * @throws ReflectionException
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

    /**
     * A Zitadel client that throws is a `502` : the error is logged, and the attempt is
     * audited without the password nor the code.
     *
     * @throws Exception
     */
    public function testAZitadelClientThatThrowsIsABadGatewayLoggedAndAudited() :void
    {
        $zitadel = $this->createMock( ZitadelClient::class ) ;
        $zitadel->expects( $this->once() )
                ->method( 'setPasswordWithVerificationCode' )
                ->willThrowException( new RuntimeException( 'connection reset' ) ) ;

        $audits = [] ;

        $auditLogs = $this->getMockBuilder( Documents::class )
                          ->disableOriginalConstructor()
                          ->onlyMethods([ 'insert' ])
                          ->getMock() ;

        $auditLogs->expects( $this->once() )
                  ->method( 'insert' )
                  ->willReturnCallback( function( array $init ) use ( &$audits ) :object
                  {
                      $audits[] = $init[ Arango::DOC ] ;
                      return (object) $init[ Arango::DOC ] ;
                  }) ;

        $controller = new InvitationAcceptPasswordController
        (
            ControllerContainer::create() ,
            [
                InvitationAcceptPasswordController::AUDIT_LOGS_MODEL => $auditLogs ,
                InvitationAcceptPasswordController::PURGE_AFTER      => 10 ,
                InvitationAcceptPasswordController::ZITADEL_CLIENT   => $zitadel ,
            ]
        ) ;

        $logger = new RecordingLogger() ;
        $controller->setLogger( $logger ) ;

        $response = $controller->post( $this->createRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::BAD_GATEWAY , $response->getStatusCode() ) ;
        $this->assertSame( InvitationAcceptPasswordOutcome::ERROR , $this->decodeBody( $response )[ Output::REASON ] ?? null ) ;

        $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertStringContainsString( 'connection reset' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;

        $this->assertCount( 1 , $audits ) ;
        $this->assertSame( InvitationAcceptPasswordOutcome::ERROR , $audits[ 0 ][ Oihana::OUTCOME     ] ?? null ) ;
        $this->assertSame( HttpStatusCode::BAD_GATEWAY            , $audits[ 0 ][ Oihana::STATUS_CODE ] ?? null ) ;

        $this->assertEqualsWithDelta( time() + 864000 , strtotime( (string) ( $audits[ 0 ][ AuditLog::PURGE_AT ] ?? '' ) ) , 60 ) ;

        $written = json_encode( [ $audits , $logger->lines ] ) ;

        $this->assertStringNotContainsString( 'NewP@ssw0rd!' , (string) $written , 'The password is never written.' ) ;
        $this->assertStringNotContainsString( 'W0UX8R'       , (string) $written , 'The code is never written.' ) ;
    }
}
