<?php

namespace tests\oihana\api\controllers\auth;

use RuntimeException;
use stdClass;

use oihana\api\auth\EmailChangeAlerter;
use oihana\api\controllers\auth\UsersEmailController;
use oihana\api\enums\ApiReason;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;
use oihana\zitadel\ZitadelClient;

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
use xyz\oihana\schema\auth\Role;

/**
 * The admin routes of an email change : the request on a target user
 * (`POST /users/{id}/email`) and its cancellation (`DELETE /users/{id}/email/pending`).
 *
 * The controller reads the target from the URL, applies the level-hierarchy guard — an
 * admin cannot act on a user whose role level is not below their own — and turns the
 * result of the shared flow into a response. The tests check the missing identifier, the
 * missing address, the guard, the answers of the flow and the generic 500 of an
 * unexpected failure. The flow itself is essayed in the test of `EmailChangeTrait`. The
 * values are fictional.
 */
#[CoversClass( UsersEmailController::class )]
#[AllowMockObjectsWithoutExpectations]
final class UsersEmailControllerTest extends TestCase
{
    private const string ACTOR = 'zitadel-sub-admin' ;

    // =========================================================================
    // DELETE /users/{id}/email/pending
    // =========================================================================

    public function testCancellingWithoutATargetIsABadRequest() :void
    {
        $response = $this->controller()->delete( $this->request() , new Response() ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $this->statusOf( $response ) ) ;
    }

