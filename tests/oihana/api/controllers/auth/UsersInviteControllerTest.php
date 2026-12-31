<?php

namespace tests\oihana\api\controllers\auth;

use ReflectionClass;
use ReflectionException;
use RuntimeException;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Symfony\Component\Mailer\Exception\TransportException;

use oihana\api\controllers\auth\UsersInviteController;
use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\api\enums\Config;
use oihana\api\mail\MailerService;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;
use oihana\middleware\idempotency\InMemoryIdempotencyStore;
use oihana\models\enums\ModelParam;
use oihana\models\interfaces\DocumentsModel;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\Invitation;
use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\constants\InvitationStatus;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\http\RefusalAssertionTrait;
use tests\oihana\api\middlewares\RecordingLogger;

/**
 * The invitation attached to one user : read, sent or resent, and cancelled.
 *
 * Every surface is essayed through a controller built by its real constructor, with the
 * invitations and the users held by mocks that remember what they were asked to write, a
 * Zitadel client that hands over a verification code (or none), and a mailer that sends (or
 * refuses to). The scenarios follow the business rules of the class : an activated user is
 * a conflict, an invitation sent too often is a `429` that says when to come back, a code
 * Zitadel did not give rolls the fresh invitation back, a mail that did not leave keeps the
 * invitation for the next try, and an expired invitation is stamped before the next one is
 * created.
 *
 * The lazy expiry writeback is pinned on its own as well. `markExpired()` used to answer
 * nothing and let its exception travel. Two surfaces call it, and they do not want the same
 * thing from a failed write : `GET` only reads a status, and used to answer `500` when the
 * housekeeping write failed ; `POST` creates the next invitation right after, so an expiry
 * that did not land leaves the old one `pending` beside the new one. Hence the boolean : it
 * never throws, and the caller decides.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( UsersInviteController::class )]
#[AllowMockObjectsWithoutExpectations]
final class UsersInviteControllerTest extends TestCase
{
    use RefusalAssertionTrait ;

    private const string ADMIN_IDENTIFIER = 'zitadel-bob'   ;
    private const string ADMIN_KEY        = 'bob'           ;
    private const string CODE             = 'W0UX8R'        ;
    private const string COMPANY          = 'Example Corp'  ;
    private const string CONFIRM_URL      = 'https://app.example.com/invitations/confirm?token={token}' ;
    private const string EMAIL            = 'alice@example.com' ;
    private const string IDENTIFIER       = 'zitadel-alice' ;
    private const string INVITATION_KEY   = 'invitation-1'  ;
    private const string REDIRECT_URL     = 'https://app.example.com/login?welcome=1' ;
    private const string USER_KEY         = 'alice'         ;

    /**
     * The documents written in the invitations collection, in their order.
     *
     * @var list<array<string,mixed>>
     */
    private array $invitationWrites = [] ;

    /**
     * The invitation documents inserted, in their order.
     *
     * @var list<array<string,mixed>>
     */
    private array $inserted = [] ;

    /**
     * The keys of the invitations deleted, in their order.
     *
     * @var list<mixed>
     */
    private array $deleted = [] ;

    /**
     * The documents written in the users collection, in their order.
     *
     * @var list<array<string,mixed>>
     */
    private array $userWrites = [] ;

    /**
     * The arguments of the last mail sent.
     *
     * @var array<string,mixed>|null
     */
    private ?array $mail = null ;

    // =========================================================================
    // GET
    // =========================================================================

    public function testReadingWithoutAUserIdIsABadRequest() :void
    {
        $response = $this->controller()->get( $this->request() , new Response() , [] ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $this->statusOf( $response ) ) ;
    }

    public function testReadingTheInvitationOfAnUnknownUserIsNotFound() :void
    {
        $controller = $this->controller( users: $this->users( null ) ) ;

        $response = $controller->get( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->statusOf( $response ) ) ;
    }

    public function testAnActivatedUserAnswersActivatedWithItsFirstLogin() :void
    {
        $user = $this->user( activated: true ) ;
        $user->{ User::FIRST_LOGIN_AT } = '2026-01-02T10:00:00Z' ;

        $controller = $this->controller( users: $this->users( $user ) ) ;

        $result = $this->answered( $controller->get( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ) ;

        $this->assertSame( [ 'status' => 'activated' , 'firstLoginAt' => '2026-01-02T10:00:00Z' ] , $result ) ;
    }

    public function testAUserWithoutAPendingInvitationAnswersNone() :void
    {
        $controller = $this->controller( $this->invitations() , $this->users( $this->user() ) ) ;

        $result = $this->answered( $controller->get( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ) ;

        $this->assertSame( [ 'status' => InvitationStatus::NONE ] , $result ) ;
    }

    public function testAPendingInvitationIsReadWithItsRetryHint() :void
    {
        $invitation = $this->invitation( sentCount: 1 ) ;

        $controller = $this->controller( $this->invitations( [ $invitation ] ) , $this->users( $this->user() ) ) ;

        $result = $this->answered( $controller->get( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ) ;

        $this->assertSame( Invitation::ACTION_STATUS_PENDING , $result[ 'status'    ] ) ;
        $this->assertTrue( $result[ 'canRetry' ] ) ;
        $this->assertSame( 1                                 , $result[ 'sentCount' ] ) ;
        $this->assertSame( self::EMAIL                       , $result[ 'email'     ] ) ;
        $this->assertSame( self::INVITATION_KEY              , $result[ '_key'      ] ) ;
        $this->assertSame( [] , $this->invitationWrites , 'Reading a live invitation writes nothing.' ) ;
    }

    public function testAnInvitationSentTooOftenCannotBeRetried() :void
    {
        $invitation = $this->invitation( sentCount: 3 ) ;

        $controller = $this->controller( $this->invitations( [ $invitation ] ) , $this->users( $this->user() ) ) ;

        $result = $this->answered( $controller->get( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ) ;

        $this->assertFalse( $result[ 'canRetry' ] ) ;
    }

    /**
     * Reading an invitation past its end time stamps it, and mirrors the expiry onto the
     * user, so the list of the administrators tells the truth without a separate pass.
     */
    public function testAnInvitationPastItsEndTimeIsExpiredOnTheWayAndMirroredOnTheUser() :void
    {
        $invitation = $this->invitation( endTime: gmdate( 'Y-m-d\\TH:i:s\\Z' , time() - 3600 ) ) ;

        $controller = $this->controller( $this->invitations( [ $invitation ] ) , $this->users( $this->user() ) ) ;

        $result = $this->answered( $controller->get( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ) ;

        $this->assertSame( Invitation::ACTION_STATUS_EXPIRED , $result[ 'status' ] ) ;
        $this->assertFalse( $result[ 'canRetry' ] ) ;

        $this->assertSame( Invitation::ACTION_STATUS_EXPIRED , $this->invitationWrites[ 0 ][ Arango::DOC ][ Schema::ACTION_STATUS ] ?? null ) ;
        $this->assertSame( InvitationStatus::EXPIRED         , $this->userWrites[ 0 ][ Arango::DOC ][ User::INVITATION_STATUS ] ?? null ) ;
    }

    public function testAReadThatFailsIsAServerErrorAndIsLogged() :void
    {
        $users = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;
        $users->method( 'get' )->willThrowException( new RuntimeException( 'database down' ) ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->controller( users: $users ) ;
        $controller->setLogger( $logger ) ;

        $response = $controller->get( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->statusOf( $response ) ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertStringContainsString( 'database down' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    // =========================================================================
    // POST
    // =========================================================================

    public function testSendingWithoutAUserIdIsABadRequest() :void
    {
        $response = $this->controller()->post( $this->request() , new Response() , [ Arango::ID => '' ] ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $this->statusOf( $response ) ) ;
    }

    public function testSendingWithoutAZitadelClientIsUnavailable() :void
    {
        $controller = $this->controller( zitadel: false ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::ZITADEL_NOT_CONFIGURED ) ;
        $this->assertSame( 'Zitadel client is not configured' , $this->detailsOf( $response ) ) ;
    }

    public function testSendingWithoutAMailerIsUnavailable() :void
    {
        $controller = $this->controller( mailer: false ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::MAILER_NOT_CONFIGURED ) ;
        $this->assertSame( 'Mailer is not configured' , $this->detailsOf( $response ) ) ;
    }

    public function testInvitingAnUnknownUserIsNotFound() :void
    {
        $controller = $this->controller( users: $this->users( null ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->statusOf( $response ) ) ;
    }

    public function testInvitingAnActivatedUserIsAConflict() :void
    {
        $controller = $this->controller( users: $this->users( $this->user( activated: true ) ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::CONFLICT , ApiReason::USER_ALREADY_ACTIVATED ) ;
    }

    public function testInvitingAUserWithoutAZitadelIdentifierIsUnprocessable() :void
    {
        $controller = $this->controller( users: $this->users( $this->user( identifier: '' ) ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::UNPROCESSABLE_ENTITY , ApiReason::USER_WITHOUT_ACCOUNT ) ;
        $this->assertSame( 'User has no Zitadel identifier' , $this->detailsOf( $response ) ) ;
    }

    public function testInvitingAUserWithoutAnEmailIsUnprocessable() :void
    {
        $controller = $this->controller( users: $this->users( $this->user( email: null ) ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::UNPROCESSABLE_ENTITY , ApiReason::USER_WITHOUT_EMAIL ) ;
        $this->assertSame( 'User has no email address' , $this->detailsOf( $response ) ) ;
    }

    /**
     * The first invitation : created, given the hash of the code, mailed with a link built on
     * the clear code, marked as sent, mirrored on the user, and answered `201`.
     */
    public function testAFirstInvitationIsCreatedMailedAndMirrored() :void
    {
        $zitadel = $this->createMock( ZitadelClient::class ) ;
        $zitadel->expects( $this->once() )->method( 'requestPasswordResetCode' )->with( self::IDENTIFIER )->willReturn( self::CODE ) ;

        $controller = $this->controller( $this->invitations() , $this->users( $this->user() , $this->admin() ) , $zitadel ) ;

        $request  = $this->request( self::ADMIN_IDENTIFIER , [ Invitation::REDIRECT_URL => 'https://app.example.com/welcome' ] ) ;
        $response = $controller->post( $request , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::CREATED , $this->statusOf( $response ) ) ;

        $result = $this->answered( $response ) ;

        $this->assertSame( self::INVITATION_KEY              , $result[ '_key'      ] ) ;
        $this->assertSame( Invitation::ACTION_STATUS_PENDING , $result[ 'status'    ] ) ;
        $this->assertSame( 1                                 , $result[ 'sentCount' ] ) ;
        $this->assertSame( self::EMAIL                       , $result[ 'email'     ] ) ;

        $doc = $this->inserted[ 0 ] ?? [] ;

        $this->assertSame( self::ADMIN_KEY                     , $doc[ Schema::AGENT         ] ?? null ) ;
        $this->assertSame( self::USER_KEY                      , $doc[ Schema::OBJECT        ] ?? null ) ;
        $this->assertSame( Invitation::ACTION_STATUS_PENDING   , $doc[ Schema::ACTION_STATUS ] ?? null ) ;
        $this->assertSame( 'https://app.example.com/welcome'  , $doc[ Invitation::REDIRECT_URL ] ?? null , 'The redirect of the body wins.' ) ;
        $this->assertSame( 0                                   , $doc[ Invitation::SENT_COUNT ] ?? null ) ;

        $this->assertSame( hash( HashAlgorithm::SHA256 , self::CODE ) , $this->invitationWrites[ 0 ][ Arango::DOC ][ Invitation::TOKEN ] ?? null , 'Only the hash of the code is stored.' ) ;
        $this->assertSame( 1 , $this->invitationWrites[ 1 ][ Arango::DOC ][ Invitation::SENT_COUNT ] ?? null ) ;

        $this->assertSame( self::EMAIL                                , $this->mail[ 'to'       ] ?? null ) ;
        $this->assertSame( UsersInviteController::EMAIL_SUBJECT       , $this->mail[ 'subject'  ] ?? null ) ;
        $this->assertSame( UsersInviteController::EMAIL_TEMPLATE      , $this->mail[ 'template' ] ?? null ) ;
        $this->assertSame( 'Alice Martin'                             , $this->mail[ 'toName'   ] ?? null ) ;

        $variables = $this->mail[ 'variables' ] ?? [] ;

        $this->assertSame( 'https://app.example.com/invitations/confirm?token=' . self::CODE , $variables[ 'confirmUrl' ] ?? null ) ;
        $this->assertSame( 'Bob Smith'          , $variables[ 'inviterName'     ] ?? null ) ;
        $this->assertSame( 48                   , $variables[ 'expirationHours' ] ?? null ) ;
        $this->assertSame( self::COMPANY        , $variables[ 'companyName'     ] ?? null ) ;
        $this->assertSame( 'support@example.com' , $variables[ 'supportEmail'   ] ?? null ) ;
        $this->assertSame( 'https://cdn.example.com/logo.png' , $variables[ 'logoUrl' ] ?? null ) ;

        $this->assertSame( InvitationStatus::PENDING , $this->userWrites[ 0 ][ Arango::DOC ][ User::INVITATION_STATUS ] ?? null ) ;
    }

    /**
     * Without a redirect in the body, the one of the configuration is stored ; without an
     * authenticated caller, the invitation has no agent and the mail is signed by the
     * company.
     */
    public function testAnAnonymousInvitationFallsBackOnTheConfiguration() :void
    {
        $controller = $this->controller( $this->invitations() , $this->users( $this->user() ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::CREATED , $this->statusOf( $response ) ) ;

        $this->assertArrayHasKey( Schema::AGENT , $this->inserted[ 0 ] ) ;
        $this->assertNull( $this->inserted[ 0 ][ Schema::AGENT ] ) ;
        $this->assertSame( self::REDIRECT_URL , $this->inserted[ 0 ][ Invitation::REDIRECT_URL ] ?? null ) ;
        $this->assertSame( self::COMPANY      , $this->mail[ 'variables' ][ 'inviterName' ] ?? null ) ;
    }

    /**
     * An administrator stored without a name signs as the company, and a company without a
     * name signs as the team.
     */
    public function testAnInviterWithoutANameSignsAsTheTeamWhenNoCompanyIsConfigured() :void
    {
        $admin = $this->admin( givenName: '' , familyName: '' ) ;

        $controller = $this->controller
        (
            $this->invitations() ,
            $this->users( $this->user( givenName: null , familyName: null ) , $admin ) ,
            init :
            [
                UsersInviteController::INVITATION_CONFIG => [ Config::CONFIRM_URL => self::CONFIRM_URL ] ,
                UsersInviteController::EMAIL_CONFIG      => [] ,
            ]
        ) ;

        $response = $controller->post( $this->request( self::ADMIN_IDENTIFIER ) , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::CREATED , $this->statusOf( $response ) ) ;
        $this->assertSame( 'L\'équipe' , $this->mail[ 'variables' ][ 'inviterName' ] ?? null ) ;
        $this->assertIsArray( $this->mail ) ;
        $this->assertNull( $this->mail[ 'toName' ] , 'A user without a name is mailed without one.' ) ;
        $this->assertArrayHasKey( Invitation::REDIRECT_URL , $this->inserted[ 0 ] ) ;
        $this->assertNull( $this->inserted[ 0 ][ Invitation::REDIRECT_URL ] , 'Without a redirect in the body nor in the configuration, none is stored.' ) ;
    }

    /**
     * An invitation still pending is sent again with the same row : `200`, not `201`. The
     * model answering nothing to its writes keeps the row it had.
     */
    public function testAPendingInvitationIsResentInPlace() :void
    {
        $invitation = $this->invitation( sentCount: 1 ) ;

        $controller = $this->controller( $this->invitations( [ $invitation ] , writesAnswer: false ) , $this->users( $this->user() ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::OK , $this->statusOf( $response ) ) ;
        $this->assertSame( [] , $this->inserted , 'A resend creates no invitation.' ) ;
        $this->assertSame( 2  , $this->invitationWrites[ 1 ][ Arango::DOC ][ Invitation::SENT_COUNT ] ?? null ) ;
        $this->assertSame( 1  , $this->answered( $response )[ 'sentCount' ] , 'Without an answer of the model, the row read is what is shown.' ) ;
    }

    /**
     * Past the limit of resends, the answer is a `429` whose `Retry-After` points at the end
     * of the invitation.
     */
    public function testAnInvitationSentTooOftenIsTooManyRequestsUntilItsEnd() :void
    {
        $invitation = $this->invitation( sentCount: 3 , endTime: gmdate( 'Y-m-d\\TH:i:s\\Z' , time() + 3600 ) ) ;

        $controller = $this->controller( $this->invitations( [ $invitation ] ) , $this->users( $this->user() ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::TOO_MANY_REQUESTS , ApiReason::INVITATION_LIMIT_REACHED , [ ApiRefusalField::LIMIT => 3 ] ) ;
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        $retryAfter = (int) $response->getHeaderLine( HttpHeader::RETRY_AFTER ) ;

        $this->assertGreaterThan( 3500 , $retryAfter ) ;
        $this->assertLessThanOrEqual( 3600 , $retryAfter ) ;
        $this->assertNull( $this->mail , 'Nothing is mailed past the limit.' ) ;
    }

    public function testAnInvitationSentTooOftenWithoutAnEndHasNoRetryAfter() :void
    {
        $invitation = $this->invitation( sentCount: 3 , endTime: null ) ;

        $controller = $this->controller( $this->invitations( [ $invitation ] ) , $this->users( $this->user() ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::TOO_MANY_REQUESTS , ApiReason::INVITATION_LIMIT_REACHED , [ ApiRefusalField::LIMIT => 3 ] ) ;
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::RETRY_AFTER ) ) ;
    }

    /**
     * An expired invitation is stamped first, then a new one is created beside it.
     */
    public function testAnExpiredInvitationIsStampedBeforeTheNextOneIsCreated() :void
    {
        $expired = $this->invitation( key: 'invitation-0' , endTime: gmdate( 'Y-m-d\\TH:i:s\\Z' , time() - 3600 ) ) ;

        $controller = $this->controller( $this->invitations( [ $expired ] ) , $this->users( $this->user() ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::CREATED , $this->statusOf( $response ) ) ;
        $this->assertSame( 'invitation-0' , $this->invitationWrites[ 0 ][ Arango::VALUE ] ?? null ) ;
        $this->assertSame( Invitation::ACTION_STATUS_EXPIRED , $this->invitationWrites[ 0 ][ Arango::DOC ][ Schema::ACTION_STATUS ] ?? null ) ;
        $this->assertCount( 1 , $this->inserted ) ;
    }

    /**
     * Two administrators invite Alice at the same moment : the second request comes while
     * Zitadel answers the first. It is refused, and the only code asked is the one mailed.
     */
    public function testASecondInvitationAtTheSameMomentIsRefused() :void
    {
        $store   = new InMemoryIdempotencyStore() ;
        $asked   = 0 ;
        $second  = null ;
        $zitadel = $this->createStub( ZitadelClient::class ) ;
        $build   = fn() :UsersInviteController => $this->controller( $this->invitations() , $this->users( $this->user() ) , $zitadel , init: [ UsersInviteController::ACCOUNT_RESERVATIONS => $store ] ) ;

        $zitadel->method( 'requestPasswordResetCode' )->willReturnCallback( function() use ( &$asked , &$second , $build ) :string
        {
            $asked++ ;
            $second ??= $build()->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

            return self::CODE ;
        }) ;

        $first = $build()->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::CREATED , $this->statusOf( $first ) ) ;
        $this->assertRefusal( $second , HttpStatusCode::CONFLICT , ApiReason::ACCOUNT_BUSY ) ;
        $this->assertSame( 1 , $asked , 'Zitadel gave one code.' ) ;
        $this->assertCount( 1 , $this->inserted , 'One invitation is stored.' ) ;
        $this->assertNull( $store->find( UsersInviteController::RESERVATION_PREFIX . self::USER_KEY ) , 'The account is free again.' ) ;
    }

    /**
     * A second administrator invites Alice some seconds later : her link must keep working.
     */
    public function testAnInvitationJustSentIsNotSentAgain() :void
    {
        $zitadel = $this->createMock( ZitadelClient::class ) ;
        $zitadel->expects( $this->never() )->method( 'requestPasswordResetCode' ) ;

        $controller = $this->controller( $this->invitations( [ $this->sent( 10 ) ] ) , $this->users( $this->user() ) , $zitadel ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::CONFLICT , ApiReason::INVITATION_JUST_SENT ) ;
        $this->assertSame( [] , $this->invitationWrites ) ;
        $this->assertNull( $this->mail ) ;
    }

    public function testAnInvitationIsSentAgainAfterAMinute() :void
    {
        $controller = $this->controller( $this->invitations( [ $this->sent( UsersInviteController::RESEND_DELAY ) ] ) , $this->users( $this->user() ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::OK , $this->statusOf( $response ) ) ;
        $this->assertSame( self::EMAIL , $this->mail[ 'to' ] ?? null ) ;
    }

    /**
     * The mail did not leave : nothing was sent, so the next try does not wait.
     */
    public function testAnInvitationWhoseMailDidNotLeaveIsSentAgainAtOnce() :void
    {
        $controller = $this->controller( $this->invitations( [ $this->invitation() ] ) , $this->users( $this->user() ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::OK , $this->statusOf( $response ) ) ;
    }

    /**
     * The expiry is a precondition : when it does not land, no second invitation is created.
     */
    public function testAnExpiryThatDoesNotLandStopsTheResend() :void
    {
        $expired = $this->invitation( endTime: gmdate( 'Y-m-d\\TH:i:s\\Z' , time() - 3600 ) ) ;

        $controller = $this->controller( $this->invitations( [ $expired ] , writesFail: true ) , $this->users( $this->user() ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->statusOf( $response ) ) ;
        $this->assertSame( 'Failed to expire the previous invitation' , $this->detailsOf( $response ) ) ;
        $this->assertSame( [] , $this->inserted ) ;
    }

    /**
     * Zitadel giving no code rolls the fresh invitation back : no row is left without a code.
     */
    public function testAFreshInvitationIsRolledBackWhenZitadelGivesNoCode() :void
    {
        $controller = $this->controller( $this->invitations() , $this->users( $this->user() ) , $this->zitadel( null ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_REFUSED ) ;
        $this->assertSame( [ self::INVITATION_KEY ] , $this->deleted ) ;
        $this->assertNull( $this->mail ) ;
    }

    /**
     * An invitation the collection did not store stops the workflow before Zitadel : no code
     * is asked for, no mail leaves, and the error says what failed.
     */
    public function testAnInvitationThatCannotBeStoredIsAServerErrorAndIsLogged() :void
    {
        $zitadel = $this->createMock( ZitadelClient::class ) ;
        $zitadel->expects( $this->never() )->method( 'requestPasswordResetCode' ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->controller( $this->invitations( insertStores: false ) , $this->users( $this->user() ) , $zitadel ) ;
        $controller->setLogger( $logger ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->statusOf( $response ) ) ;
        $this->assertSame( 'Failed to create the invitation' , $this->detailsOf( $response ) ) ;
        $this->assertNull( $this->mail ) ;
        $this->assertSame( [] , $this->userWrites ) ;
        $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertStringContainsString( 'could not be stored' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    /**
     * A rollback that fails is only logged : the answer stays the `502` of Zitadel.
     */
    public function testARollbackThatFailsIsLogged() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->controller( $this->invitations( deleteFails: true ) , $this->users( $this->user() ) , $this->zitadel( null ) ) ;
        $controller->setLogger( $logger ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::BAD_GATEWAY , $this->statusOf( $response ) ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertStringContainsString( 'rollback' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    /**
     * An invitation that already existed is never deleted when Zitadel gives no code.
     */
    public function testAnExistingInvitationIsKeptWhenZitadelGivesNoCode() :void
    {
        $controller = $this->controller( $this->invitations( [ $this->invitation() ] ) , $this->users( $this->user() ) , $this->zitadel( null ) ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::BAD_GATEWAY , $this->statusOf( $response ) ) ;
        $this->assertSame( [] , $this->deleted ) ;
    }

    /**
     * A mail that does not leave is a `502` ; the code is stored, the invitation is not
     * counted as sent, so the next try reuses the invitation with a fresh code.
     */
    public function testAMailThatDoesNotLeaveKeepsTheInvitationForTheNextTry() :void
    {
        $mailer = $this->createMock( MailerService::class ) ;
        $mailer->method( 'sendTemplate' )->willThrowException( new TransportException( 'smtp refused' ) ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->controller( $this->invitations() , $this->users( $this->user() ) , mailer: $mailer ) ;
        $controller->setLogger( $logger ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertRefusal( $response , HttpStatusCode::BAD_GATEWAY , ApiReason::EMAIL_NOT_SENT ) ;
        $this->assertSame( 'Email dispatch failed, invitation saved for retry.' , $this->detailsOf( $response ) ) ;
        $this->assertCount( 1 , $this->invitationWrites , 'Only the token is written : the invitation is not marked as sent.' ) ;
        $this->assertSame( [] , $this->userWrites ) ;
        $this->assertStringContainsString( 'smtp refused' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    /**
     * An environment without a confirm URL fails loud instead of mailing a broken link.
     */
    public function testAMissingConfirmUrlFailsTheWorkflowLoud() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->controller( $this->invitations() , $this->users( $this->user() ) , init : [ UsersInviteController::INVITATION_CONFIG => [] ] ) ;
        $controller->setLogger( $logger ) ;

        $response = $controller->post( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->statusOf( $response ) ) ;
        $this->assertNull( $this->mail ) ;
        $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertStringContainsString( 'confirmUrl' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    // =========================================================================
    // DELETE
    // =========================================================================

    public function testCancellingWithoutAUserIdIsABadRequest() :void
    {
        $response = $this->controller()->delete( $this->request() , new Response() , [] ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $this->statusOf( $response ) ) ;
    }

    public function testCancellingWithoutAPendingInvitationIsNotFound() :void
    {
        $controller = $this->controller( $this->invitations() , $this->users( $this->user() ) ) ;

        $response = $controller->delete( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->statusOf( $response ) ) ;
    }

    public function testAPendingInvitationIsCancelledSilentlyAndMirrored() :void
    {
        $controller = $this->controller( $this->invitations( [ $this->invitation() ] ) , $this->users( $this->user() ) ) ;

        $response = $controller->delete( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( [ 'cancelled' => self::INVITATION_KEY ] , $this->answered( $response ) ) ;
        $this->assertSame( Invitation::ACTION_STATUS_CANCELLED , $this->invitationWrites[ 0 ][ Arango::DOC ][ Schema::ACTION_STATUS ] ?? null ) ;
        $this->assertSame( InvitationStatus::CANCELLED         , $this->userWrites[ 0 ][ Arango::DOC ][ User::INVITATION_STATUS ] ?? null ) ;
        $this->assertNull( $this->mail , 'A cancellation sends nothing.' ) ;
    }

    public function testACancellationThatFailsIsAServerErrorAndIsLogged() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->controller( $this->invitations( [ $this->invitation() ] , writesFail: true ) , $this->users( $this->user() ) ) ;
        $controller->setLogger( $logger ) ;

        $response = $controller->delete( $this->request() , new Response() , [ Arango::ID => self::USER_KEY ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->statusOf( $response ) ) ;
        $this->assertStringContainsString( 'write refused' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    // =========================================================================
    // The lazy expiry writeback
    // =========================================================================

    /**
     * A write that lands answers true.
     *
     * @throws ReflectionException
     */
    public function testAnExpiryThatLandsAnswersTrue() :void
    {
        $this->assertTrue( $this->markExpired( $this->model() ) ) ;
    }

    /**
     * A write that throws answers false instead of travelling.
     *
     * @throws ReflectionException
     */
    public function testAFailedExpiryAnswersFalseAndIsLogged() :void
    {
        $logger = $this->logger() ;

        $this->assertFalse( $this->markExpired( $this->model( fails: true ) , $logger ) ) ;

        $this->assertCount( 1 , $logger->lines , 'A failed expiry must leave a warning behind.' ) ;
        $this->assertStringContainsString( 'warning' , $logger->lines[ 0 ] ) ;
        $this->assertStringContainsString( 'expired' , $logger->lines[ 0 ] ) ;
    }

    /**
     * No model, nothing written, and still no exception.
     *
     * @throws ReflectionException
     */
    public function testAMissingModelAnswersFalse() :void
    {
        $this->assertFalse( $this->markExpired( null ) ) ;
    }

    /**
     * The resend reads the answer : it is a precondition, not housekeeping.
     */
    public function testTheResendRefusesWhenTheExpiryDidNotLand() :void
    {
        $source = (string) file_get_contents
        (
            ( new ReflectionClass( UsersInviteController::class ) )->getFileName() ?: ''
        ) ;

        $this->assertStringContainsString
        (
            'if( !$this->markExpired(' ,
            $source ,
            'The resend ignores the answer of markExpired() : a failed expiry would leave two invitations pending.' ,
        ) ;
    }

    /**
     * 🚨 Whether an invitation has run out, and nothing covered it here.
     *
     * The same nine lines live in three places — this controller, the validation trait and
     * the password-reset surface — and only the two others were pinned. The comparison is
     * the whole method : a row without an end time has **not** run out, which is what lets
     * an invitation created without a deadline stay usable.
     *
     * @throws ReflectionException
     */
    public function testAnInvitationIsExpiredOnlyOnceItsEndTimeHasPassed() :void
    {
        $this->assertTrue
        (
            $this->isExpired( gmdate( 'Y-m-d\\TH:i:s\\Z' , time() - 3600 ) ) ,
            'An end time one hour in the past has run out.'
        ) ;

        $this->assertFalse
        (
            $this->isExpired( gmdate( 'Y-m-d\\TH:i:s\\Z' , time() + 3600 ) ) ,
            'An end time one hour ahead has not.'
        ) ;
    }

    /**
     * An invitation without a deadline never runs out.
     *
     * @throws ReflectionException
     */
    public function testAnInvitationWithoutAnEndTimeIsNotExpired() :void
    {
        $this->assertFalse( $this->isExpired( null ) ) ;
        $this->assertFalse( $this->isExpired( ''   ) ) ;
    }

    /**
     * A date the parser cannot read is not treated as run out : refusing a usable
     * invitation over a malformed stamp would lock the person out for nothing.
     *
     * @throws ReflectionException
     */
    public function testAnUnreadableEndTimeIsNotTreatedAsExpired() :void
    {
        $this->assertFalse( $this->isExpired( 'not a date' ) ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * An administrator, found by its Zitadel identifier.
     */
    private function admin( ?string $givenName = 'Bob' , ?string $familyName = 'Smith' ) :object
    {
        return (object)
        [
            Schema::_KEY        => self::ADMIN_KEY ,
            Schema::IDENTIFIER  => self::ADMIN_IDENTIFIER ,
            Schema::GIVEN_NAME  => $givenName ,
            Schema::FAMILY_NAME => $familyName ,
        ] ;
    }

    /**
     * The `result` of a successful answer.
     *
     * @return array<string,mixed>
     */
    private function answered( mixed $response ) :array
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertIsArray( $body[ Output::RESULT ] ?? null ) ;

        return $body[ Output::RESULT ] ;
    }

    /**
     * The controller, built by its real constructor.
     *
     * `false` for the Zitadel client or the mailer leaves it out ; `null` puts a stub that
     * hands over a code, or a mailer that records what it sends.
     *
     * @param array<string,mixed> $init The init keys put over the default ones.
     */
    private function controller
    (
        ?Documents                $invitations = null ,
        ?Documents                $users       = null ,
        ZitadelClient|false|null  $zitadel     = null ,
        MailerService|false|null  $mailer      = null ,
        array                     $init        = []
    )
    :UsersInviteController
    {
        return new UsersInviteController
        (
            ControllerContainer::create() ,
            $init +
            [
                ModelParam::MODEL                        => $invitations ,
                UsersInviteController::USERS_MODEL       => $users ,
                UsersInviteController::ZITADEL_CLIENT    => $zitadel === false ? null : ( $zitadel ?? $this->zitadel( self::CODE ) ) ,
                UsersInviteController::MAILER            => $mailer  === false ? null : ( $mailer  ?? $this->mailer() ) ,
                UsersInviteController::INVITATION_CONFIG =>
                [
                    Config::EXPIRATION   => 48 ,
                    Config::MAX_RESEND   => 3 ,
                    Config::REDIRECT_URL => self::REDIRECT_URL ,
                    Config::CONFIRM_URL  => self::CONFIRM_URL ,
                ] ,
                UsersInviteController::EMAIL_CONFIG =>
                [
                    Config::LOGO_URL      => 'https://cdn.example.com/logo.png' ,
                    Config::COMPANY_NAME  => self::COMPANY ,
                    Config::SUPPORT_EMAIL => 'support@example.com' ,
                ] ,
            ]
        ) ;
    }

    /**
     * The `details` of a failed answer.
     */
    private function detailsOf( mixed $response ) :?string
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $body ) ? ( $body[ Output::DETAILS ] ?? null ) : null ;
    }

    /**
     * A pending invitation of Alice.
     */
    private function invitation
    (
        string  $key       = self::INVITATION_KEY ,
        int     $sentCount = 0 ,
        ?string $endTime   = '2099-01-01T00:00:00Z'
    )
    :object
    {
        return (object)
        [
            Schema::_KEY             => $key ,
            Schema::OBJECT           => self::USER_KEY ,
            Schema::ACTION_STATUS    => Invitation::ACTION_STATUS_PENDING ,
            Schema::START_TIME       => '2026-12-01T00:00:00Z' ,
            Schema::END_TIME         => $endTime ,
            Schema::EMAIL            => self::EMAIL ,
            Invitation::SENT_AT      => null ,
            Invitation::SENT_COUNT   => $sentCount ,
        ] ;
    }

    /**
     * The invitations collection : lists the given pending rows, inserts a fresh one, and
     * records every write.
     *
     * @param list<object> $pending      The rows the pending lookup answers.
     * @param bool         $writesFail   Whether every update throws.
     * @param bool         $writesAnswer Whether an update answers the written row, or nothing.
     * @param bool         $deleteFails  Whether the delete throws.
     * @param bool         $insertStores Whether the insert answers the stored row, or nothing.
     */
    private function invitations
    (
        array $pending      = [] ,
        bool  $writesFail   = false ,
        bool  $writesAnswer = true ,
        bool  $deleteFails  = false ,
        bool  $insertStores = true
    )
    :Documents
    {
        $model = $this->getMockBuilder( Documents::class )
                      ->disableOriginalConstructor()
                      ->onlyMethods([ 'list' , 'insert' , 'update' , 'delete' ])
                      ->getMock() ;

        $model->method( 'list' )->willReturn( $pending ) ;

        $model->method( 'insert' )->willReturnCallback( function( array $init ) use ( $insertStores ) :?object
        {
            $this->inserted[] = $init[ Arango::DOC ] ;

            return $insertStores ? (object) ( [ Schema::_KEY => self::INVITATION_KEY ] + $init[ Arango::DOC ] ) : null ;
        }) ;

        $model->method( 'update' )->willReturnCallback( function( array $init ) use ( $writesFail , $writesAnswer ) :?object
        {
            if( $writesFail )
            {
                throw new RuntimeException( 'write refused' ) ;
            }

            $this->invitationWrites[] = $init ;

            return $writesAnswer ? (object) ( [ Schema::_KEY => $init[ Arango::VALUE ] ] + $init[ Arango::DOC ] ) : null ;
        }) ;

        $model->method( 'delete' )->willReturnCallback( function( array $init ) use ( $deleteFails ) :?object
        {
            if( $deleteFails )
            {
                throw new RuntimeException( 'delete refused' ) ;
            }

            $this->deleted[] = $init[ Arango::VALUE ] ;

            return null ;
        }) ;

        return $model ;
    }

    /**
     * A mailer that records what it is asked to send.
     */
    private function mailer() :MailerService
    {
        $mailer = $this->createMock( MailerService::class ) ;

        $mailer->method( 'sendTemplate' )->willReturnCallback
        (
            function( string $to , string $subject , string $template , array $variables = [] , ?string $toName = null ) :void
            {
                $this->mail = compact( 'to' , 'subject' , 'template' , 'variables' , 'toName' ) ;
            }
        ) ;

        return $mailer ;
    }

    /**
     * A request, made by the given administrator when one is named.
     *
     * @param array<string,mixed>|null $body The parsed body.
     */
    private function request( ?string $userId = null , ?array $body = null ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , 'https://api.example.com/users/' . self::USER_KEY . '/invite' ) ;

        if( $userId !== null )
        {
            $request = $request->withAttribute( RequestAttribute::USER_ID , $userId ) ;
        }

        return $request->withParsedBody( $body ) ;
    }

    /**
     * A pending invitation that left the given seconds ago.
     */
    private function sent( int $seconds ) :object
    {
        $invitation = $this->invitation( sentCount: 1 ) ;

        $invitation->{ Invitation::SENT_AT } = gmdate( 'Y-m-d\\TH:i:s\\Z' , time() - $seconds ) ;

        return $invitation ;
    }

    /**
     * The HTTP status of an answer.
     */
    private function statusOf( mixed $response ) :int
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        return $response->getStatusCode() ;
    }

    /**
     * Alice, the user invited.
     */
    private function user
    (
        bool    $activated  = false ,
        ?string $identifier = self::IDENTIFIER ,
        ?string $email      = self::EMAIL ,
        ?string $givenName  = 'Alice' ,
        ?string $familyName = 'Martin'
    )
    :object
    {
        return (object)
        [
            Schema::_KEY        => self::USER_KEY ,
            User::ACTIVATED     => $activated ,
            Schema::IDENTIFIER  => $identifier ,
            Schema::EMAIL       => $email ,
            Schema::GIVEN_NAME  => $givenName ,
            Schema::FAMILY_NAME => $familyName ,
        ] ;
    }

    /**
     * The users collection : the user is found by its key, the administrator by its Zitadel
     * identifier, and every write is recorded.
     */
    private function users( ?object $user , ?object $admin = null ) :Documents
    {
        $model = $this->getMockBuilder( Documents::class )
                      ->disableOriginalConstructor()
                      ->onlyMethods([ 'get' , 'update' ])
                      ->getMock() ;

        $model->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => ( $init[ Arango::KEY ] ?? null ) === Schema::IDENTIFIER ? $admin : $user
        ) ;

        $model->method( 'update' )->willReturnCallback( function( array $init ) :object
        {
            $this->userWrites[] = $init ;

            return (object) $init[ Arango::DOC ] ;
        }) ;

        return $model ;
    }

    /**
     * A Zitadel client that hands over the given code, or none.
     */
    private function zitadel( ?string $code ) :ZitadelClient
    {
        $zitadel = $this->createStub( ZitadelClient::class ) ;
        $zitadel->method( 'requestPasswordResetCode' )->willReturn( $code ) ;

        return $zitadel ;
    }

    /**
     * Calls the expiry test on a controller built without its constructor.
     *
     * @throws ReflectionException
     */
    private function isExpired( ?string $endTime ) :bool
    {
        $class      = new ReflectionClass( UsersInviteController::class ) ;
        $controller = $class->newInstanceWithoutConstructor() ;

        return (bool) $class->getMethod( 'isExpired' )->invoke( $controller , (object) [ Schema::END_TIME => $endTime ] ) ;
    }

    /**
     * A logger that only remembers what it was told.
     */
    private function logger() :AbstractLogger
    {
        return new class extends AbstractLogger
        {
            /**
             * The lines received.
             *
             * @var array<int,string>
             */
            public array $lines = [] ;

            /**
             * Keeps the level and the message of a line.
             *
             * @param mixed               $level
             * @param string|\Stringable  $message
             * @param array<string,mixed> $context
             */
            public function log( $level , string|\Stringable $message , array $context = [] ) :void
            {
                $this->lines[] = $level . ' ' . $message ;
            }
        } ;
    }

    /**
     * Calls the writeback on a controller built without its constructor.
     *
     * @throws ReflectionException
     */
    private function markExpired( ?DocumentsModel $model , ?AbstractLogger $logger = null ) :bool
    {
        $class      = new ReflectionClass( UsersInviteController::class ) ;
        $controller = $class->newInstanceWithoutConstructor() ;

        $class->getProperty( 'model'  )->setValue( $controller , $model  ) ;
        $class->getProperty( 'logger' )->setValue( $controller , $logger ) ;

        return (bool) $class->getMethod( 'markExpired' )->invoke( $controller , 'fictional-key' ) ;
    }

    /**
     * A model that writes, or that refuses to.
     */
    private function model( bool $fails = false ) :DocumentsModel
    {
        $model = $this->createMock( DocumentsModel::class ) ;

        $update = $model->method( 'update' ) ;

        if ( $fails )
        {
            $update->willThrowException( new RuntimeException( 'write refused' ) ) ;
        }
        else
        {
            $update->willReturn( (object) [ Schema::_KEY => 'fictional-key' ] ) ;
        }

        return $model ;
    }
}
