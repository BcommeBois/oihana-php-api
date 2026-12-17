<?php

namespace tests\oihana\api\controllers\auth\traits;

use DI\Container;

use oihana\api\controllers\auth\traits\UsersInvitationTrait;
use oihana\api\controllers\auth\UsersInviteController;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use org\schema\constants\Schema;

use RuntimeException;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response as SlimResponse;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\middlewares\RecordingLogger;

/**
 * A host of {@see UsersInvitationTrait}, opening its private dispatch to the test.
 */
final class UsersInvitationTraitHost
{
    use UsersInvitationTrait ;

    /**
     * The logger the trait warns through.
     */
    public ?LoggerInterface $logger = null ;

    /**
     * Resolves the chained invite controller.
     *
     * @param array<string,mixed> $init The init keys.
     */
    public function initialize( array $init , Container $container ) :static
    {
        return $this->initializeUsersInvite( $init , $container ) ;
    }

    /**
     * Chains the invitation of a fresh user.
     */
    public function invite( ?Request $request , ?Response $response , string $userKey ) :void
    {
        $this->dispatchAutoInvitation( $request , $response , $userKey ) ;
    }

    /**
     * The chained invite controller, once resolved.
     */
    public function inviteController() :?UsersInviteController
    {
        return $this->usersInviteController ;
    }
}

/**
 * The invitation chained after `POST /users`.
 *
 * The creation of the user has already succeeded when the invitation is chained, so nothing
 * the invitation does may break it : a missing invite controller is skipped, an answer outside
 * `2xx` and an exception are only logged. The invite controller is reached through the
 * container, by the id the init array names, and it receives a request whose body is emptied
 * — it reads only a redirect from the body, and the body of the creation is not one.
 *
 * @package tests\oihana\api\controllers\auth\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( UsersInvitationTrait::class )]
final class UsersInvitationTraitTest extends TestCase
{
    private const string INVITE_SERVICE = 'usersInviteControllerService' ;

    private const string USER_KEY = 'alice' ;

    public function testTheInviteControllerIsResolvedFromTheContainer() :void
    {
        $invite = $this->createStub( UsersInviteController::class ) ;

        $host = new UsersInvitationTraitHost()->initialize
        (
            [ UsersInvitationTraitHost::USERS_INVITE_CONTROLLER => self::INVITE_SERVICE ] ,
            ControllerContainer::create( [ self::INVITE_SERVICE => $invite ] )
        ) ;

        $this->assertSame( $invite , $host->inviteController() ) ;
    }

    public function testWithoutAnInviteControllerNothingIsChained() :void
    {
        $logger = new RecordingLogger() ;

        $host = new UsersInvitationTraitHost()->initialize( [] , ControllerContainer::create() ) ;
        $host->logger = $logger ;

        $host->invite( $this->request() , new SlimResponse() , self::USER_KEY ) ;

        $this->assertNull( $host->inviteController() ) ;
        $this->assertSame( [] , $logger->lines ) ;
    }

    /**
     * A sent invitation is silent, and it is asked for the fresh user with an empty body.
     */
    public function testASentInvitationIsSilent() :void
    {
        $invite = $this->inviteController() ;

        $invite->expects( $this->once() )
               ->method( 'post' )
               ->willReturnCallback( function( ?Request $request , ?Response $response , array $args ) :Response
               {
                   $this->assertSame( [] , $request?->getParsedBody() , 'The body of the creation is not forwarded.' ) ;
                   $this->assertSame( [ Arango::ID => self::USER_KEY ] , $args ) ;

                   return new SlimResponse( HttpStatusCode::CREATED ) ;
               }) ;

        $logger = new RecordingLogger() ;

        $this->host( $invite , $logger )->invite( $this->request() , new SlimResponse() , self::USER_KEY ) ;

        $this->assertSame( [] , $logger->lines ) ;
    }

    public function testAnInvitationAnsweredOutsideTheSuccessesIsLogged() :void
    {
        $invite = $this->inviteController() ;
        $invite->expects( $this->once() )->method( 'post' )->willReturn( new SlimResponse( HttpStatusCode::BAD_GATEWAY ) ) ;

        $logger = new RecordingLogger() ;

        $this->host( $invite , $logger )->invite( $this->request() , new SlimResponse() , self::USER_KEY ) ;

        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertSame( 'Auto-invitation failed for user alice (HTTP 502)' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    public function testAnInvitationAnsweredBelowTheSuccessesIsLoggedToo() :void
    {
        $invite = $this->inviteController() ;
        $invite->expects( $this->once() )->method( 'post' )->willReturn( new SlimResponse( HttpStatusCode::CONTINUE ) ) ;

        $logger = new RecordingLogger() ;

        $this->host( $invite , $logger )->invite( $this->request() , new SlimResponse() , self::USER_KEY ) ;

        $this->assertStringContainsString( 'HTTP 100' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    /**
     * Without a response to carry it, the invite controller answers no response : there is
     * no status to read, and nothing to log.
     */
    public function testAnInvitationWithoutAResponseIsNotRead() :void
    {
        $invite = $this->inviteController() ;
        $invite->expects( $this->once() )->method( 'post' )->willReturn( null ) ;

        $logger = new RecordingLogger() ;

        $this->host( $invite , $logger )->invite( null , null , self::USER_KEY ) ;

        $this->assertSame( [] , $logger->lines ) ;
    }

    /**
     * An invitation that throws is logged, and never travels up to the creation.
     */
    public function testAnInvitationThatThrowsIsLoggedAndSwallowed() :void
    {
        $invite = $this->inviteController() ;
        $invite->expects( $this->once() )->method( 'post' )->willThrowException( new RuntimeException( 'mailer down' ) ) ;

        $logger = new RecordingLogger() ;

        $this->host( $invite , $logger )->invite( $this->request() , new SlimResponse() , self::USER_KEY ) ;

        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertSame( 'Auto-invitation threw for user alice: mailer down' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    /**
     * A host whose invite controller is the given one.
     */
    private function host( UsersInviteController $invite , LoggerInterface $logger ) :UsersInvitationTraitHost
    {
        $host = new UsersInvitationTraitHost()->initialize
        (
            [ UsersInvitationTraitHost::USERS_INVITE_CONTROLLER => self::INVITE_SERVICE ] ,
            ControllerContainer::create( [ self::INVITE_SERVICE => $invite ] )
        ) ;

        $host->logger = $logger ;

        return $host ;
    }

    /**
     * An invite controller whose `post()` the test drives.
     *
     * @return UsersInviteController&\PHPUnit\Framework\MockObject\MockObject
     */
    private function inviteController() :UsersInviteController
    {
        return $this->getMockBuilder( UsersInviteController::class )
                    ->disableOriginalConstructor()
                    ->onlyMethods([ 'post' ])
                    ->getMock() ;
    }

    /**
     * The request of the creation, with a body of its own.
     */
    private function request() :Request
    {
        return new ServerRequestFactory()
            ->createServerRequest( 'POST' , 'https://api.example.com/users' )
            ->withParsedBody( [ Schema::GIVEN_NAME => 'Alice' ] ) ;
    }
}