    public function testAnAdminCannotCancelTheChangeOfAPeer() :void
    {
        $users = $this->users( $this->bob( 50 , [ User::PENDING_EMAIL => 'bob.new@example.com' ] ) , actorLevel : 50 ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        $response = $this->controller( $users )->delete( $this->request() , new Response() , [ Arango::ID => '7' ] ) ;

        $this->assertSame( HttpStatusCode::FORBIDDEN , $this->statusOf( $response ) ) ;
        $this->assertSame( ApiReason::LEVEL_HIERARCHY_VIOLATION , $this->bodyOf( $response )[ Output::REASON ] ?? null ) ;
    }

    public function testARefusedCancellationAnswersTheReasonOfTheFlow() :void
    {
        $users = $this->users( $this->bob( 10 , [ User::PENDING_EMAIL => 'bob.new@example.com' ] ) , actorLevel : 50 ) ;

        $response = $this->controller( $users )->delete( $this->request() , new Response() , [ Arango::ID => '7' ] ) ;

        $this->assertSame( HttpStatusCode::SERVICE_UNAVAILABLE , $this->statusOf( $response ) ) ;
        $this->assertSame( ApiReason::ZITADEL_NOT_CONFIGURED , $this->bodyOf( $response )[ Output::REASON ] ?? null ) ;
    }

    public function testCancellingWithoutAPendingChangeAnswersTheCurrentStateOfTheTarget() :void
    {
        $users = $this->users( $this->bob( 10 ) , actorLevel : 50 ) ;

        $response = $this->controller( $users )->delete( $this->request() , new Response() , [ Arango::ID => '7' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $this->statusOf( $response ) ) ;
        $this->assertSame( 'bob@example.com' , $this->bodyOf( $response )[ Output::RESULT ][ Schema::EMAIL ] ?? null ) ;
    }

    public function testAFailingCancellationIsLoggedAndAnsweredAsAServerError() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->controller( $this->failingUsers() ) ;
        $controller->setLogger( $logger ) ;

        $response = $controller->delete( $this->request() , new Response() , [ Arango::ID => '7' ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->statusOf( $response ) ) ;
        $this->assertSame( 'Email cancellation failed' , $this->bodyOf( $response )[ Output::DETAILS ] ?? null ) ;
        $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertSame( 'DELETE /users/7/email/pending failed: database unreachable' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    // =========================================================================
    // POST /users/{id}/email
    // =========================================================================

    public function testRequestingWithoutATargetIsABadRequest() :void
    {
        $response = $this->controller()->post( $this->request( [ Schema::EMAIL => 'bob.new@example.com' ] ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $this->statusOf( $response ) ) ;
    }

    public function testARequestWithoutAddressIsUnprocessableAndNamesTheField() :void
    {
        $response = $this->controller( $this->users( $this->bob( 10 ) , actorLevel : 50 ) )->post( $this->request() , new Response() , [ Arango::ID => '7' ] ) ;

        $this->assertSame( HttpStatusCode::UNPROCESSABLE_ENTITY , $this->statusOf( $response ) ) ;
        $this->assertArrayHasKey( Schema::EMAIL , $this->bodyOf( $response )[ Output::ERRORS ] ?? [] ) ;
    }

    public function testAnAdminCannotChangeTheAddressOfAHigherUser() :void
    {
        $users = $this->users( $this->bob( 90 ) , actorLevel : 50 ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        $response = $this->controller( $users )->post( $this->request( [ Schema::EMAIL => 'bob.new@example.com' ] ) , new Response() , [ Arango::ID => '7' ] ) ;

        $this->assertSame( HttpStatusCode::FORBIDDEN , $this->statusOf( $response ) ) ;
        $this->assertSame( ApiReason::LEVEL_HIERARCHY_VIOLATION , $this->bodyOf( $response )[ Output::REASON ] ?? null ) ;
    }

    public function testRequestingTheCurrentAddressOfALowerUserAnswersItsSummary() :void
    {
        $users = $this->users( $this->bob( 10 ) , actorLevel : 50 ) ;

        $response = $this->controller( $users )->post( $this->request( [ Schema::EMAIL => 'bob@example.com' ] ) , new Response() , [ Arango::ID => '7' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $this->statusOf( $response ) ) ;
        $this->assertSame( 'bob@example.com' , $this->bodyOf( $response )[ Output::RESULT ][ Schema::EMAIL ] ?? null ) ;
    }

    public function testAFailingRequestIsLoggedAndAnsweredAsAServerError() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->controller( $this->failingUsers() ) ;
        $controller->setLogger( $logger ) ;

        $response = $controller->post( $this->request( [ Schema::EMAIL => 'bob.new@example.com' ] ) , new Response() , [ Arango::ID => '7' ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->statusOf( $response ) ) ;
        $this->assertSame( 'Email change request failed' , $this->bodyOf( $response )[ Output::DETAILS ] ?? null ) ;
        $this->assertSame( 'POST /users/7/email failed: database unreachable' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    // ---------------------------------------------------------------- the alerts

    public function testARequestedChangeIsToldWithItsEnd() :void
    {
        $bob    = $this->bob( 10 ) ;
        $stored = [] ;
        $users  = $this->usersWithFreeAddress( $bob , $stored ) ;

        $zitadel = $this->createStub( ZitadelClient::class ) ;
        $zitadel->method( 'setEmail' )->willReturn( [ 'success' => true , 'status' => 200 , 'body' => [ 'verificationCode' => 'ABC123' ] ] ) ;

        $told    = [] ;
        $alerter = $this->createMock( EmailChangeAlerter::class ) ;
        $alerter->expects( $this->never() )->method( 'onChanged' ) ;
        $alerter->expects( $this->once() )->method( 'onRequested' )->willReturnCallback( static function( object $account , string $email , string $expiresAt ) use ( &$told ) :void { $told = [ $account , $email , $expiresAt ] ; } ) ;

        $response = $this->controller( $users , [ UsersEmailController::ZITADEL_CLIENT => $zitadel , UsersEmailController::EMAIL_CHANGE_ALERTER => $alerter ] )
                         ->post( $this->request( [ Schema::EMAIL => 'bob@example.net' ] ) , new Response() , [ Arango::ID => '7' ] ) ;

        $this->assertLessThan( HttpStatusCode::BAD_REQUEST , $this->statusOf( $response ) ) ;
        $this->assertSame( [ $bob , 'bob@example.net' , $stored[ User::PENDING_EMAIL_CODE_EXPIRES_AT ] ?? null ] , $told ) ;
    }

    public function testADirectChangeIsToldAsDone() :void
    {
        $bob    = $this->bob( 10 , [ User::ACTIVATED => false ] ) ;
        $stored = [] ;
        $users  = $this->usersWithFreeAddress( $bob , $stored ) ;

        $zitadel = $this->createStub( ZitadelClient::class ) ;
        $zitadel->method( 'setEmail'    )->willReturn( [ 'success' => true , 'status' => 200 , 'body' => null ] ) ;
        $zitadel->method( 'setUsername' )->willReturn( [ 'success' => true , 'status' => 200 , 'body' => null ] ) ;

        $alerter = $this->createMock( EmailChangeAlerter::class ) ;
        $alerter->expects( $this->never() )->method( 'onRequested' ) ;
        $alerter->expects( $this->once() )->method( 'onChanged' )->with( $bob , 'bob@example.net' ) ;

        $response = $this->controller( $users , [ UsersEmailController::ZITADEL_CLIENT => $zitadel , UsersEmailController::EMAIL_CHANGE_ALERTER => $alerter ] )
                         ->post( $this->request( [ Schema::EMAIL => 'bob@example.net' ] ) , new Response() , [ Arango::ID => '7' ] ) ;

        $this->assertLessThan( HttpStatusCode::BAD_REQUEST , $this->statusOf( $response ) ) ;
    }

    public function testARefusedOrUselessChangeIsNotTold() :void
    {
        $zitadel = $this->createStub( ZitadelClient::class ) ;
        $zitadel->method( 'setEmail' )->willReturn( [ 'success' => false , 'status' => 502 , 'body' => null ] ) ;

        foreach( [ 'bob@example.net' , 'bob@example.com' ] as $email )
        {
            $stored  = [] ;
            $alerter = $this->createMock( EmailChangeAlerter::class ) ;
            $alerter->expects( $this->never() )->method( 'onChanged'   ) ;
            $alerter->expects( $this->never() )->method( 'onRequested' ) ;

            $this->controller( $this->usersWithFreeAddress( $this->bob( 10 ) , $stored ) , [ UsersEmailController::ZITADEL_CLIENT => $zitadel , UsersEmailController::EMAIL_CHANGE_ALERTER => $alerter ] )
                 ->post( $this->request( [ Schema::EMAIL => $email ] ) , new Response() , [ Arango::ID => '7' ] ) ;
        }
    }

    /**
     * Bob, the target, holding the given role level, with the given fields on top.
     *
     * @param array<string,mixed> $fields
     */
    private function bob( int $level , array $fields = [] ) :stdClass
    {
        return (object)
        (
            $fields +
            [
                Schema::_KEY       => '7' ,
                Schema::IDENTIFIER => 'zitadel-sub-7' ,
                Schema::EMAIL      => 'bob@example.com' ,
                User::ACTIVATED    => true ,
                User::MAX_LEVEL    => $level ,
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
    private function controller( ?Documents $users = null , array $init = [] ) :UsersEmailController
    {
        return new UsersEmailController
        (
            ControllerContainer::create() ,
            [
                UsersEmailController::USERS_MODEL         => $users ,
                UsersEmailController::EMAIL_CHANGE_CONFIG => [ 'expiration' => 24 ] ,
            ]
            + $init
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
     * A request of the admin, carrying the given body.
     *
     * @param array<string,mixed> $body
     */
    private function request( array $body = [] ) :ServerRequestInterface
    {
        return new ServerRequestFactory()
            ->createServerRequest( 'POST' , 'https://api.example.com/users/7/email' )
            ->withParsedBody( $body )
            ->withAttribute( RequestAttribute::USER_ID , self::ACTOR ) ;
    }

    private function statusOf( ?ResponseInterface $response ) :int
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        return $response->getStatusCode() ;
    }

    /**
     * A users model answering the admin — holding one role of the given level — on its
     * identifier, and the target on every other lookup.
     */
    private function users( object $target , int $actorLevel ) :Documents&MockObject
    {
        $actor = (object)
        [
            Schema::_KEY       => '1' ,
            Schema::IDENTIFIER => self::ACTOR ,
            User::ROLES        => [ (object) [ Role::LEVEL => $actorLevel ] ] ,
        ] ;

        $users = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' , 'update' ] )
            ->getMock() ;

        $users->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :object => ( $init[ Arango::KEY ] ?? null ) === Schema::IDENTIFIER && ( $init[ Arango::VALUE ] ?? null ) === self::ACTOR ? $actor : $target
        ) ;

        return $users ;
    }

    /**
     * The users model of an actor of level 50 : no account holds the new address, and what is written is kept.
     *
     * @param object               $target The account whose address changes.
     * @param array<string, mixed> $stored What was written last.
     */
    private function usersWithFreeAddress( object $target , array &$stored ) :Documents&MockObject
    {
        $actor = (object) [ Schema::_KEY => '1' , Schema::IDENTIFIER => self::ACTOR , User::ROLES => [ (object) [ Role::LEVEL => 50 ] ] ] ;
        $users = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' , 'list' , 'update' ] )->getMock() ;

        $users->method( 'list' )->willReturn( [] ) ;
        $users->method( 'get'  )->willReturnCallback( static fn( array $init ) :?object => match( $init[ Arango::VALUE ] ?? null )
        {
            self::ACTOR => $actor ,
            '7'         => $target ,
            default     => null ,
        }) ;
        $users->method( 'update' )->willReturnCallback( static function( array $init ) use ( &$stored , $target ) :object
        {
            $stored = $init[ Arango::DOC ] ?? [] ;

            return $target ;
        }) ;

        return $users ;
    }
}
