<?php

namespace tests\oihana\api\controllers\auth;

use RuntimeException;
use stdClass;

use oihana\api\controllers\auth\MeEmailController;
use oihana\api\enums\ApiReason;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\ZitadelClient;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LogLevel;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\middlewares\RecordingLogger;

use xyz\oihana\schema\auth\User;

/**
 * The self-service routes of an email change : the request (`POST /me/email`), its
 * public confirmation (`POST /me/email/confirm`) and its cancellation
 * (`DELETE /me/email/pending`).
 *
 * The controller only resolves the caller from the `sub` of its token and turns the
 * result of the shared flow into a response : the tests check each answer it gives —
 * anonymous caller, missing field, unknown user, refused flow, success — and that an
 * unexpected failure is logged and answered as a generic 500. The flow itself is
 * essayed on its own, in the test of `EmailChangeTrait`. The values are fictional.
 */
#[CoversClass( MeEmailController::class )]
#[AllowMockObjectsWithoutExpectations]
final class MeEmailControllerTest extends TestCase
{
    private const string CODE = 'C0DE-1234' ;

    private const string IDENTIFIER = 'zitadel-sub-42' ;

    // =========================================================================
    // DELETE /me/email/pending
    // =========================================================================

    public function testAnAnonymousCallerCannotCancel() :void
    {
        $response = $this->controller()->delete( $this->request( anonymous : true ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::UNAUTHORIZED , $this->statusOf( $response ) ) ;
    }

    public function testCancellingForAnUnknownCallerIsNotFound() :void
    {
        $response = $this->controller( $this->users( null ) )->delete( $this->request() , new Response() ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->statusOf( $response ) ) ;
    }

    public function testARefusedCancellationAnswersTheReasonOfTheFlow() :void
    {
        $user = $this->alice( [ User::PENDING_EMAIL => 'bob@example.com' ] ) ;

        $response = $this->controller( $this->users( $user ) )->delete( $this->request() , new Response() ) ;

        $this->assertSame( HttpStatusCode::SERVICE_UNAVAILABLE , $this->statusOf( $response ) ) ;
        $this->assertSame( ApiReason::ZITADEL_NOT_CONFIGURED , $this->bodyOf( $response )[ Output::REASON ] ?? null ) ;
    }

    public function testCancellingWithoutAPendingChangeAnswersTheCurrentState() :void
    {
        $response = $this->controller( $this->users( $this->alice() ) )->delete( $this->request() , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $this->statusOf( $response ) ) ;
        $this->assertSame( 'alice@example.com' , $this->bodyOf( $response )[ Output::RESULT ][ Schema::EMAIL ] ?? null ) ;
    }

    public function testAFailingCancellationIsLoggedAndAnsweredAsAServerError() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->controller( $this->failingUsers() ) ;
        $controller->setLogger( $logger ) ;

        $response = $controller->delete( $this->request() , new Response() ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->statusOf( $response ) ) ;
        $this->assertSame( 'Email cancellation failed' , $this->bodyOf( $response )[ Output::DETAILS ] ?? null ) ;
        $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertSame( 'DELETE /me/email/pending failed: database unreachable' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    // =========================================================================
    // POST /me/email
    // =========================================================================

    public function testAnAnonymousCallerCannotRequestAChange() :void
    {
        $response = $this->controller()->post( $this->request( [ Schema::EMAIL => 'bob@example.com' ] , anonymous : true ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::UNAUTHORIZED , $this->statusOf( $response ) ) ;
    }

    public function testARequestWithoutAddressIsUnprocessableAndNamesTheField() :void
    {
        $response = $this->controller( $this->users( $this->alice() ) )->post( $this->request() , new Response() ) ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->statusOf( $response ) ) ;
        $this->assertArrayHasKey( Schema::EMAIL , $this->bodyOf( $response )[ Output::ERRORS ] ?? [] ) ;
    }

    public function testARequestForAnUnknownCallerIsNotFound() :void
    {
        $response = $this->controller( $this->users( null ) )->post( $this->request( [ Schema::EMAIL => 'bob@example.com' ] ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->statusOf( $response ) ) ;
    }

    public function testARefusedRequestAnswersTheStatusOfTheFlow() :void
    {
        $response = $this->controller( $this->users( $this->alice() ) )->post( $this->request( [ Schema::EMAIL => 'not-an-address' ] ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->statusOf( $response ) ) ;
        $this->assertSame( 'The email format is invalid.' , $this->bodyOf( $response )[ Output::DETAILS ] ?? null ) ;
    }

    public function testRequestingTheCurrentAddressAnswersTheSummaryOfTheUser() :void
    {
        $response = $this->controller( $this->users( $this->alice() ) )->post( $this->request( [ Schema::EMAIL => 'alice@example.com' ] ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $this->statusOf( $response ) ) ;
        $this->assertSame
        (
            [
                Schema::EMAIL                       => 'alice@example.com' ,
                User::PENDING_EMAIL                 => null ,
                User::PENDING_EMAIL_SINCE           => null ,
                User::PENDING_EMAIL_CODE_EXPIRES_AT => null ,
            ] ,
            $this->bodyOf( $response )[ Output::RESULT ] ?? null
        ) ;
    }

    public function testAFailingRequestIsLoggedAndAnsweredAsAServerError() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->controller( $this->failingUsers() ) ;
        $controller->setLogger( $logger ) ;

        $response = $controller->post( $this->request( [ Schema::EMAIL => 'bob@example.com' ] ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->statusOf( $response ) ) ;
        $this->assertSame( 'Email change request failed' , $this->bodyOf( $response )[ Output::DETAILS ] ?? null ) ;
        $this->assertSame( 'POST /me/email failed: database unreachable' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    // =========================================================================
    // POST /me/email/confirm
    // =========================================================================

    public function testAConfirmationWithoutBodyIsAnOpaqueRejection() :void
    {
        $request  = new ServerRequestFactory()->createServerRequest( 'POST' , 'https://api.example.com/me/email/confirm' ) ;
        $response = $this->controller( $this->users( $this->alice() ) )->postConfirm( $request , new Response() ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $this->statusOf( $response ) ) ;
        $this->assertSame( ApiReason::INVALID_OR_EXPIRED_CODE , $this->bodyOf( $response )[ Output::REASON ] ?? null ) ;
    }

    /**
     * The route is public : a confirmed change answers the new address alone, never the
     * profile of the user.
     */
    public function testAConfirmedChangeAnswersTheNewAddressAlone() :void
    {
        $pending = $this->alice
        ([
            User::PENDING_EMAIL                 => 'bob@example.com' ,
            User::PENDING_EMAIL_CODE_HASH       => hash( HashAlgorithm::SHA256 , self::CODE ) ,
            User::PENDING_EMAIL_CODE_EXPIRES_AT => gmdate( Iso8601Format::DATE_TIME_ZULU , time() + 3600 ) ,
        ]) ;

        $zitadel = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'verifyEmail' , 'setUsername' ] )
            ->getMock() ;

        $zitadel->expects( $this->once() )->method( 'verifyEmail' )->with( self::IDENTIFIER , self::CODE )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;
        $zitadel->method( 'setUsername' )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;

        $users = $this->users( $pending ) ;
        $users->expects( $this->once() )->method( 'update' )->willReturnCallback( function( array $init ) use ( $pending ) :stdClass
        {
            $pending->{ Schema::EMAIL } = $init[ Arango::DOC ][ Schema::EMAIL ] ?? null ;

            return new stdClass() ;
        }) ;

        $response = $this->controller( $users , $zitadel )->postConfirm
        (
            $this->request( [ 'userId' => self::IDENTIFIER , 'code' => self::CODE ] , anonymous : true ) ,
            new Response()
        ) ;

        $this->assertSame( HttpStatusCode::OK , $this->statusOf( $response ) ) ;
        $this->assertSame( [ Schema::EMAIL => 'bob@example.com' ] , $this->bodyOf( $response )[ Output::RESULT ] ?? null ) ;
    }

    public function testAFailingConfirmationIsLoggedAndAnsweredAsAServerError() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->controller( $this->failingUsers() ) ;
        $controller->setLogger( $logger ) ;

        $response = $controller->postConfirm( $this->request( [ 'userId' => self::IDENTIFIER , 'code' => self::CODE ] , anonymous : true ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->statusOf( $response ) ) ;
        $this->assertSame( 'Email confirmation failed' , $this->bodyOf( $response )[ Output::DETAILS ] ?? null ) ;
        $this->assertSame( 'POST /me/email/confirm failed: database unreachable' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Alice, an active user with no pending change, with the given fields on top.
     *
     * @param array<string,mixed> $fields
     */
    private function alice( array $fields = [] ) :stdClass
    {
        return (object)
        (
            $fields +
            [
                Schema::_KEY        => '42' ,
                Schema::IDENTIFIER  => self::IDENTIFIER ,
                Schema::EMAIL       => 'alice@example.com' ,
                Schema::GIVEN_NAME  => 'Alice' ,
                Schema::FAMILY_NAME => 'Doe' ,
                User::ACTIVATED     => true ,
            ]
        ) ;
    }

    /**
     * The decoded JSON body of a response.
     *
     * @return array<string,mixed>
     */
    private function bodyOf( ?ResponseInterface $response ) :array
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $body ) ;

        return $body ;
    }

    /**
     * Builds the controller with its real initialization keys.
     */
    private function controller( ?Documents $users = null , ?ZitadelClient $zitadel = null ) :MeEmailController
    {
        return new MeEmailController
        (
            ControllerContainer::create() ,
            [
                MeEmailController::USERS_MODEL         => $users ,
                MeEmailController::ZITADEL_CLIENT      => $zitadel ,
                MeEmailController::EMAIL_CHANGE_CONFIG => [ 'expiration' => 24 ] ,
            ]
        ) ;
    }

    /**
     * A users model whose every lookup fails.
     */
    private function failingUsers() :Documents&MockObject
    {
        $users = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' ] )
            ->getMock() ;

        $users->method( 'get' )->willThrowException( new RuntimeException( 'database unreachable' ) ) ;

        return $users ;
    }

    /**
     * A request of the caller zitadel-sub-42, or of an anonymous caller, carrying the given body.
     *
     * @param array<string,mixed> $body
     */
    private function request( array $body = [] , bool $anonymous = false ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()
            ->createServerRequest( 'POST' , 'https://api.example.com/me/email' )
            ->withParsedBody( $body ) ;

        return $anonymous ? $request : $request->withAttribute( RequestAttribute::USER_ID , self::IDENTIFIER ) ;
    }

    private function statusOf( ?ResponseInterface $response ) :int
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        return $response->getStatusCode() ;
    }

    /**
     * A users model answering the given user on every lookup.
     */
    private function users( ?object $user ) :Documents&MockObject
    {
        $users = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' , 'update' ] )
            ->getMock() ;

        $users->method( 'get' )->willReturn( $user ) ;

        return $users ;
    }
}
