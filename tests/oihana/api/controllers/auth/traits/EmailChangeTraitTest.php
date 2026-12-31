<?php

namespace tests\oihana\api\controllers\auth\traits;

use RuntimeException;
use stdClass;
use Throwable;

use DI\Container;

use oihana\api\controllers\auth\traits\EmailChangeTrait;
use oihana\api\enums\ApiReason;
use oihana\api\enums\Config;
use oihana\api\enums\EmailChangeResult;
use oihana\api\mail\MailerService;
use oihana\arango\auth\traits\models\UsersModelTrait;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\controllers\enums\Skin;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\middleware\idempotency\InMemoryIdempotencyStore;
use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\schema\constants\Zitadel;
use oihana\zitadel\ZitadelClient;

use org\iso\Iso8601Format;
use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use Slim\Psr7\Response;

use Symfony\Component\Mailer\Exception\TransportException;

use tests\oihana\api\middlewares\RecordingLogger;

use xyz\oihana\schema\auth\User;

/**
 * Bare consumer of EmailChangeTrait used by the test class.
 *
 * It is built with the real initialization keys, exposes the protected flows and the
 * private helpers the flows cannot reach as public hooks, and keeps every call of
 * `fail()` so the conversion of an error shape can be read back.
 */
class EmailChangeFixture
{
    /**
     * Creates the consumer from its initialization keys.
     *
     * @param array<string,mixed> $init      The initialization keys.
     * @param Container|null      $container The container resolving the service ids.
     */
    public function __construct( array $init = [] , ?Container $container = null )
    {
        $this->initializeUsersModel ( $init , $container ) ;
        $this->initializeEmailChange( $init , $container ) ;
    }

    use EmailChangeTrait ,
        UsersModelTrait  ;

    /**
     * The calls of fail(), in their order.
     *
     * @var list<array{code: int, details: string, options: array<string,mixed>}>
     */
    public array $failures = [] ;

    public ?LoggerInterface $logger = null ;

    /**
     * Requests a change of email.
     *
     * @return array<string,mixed>
     */
    public function apply( string $userKey , string $newEmail ) :array
    {
        return $this->applyEmailChange( $userKey , $newEmail ) ;
    }

    /**
     * Cancels a pending change.
     *
     * @return array<string,mixed>
     */
    public function cancel( string $userKey ) :array
    {
        return $this->cancelEmailChange( $userKey ) ;
    }

    /**
     * Soft-cancels the pending invitations of a user.
     */
    public function cancelInvitationsOf( string $userKey ) :void
    {
        $this->cancelPendingInvitationForUser( $userKey ) ;
    }

    /**
     * Confirms a pending change.
     *
     * @return array<string,mixed>
     */
    public function confirm( string $userId , string $code ) :array
    {
        return $this->confirmEmailChange( $userId , $code ) ;
    }

    /**
     * Keeps the call and answers a response of the given code.
     *
     * @param array<string,mixed> $options
     */
    public function fail( ?ServerRequestInterface $request , ?ResponseInterface $response , int $code , string $details , array $options = [] ) :?ResponseInterface
    {
        $this->failures[] = [ 'code' => $code , 'details' => $details , 'options' => $options ] ;

        return new Response( $code ) ;
    }

    /**
     * Converts an error shape into a response.
     *
     * @param array<string,mixed> $error
     */
    public function failWith( array $error ) :?ResponseInterface
    {
        return $this->emailChangeFail( null , new Response() , $error ) ;
    }

    /**
     * Renders a timestamp for a mail body.
     */
    public function formatDate( string $iso8601 ) :string
    {
        return $this->formatDateForMail( $iso8601 ) ;
    }

    /**
     * Tells whether an address is claimed by another user.
     */
    public function isUsed( string $email , string $exceptUserKey ) :bool
    {
        return $this->isEmailAlreadyUsed( $email , $exceptUserKey ) ;
    }

    /**
     * The settings read at initialization.
     *
     * @return array<string,mixed>
     */
    public function settings() :array
    {
        return
        [
            Config::LOGO_URL      => $this->changeEmailLogoUrl ,
            Config::COMPANY_NAME  => $this->changeEmailCompanyName ,
            Config::SUPPORT_EMAIL => $this->changeEmailSupportEmail ,
            'verifyUrl'           => $this->changeEmailVerifyUrl ,
            'expiration'          => $this->changeEmailExpirationHours ,
            'mailer'              => $this->mailer ,
            'zitadelClient'       => $this->zitadelClient ,
            'invitationsModel'    => $this->invitationsModel ,
            'usersModel'          => $this->usersModel ,
        ] ;
    }

    /**
     * Summarises a user for a response body.
     *
     * @return array<string,mixed>
     */
    public function summarise( ?object $user ) :array
    {
        return $this->summariseUserForResponse( $user ) ;
    }
}

/**
 * The three phases of an email change — request, confirmation and cancellation — run on
 * a bare consumer of the trait, every dependency stubbed.
 *
 * The request is checked on both lifecycles : an active user receives a code through the
 * identity provider and two mails, an inactive one is changed at once without any mail.
 * The confirmation answers the same opaque reason for every rejected code, so the tests
 * read the server-side warning to tell the causes apart. The mails are best-effort : a
 * failing mailer never fails the flow. The values are fictional.
 */
#[CoversTrait( EmailChangeTrait::class )]
#[AllowMockObjectsWithoutExpectations]
final class EmailChangeTraitTest extends TestCase
{
    private const string CODE = 'C0DE-1234' ;

    private const string IDENTIFIER = 'zitadel-sub-42' ;

    private const string KEY = '42' ;

    private const string NEW_EMAIL = 'bob@example.com' ;

    private const string OLD_EMAIL = 'alice@example.com' ;

    /**
     * The mails handed to the mailer, in their order.
     *
     * @var list<array{to: string, subject: string, template: string, variables: array<string,mixed>, toName: ?string}>
     */
    private array $sent = [] ;

    /**
     * The documents written on the users model, in their order.
     *
     * @var list<array<string,mixed>>
     */
    private array $written = [] ;

    // =========================================================================
    // Request — applyEmailChange()
    // =========================================================================

    public function testAMalformedAddressIsRefusedBeforeAnyLookup() :void
    {
        $users = $this->users( $this->alice() ) ;
        $users->expects( $this->never() )->method( 'get' ) ;

        $result = $this->fixture( $users )->apply( self::KEY , 'not-an-address' ) ;

        $this->assertRefused( $result , HttpStatusCode::UNPROCESSABLE_ENTITY , null ) ;
    }

    public function testAnUnknownUserIsNotFound() :void
    {
        $result = $this->fixture( $this->users( null ) )->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertRefused( $result , HttpStatusCode::NOT_FOUND , null ) ;
    }

    public function testTheCurrentAddressInAnotherCaseIsANoOp() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->never() )->method( 'setEmail' ) ;

        $alice  = $this->alice() ;
        $result = $this->fixture( $this->users( $alice ) , $zitadel )->apply( self::KEY , '  Alice@Example.COM ' ) ;

        $this->assertTrue( $result[ EmailChangeResult::OK ] ) ;
        $this->assertSame( $alice , $result[ EmailChangeResult::USER ] ) ;
        $this->assertSame( [] , $this->written ) ;
    }

    /**
     * Sending the current address back while a change waits means « I keep my address » :
     * the pending change is cancelled, and the identity provider set back on the current
     * address, which kills the code sent to the other one.
     */
    public function testTheCurrentAddressCancelsAPendingChange() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->once() )->method( 'setEmail' )->with( self::IDENTIFIER , self::OLD_EMAIL )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;

        $result = $this->fixture( $this->users( $this->pendingAlice() ) , $zitadel )->apply( self::KEY , self::OLD_EMAIL ) ;

        $this->assertTrue( $result[ EmailChangeResult::OK ] ) ;
        $this->assertCount( 1 , $this->written ) ;
        $this->assertNull( $this->written[ 0 ][ User::PENDING_EMAIL                 ] ) ;
        $this->assertNull( $this->written[ 0 ][ User::PENDING_EMAIL_SINCE           ] ) ;
        $this->assertNull( $this->written[ 0 ][ User::PENDING_EMAIL_CODE_HASH       ] ) ;
        $this->assertNull( $this->written[ 0 ][ User::PENDING_EMAIL_CODE_EXPIRES_AT ] ) ;
    }

    public function testTheCurrentAddressAnswersARefusedCancellationAsABadGateway() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'setEmail' )->willReturn( ZitadelOutput::failure( ZitadelError::HTTP_ERROR , HttpStatusCode::NOT_FOUND ) ) ;

        $result = $this->fixture( $this->users( $this->pendingAlice() ) , $zitadel )->apply( self::KEY , self::OLD_EMAIL ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_ROLLBACK_FAILED ) ;
        $this->assertSame( [] , $this->written ) ;
    }

    public function testAnAddressHeldByAnotherAccountIsAConflict() :void
    {
        $users = $this->users( $this->alice() , [ Schema::EMAIL => (object) [ Schema::_KEY => '77' ] ] ) ;

        $result = $this->fixture( $users )->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertRefused( $result , HttpStatusCode::CONFLICT , ApiReason::EMAIL_ALREADY_USED ) ;
    }

    public function testAnAddressPendingOnAnotherAccountIsAConflict() :void
    {
        $users = $this->users( $this->alice() , [ User::PENDING_EMAIL => (object) [ Schema::_KEY => '77' ] ] ) ;

        $result = $this->fixture( $users )->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertRefused( $result , HttpStatusCode::CONFLICT , ApiReason::EMAIL_ALREADY_USED ) ;
    }

    public function testAUserWithoutAZitadelIdentifierCannotChangeItsAddress() :void
    {
        $users = $this->users( $this->alice( [ Schema::IDENTIFIER => null ] ) ) ;

        $result = $this->fixture( $users )->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertRefused( $result , HttpStatusCode::CONFLICT , null ) ;
        $this->assertStringContainsString( 'no Zitadel identifier' , $result[ Output::DETAILS ] ) ;
    }

    /**
     * The uniqueness lookup is a courtesy : the unique index guards the write, so a lookup
     * that fails lets the request go on.
     */
    public function testAFailingUniquenessLookupLetsTheRequestGoOn() :void
    {
        $users = $this->users( $this->alice() , [ Schema::EMAIL => new RuntimeException( 'connection reset' ) ] ) ;

        $result = $this->fixture( $users , $this->zitadelIssuing( (object) [ Zitadel::VERIFICATION_CODE => self::CODE ] ) )->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertTrue( $result[ EmailChangeResult::OK ] ) ;
    }

    public function testTheUniquenessLookupIsSkippedWithoutAUsersModel() :void
    {
        $this->assertFalse( $this->fixture()->isUsed( self::NEW_EMAIL , self::KEY ) ) ;
    }

    public function testARefusalOfTheIdentityProviderIsABadGatewayCarryingItsStatus() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'setEmail' )->willReturn( ZitadelOutput::failure( ZitadelError::HTTP_ERROR , HttpStatusCode::CONFLICT ) ) ;

        $result = $this->fixture( $this->users( $this->alice() ) , $zitadel )->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_SYNC_FAILED ) ;
        $this->assertStringEndsWith( '(status 409 — ' . ZitadelError::HTTP_ERROR . ')' , $result[ Output::DETAILS ] ) ;
        $this->assertSame( [] , $this->written ) ;
    }

    public function testWithoutAnIdentityProviderTheRequestIsABadGatewayWithoutStatus() :void
    {
        $result = $this->fixture( $this->users( $this->alice() ) )->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_SYNC_FAILED ) ;
        $this->assertSame( 'Identity provider refused the email update' , $result[ Output::DETAILS ] ) ;
    }

    public function testAnAnswerWithoutAVerificationCodeIsABadGateway() :void
    {
        $result = $this->fixture( $this->users( $this->alice() ) , $this->zitadelIssuing( null ) )->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_SYNC_FAILED ) ;
        $this->assertSame( 'Identity provider did not return a verification code' , $result[ Output::DETAILS ] ) ;
    }

    public function testAnEmptyVerificationCodeIsABadGateway() :void
    {
        $result = $this->fixture( $this->users( $this->alice() ) , $this->zitadelIssuing( [ Zitadel::VERIFICATION_CODE => '' ] ) )->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_SYNC_FAILED ) ;
    }

    /**
     * Only the hash of the code is stored, with its expiry ; the code itself travels in the
     * link of the mail sent to the new address, and the old address is warned.
     */
    public function testAnActiveUserStoresTheHashOfTheCodeAndIsSentTwoMails() :void
    {
        $refetched = $this->alice( [ User::PENDING_EMAIL => self::NEW_EMAIL ] ) ;
        $zitadel   = $this->zitadel() ;

        $zitadel->expects( $this->once() )
            ->method( 'setEmail' )
            ->with( self::IDENTIFIER , self::NEW_EMAIL )
            ->willReturn( ZitadelOutput::success( HttpStatusCode::OK , (object) [ Zitadel::VERIFICATION_CODE => self::CODE ] ) ) ;

        $fixture = $this->fixture
        (
            $this->users( $this->alice() , [] , $refetched ) ,
            $zitadel ,
            $this->mailer() ,
            init :
            [
                EmailChangeFixture::EMAIL_CONFIG        =>
                [
                    Config::COMPANY_NAME  => 'Example Company' ,
                    Config::LOGO_URL      => 'https://cdn.example.test/logo.png' ,
                    Config::SUPPORT_EMAIL => 'support@example.com' ,
                ] ,
                EmailChangeFixture::EMAIL_CHANGE_CONFIG =>
                [
                    'verifyUrl'  => 'https://app.example.test/email/confirm?user={userId}&code={code}&email={email}' ,
                    'expiration' => 48 ,
                ] ,
            ]
        ) ;

        $before = time() ;
        $result = $fixture->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertTrue( $result[ EmailChangeResult::OK ] ) ;
        $this->assertSame( $refetched , $result[ EmailChangeResult::USER ] ) ;

        $this->assertCount( 1 , $this->written ) ;
        $doc = $this->written[ 0 ] ;

        $this->assertSame( self::NEW_EMAIL , $doc[ User::PENDING_EMAIL ] ) ;
        $this->assertSame( hash( HashAlgorithm::SHA256 , self::CODE ) , $doc[ User::PENDING_EMAIL_CODE_HASH ] ) ;
        $this->assertSame( $doc[ Schema::MODIFIED ] , $doc[ User::PENDING_EMAIL_SINCE ] ) ;
        $this->assertEqualsWithDelta( $before + 48 * 3600 , strtotime( $doc[ User::PENDING_EMAIL_CODE_EXPIRES_AT ] ) , 5 ) ;

        $this->assertCount( 2 , $this->sent ) ;
        [ $request , $notice ] = $this->sent ;

        $this->assertSame( self::NEW_EMAIL , $request[ 'to' ] ) ;
        $this->assertSame( EmailChangeFixture::CHANGE_EMAIL_REQUEST_TEMPLATE , $request[ 'template' ] ) ;
        $this->assertSame( EmailChangeFixture::CHANGE_EMAIL_REQUEST_SUBJECT , $request[ 'subject' ] ) ;
        $this->assertSame( 'Alice Doe' , $request[ 'toName' ] ) ;
        $this->assertSame
        (
            'https://app.example.test/email/confirm?user=zitadel-sub-42&code=C0DE-1234&email=bob%40example.com' ,
            $request[ 'variables' ][ 'verifyLink' ]
        ) ;
        $this->assertSame( 'Example Company' , $request[ 'variables' ][ 'companyName' ] ) ;

        $this->assertSame( self::OLD_EMAIL , $notice[ 'to' ] ) ;
        $this->assertSame( EmailChangeFixture::CHANGE_EMAIL_REQUESTED_NOTICE_TEMPLATE , $notice[ 'template' ] ) ;
        $this->assertSame( self::NEW_EMAIL , $notice[ 'variables' ][ 'newEmail' ] ) ;
        $this->assertSame( 'support@example.com' , $notice[ 'variables' ][ 'supportEmail' ] ) ;
    }

    public function testWithoutAVerifyUrlTheMailCarriesNoLink() :void
    {
        $this->fixture
        (
            $this->users( $this->alice() ) ,
            $this->zitadelIssuing( [ Zitadel::VERIFICATION_CODE => self::CODE ] ) ,
            $this->mailer()
        )
        ->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertSame( '' , $this->sent[ 0 ][ 'variables' ][ 'verifyLink' ] ?? null ) ;
    }

    public function testWithoutAMailerTheRequestStillSucceeds() :void
    {
        $alice  = $this->alice() ;
        $result = $this->fixture( $this->users( $alice ) , $this->zitadelIssuing( [ Zitadel::VERIFICATION_CODE => self::CODE ] ) )->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertTrue( $result[ EmailChangeResult::OK ] ) ;
        $this->assertSame( $alice , $result[ EmailChangeResult::USER ] ) ;
        $this->assertCount( 1 , $this->written ) ;
    }

    public function testAUserWithoutAnAddressIsNotWarnedOfTheRequest() :void
    {
        $this->fixture
        (
            $this->users( $this->alice( [ Schema::EMAIL => '' , Schema::GIVEN_NAME => null , Schema::FAMILY_NAME => null ] ) ) ,
            $this->zitadelIssuing( [ Zitadel::VERIFICATION_CODE => self::CODE ] ) ,
            $this->mailer()
        )
        ->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertCount( 1 , $this->sent ) ;
        $this->assertSame( self::NEW_EMAIL , $this->sent[ 0 ][ 'to' ] ) ;
        $this->assertNull( $this->sent[ 0 ][ 'toName' ] ) ;
    }

    public function testATransportFailureOfTheRequestMailsIsLoggedAndTolerated() :void
    {
        $logger  = new RecordingLogger() ;
        $fixture = $this->fixture
        (
            $this->users( $this->alice() ) ,
            $this->zitadelIssuing( [ Zitadel::VERIFICATION_CODE => self::CODE ] ) ,
            $this->mailer( new TransportException( 'smtp down' ) )
        ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->apply( self::KEY , self::NEW_EMAIL )[ EmailChangeResult::OK ] ) ;

        $this->assertSame
        (
            [
                'Email-change request mail dispatch failed: smtp down' ,
                'Email-change requested-notice mail dispatch failed: smtp down' ,
            ] ,
            array_column( $logger->lines , 'message' )
        ) ;
    }

    public function testAnUnexpectedFailureOfTheRequestMailsIsLoggedAndTolerated() :void
    {
        $logger  = new RecordingLogger() ;
        $fixture = $this->fixture
        (
            $this->users( $this->alice() ) ,
            $this->zitadelIssuing( [ Zitadel::VERIFICATION_CODE => self::CODE ] ) ,
            $this->mailer( new RuntimeException( 'template missing' ) )
        ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->apply( self::KEY , self::NEW_EMAIL )[ EmailChangeResult::OK ] ) ;

        $this->assertSame
        (
            [
                'Email-change request mail unexpected failure: template missing' ,
                'Email-change requested-notice mail unexpected failure: template missing' ,
            ] ,
            array_column( $logger->lines , 'message' )
        ) ;
    }

    // =========================================================================
    // Request — direct change of an inactive user
    // =========================================================================

    public function testAnInactiveUserIsChangedAtOnceAndVerified() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->once() )->method( 'setEmail' )->with( self::IDENTIFIER , self::NEW_EMAIL , true )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;
        $zitadel->expects( $this->once() )->method( 'setUsername' )->with( self::IDENTIFIER , self::NEW_EMAIL )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;

        $result = $this->fixture( $this->users( $this->alice( [ User::ACTIVATED => false ] ) ) , $zitadel , $this->mailer() )->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertTrue( $result[ EmailChangeResult::OK ] ) ;
        $this->assertSame( self::NEW_EMAIL , $this->written[ 0 ][ Schema::EMAIL ] ?? null ) ;
        $this->assertNull( $this->written[ 0 ][ User::PENDING_EMAIL_CODE_HASH ] ) ;
        $this->assertSame( [] , $this->sent ) ;
    }

    public function testARefusedDirectChangeIsLoggedAndABadGateway() :void
    {
        $logger  = new RecordingLogger() ;
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'setEmail' )->willReturn( ZitadelOutput::failure( ZitadelError::HTTP_ERROR , HttpStatusCode::BAD_REQUEST ) ) ;

        $fixture = $this->fixture( $this->users( $this->alice( [ User::ACTIVATED => false ] ) ) , $zitadel ) ;
        $fixture->logger = $logger ;

        $result = $fixture->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_SYNC_FAILED ) ;
        $this->assertStringStartsWith( 'EmailChange/direct rejected: Zitadel setEmail failed for user 42 (status 400' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
        $this->assertSame( [] , $this->written ) ;
    }

    public function testARefusedUsernameAlignmentOfADirectChangeIsOnlyAWarning() :void
    {
        $logger  = new RecordingLogger() ;
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'setEmail'    )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;
        $zitadel->method( 'setUsername' )->willReturn( ZitadelOutput::failure( ZitadelError::HTTP_ERROR , HttpStatusCode::CONFLICT ) ) ;

        $fixture = $this->fixture( $this->users( $this->alice( [ User::ACTIVATED => false ] ) ) , $zitadel ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->apply( self::KEY , self::NEW_EMAIL )[ EmailChangeResult::OK ] ) ;
        $this->assertStringStartsWith( 'EmailChange/direct: username alignment failed for user 42 (status 409' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    public function testAThrowingUsernameAlignmentOfADirectChangeIsOnlyAWarning() :void
    {
        $logger  = new RecordingLogger() ;
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'setEmail'    )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;
        $zitadel->method( 'setUsername' )->willThrowException( new RuntimeException( 'timeout' ) ) ;

        $fixture = $this->fixture( $this->users( $this->alice( [ User::ACTIVATED => false ] ) ) , $zitadel ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->apply( self::KEY , self::NEW_EMAIL )[ EmailChangeResult::OK ] ) ;
        $this->assertSame( 'EmailChange/direct: username alignment failed for user 42: timeout' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
        $this->assertSame( self::NEW_EMAIL , $this->written[ 0 ][ Schema::EMAIL ] ?? null ) ;
    }

    /**
     * Marking the user's invitation cancelled is bookkeeping : when that write fails, the
     * change of address still goes through.
     */
    public function testAFailingInvitationStatusWriteDoesNotStopTheDirectChange() :void
    {
        $logger = new RecordingLogger() ;

        $users = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' , 'update' ] )
            ->getMock() ;

        $users->method( 'get' )->willReturn( $this->alice( [ User::ACTIVATED => false ] ) ) ;
        $users->method( 'update' )->willReturnCallback( function( array $init ) :stdClass
        {
            $doc = $init[ Arango::DOC ] ?? [] ;

            if( array_key_exists( User::INVITATION_STATUS , $doc ) )
            {
                throw new RuntimeException( 'write conflict' ) ;
            }

            $this->written[] = $doc ;

            return new stdClass() ;
        }) ;

        $invitations = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'list' , 'update' ] )
            ->getMock() ;

        $invitations->method( 'list'   )->willReturn( [ (object) [ Schema::_KEY => 'inv-1' ] ] ) ;
        $invitations->method( 'update' )->willReturn( new stdClass() ) ;

        $zitadel = $this->zitadel() ;
        $zitadel->method( 'setEmail'    )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;
        $zitadel->method( 'setUsername' )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;

        $fixture = $this->fixture( $users , $zitadel , invitations : $invitations ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->apply( self::KEY , self::NEW_EMAIL )[ EmailChangeResult::OK ] ) ;
        $this->assertSame
        (
            'EmailChange/direct: failed to mark the invitation status of user 42 as cancelled: write conflict' ,
            $logger->lines[ 0 ][ 'message' ] ?? null
        ) ;
        $this->assertSame( self::NEW_EMAIL , $this->written[ 0 ][ Schema::EMAIL ] ?? null ) ;
    }

    public function testTheInvitationsAreLeftAloneWithoutAUsersModel() :void
    {
        $invitations = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'list' ] )
            ->getMock() ;

        $invitations->expects( $this->never() )->method( 'list' ) ;

        $this->fixture( invitations : $invitations )->cancelInvitationsOf( self::KEY ) ;
    }

    // =========================================================================
    // Cancellation — cancelEmailChange()
    // =========================================================================

    public function testCancellingWithoutAUsersModelIsNotFound() :void
    {
        $this->assertRefused( $this->fixture()->cancel( self::KEY ) , HttpStatusCode::NOT_FOUND , null ) ;
    }

    public function testCancellingWithoutAPendingChangeIsANoOp() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->never() )->method( 'setEmail' ) ;

        $alice  = $this->alice() ;
        $result = $this->fixture( $this->users( $alice ) , $zitadel )->cancel( self::KEY ) ;

        $this->assertTrue( $result[ EmailChangeResult::OK ] ) ;
        $this->assertSame( $alice , $result[ EmailChangeResult::USER ] ) ;
        $this->assertSame( [] , $this->written ) ;
    }

    /**
     * Only the rollback on the identity provider invalidates the code sent to the new
     * address : without a client, clearing the columns alone would leave that code valid.
     */
    public function testCancellingForALinkedUserWithoutAnIdentityProviderIsUnavailable() :void
    {
        $result = $this->fixture( $this->users( $this->alice( [ User::PENDING_EMAIL => self::NEW_EMAIL ] ) ) )->cancel( self::KEY ) ;

        $this->assertRefused( $result , HttpStatusCode::SERVICE_UNAVAILABLE , ApiReason::ZITADEL_NOT_CONFIGURED ) ;
        $this->assertSame( [] , $this->written ) ;
    }

    public function testCancellingRollsTheIdentityProviderBackAndClearsThePendingColumns() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->once() )->method( 'setEmail' )->with( self::IDENTIFIER , self::OLD_EMAIL )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;

        $user   = $this->alice( [ Schema::EMAIL => 'Alice@Example.com' , User::PENDING_EMAIL => self::NEW_EMAIL ] ) ;
        $result = $this->fixture( $this->users( $user ) , $zitadel )->cancel( self::KEY ) ;

        $this->assertTrue( $result[ EmailChangeResult::OK ] ) ;
        $this->assertCount( 1 , $this->written ) ;
        $this->assertNull( $this->written[ 0 ][ User::PENDING_EMAIL ] ) ;
        $this->assertNull( $this->written[ 0 ][ User::PENDING_EMAIL_CODE_HASH ] ) ;
        $this->assertArrayNotHasKey( Schema::EMAIL , $this->written[ 0 ] ) ;
    }

    public function testARefusedRollbackIsABadGatewayAndWritesNothing() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'setEmail' )->willReturn( ZitadelOutput::failure( ZitadelError::HTTP_ERROR , HttpStatusCode::NOT_FOUND ) ) ;

        $result = $this->fixture( $this->users( $this->alice( [ User::PENDING_EMAIL => self::NEW_EMAIL ] ) ) , $zitadel )->cancel( self::KEY ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_ROLLBACK_FAILED ) ;
        $this->assertStringStartsWith( 'Identity provider refused the rollback (status 404' , $result[ Output::DETAILS ] ) ;
        $this->assertSame( [] , $this->written ) ;
    }

    public function testAThrowingRollbackIsABadGatewayCarryingItsMessage() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'setEmail' )->willThrowException( new RuntimeException( 'connection refused' ) ) ;

        $result = $this->fixture( $this->users( $this->alice( [ User::PENDING_EMAIL => self::NEW_EMAIL ] ) ) , $zitadel )->cancel( self::KEY ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_ROLLBACK_FAILED ) ;
        $this->assertSame( 'connection refused' , $result[ Output::DETAILS ] ) ;
        $this->assertSame( [] , $this->written ) ;
    }

    // =========================================================================
    // Confirmation — confirmEmailChange()
    // =========================================================================

    public function testAConfirmationWithoutCodeIsRejected() :void
    {
        $logger  = new RecordingLogger() ;
        $fixture = $this->fixture( $this->users( $this->pendingAlice() ) ) ;
        $fixture->logger = $logger ;

        $this->assertRefused( $fixture->confirm( self::IDENTIFIER , '' ) , HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE ) ;
        $this->assertSame( 'EmailChange/confirm rejected: missing userId or code' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    /**
     * The user is looked up by its Zitadel identifier with the internal skin, the only one
     * whose projection carries the hash of the code.
     */
    public function testAnUnknownIdentifierIsRejectedAfterAnInternalLookup() :void
    {
        $logger = new RecordingLogger() ;

        $users = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' ] )
            ->getMock() ;

        $users->expects( $this->once() )
            ->method( 'get' )
            ->with
            ([
                Arango::KEY   => Schema::IDENTIFIER ,
                Arango::VALUE => 'zitadel-sub-99' ,
                Arango::SKIN  => Skin::INTERNAL ,
            ])
            ->willReturn( null ) ;

        $fixture = $this->fixture( $users ) ;
        $fixture->logger = $logger ;

        $result = $fixture->confirm( 'zitadel-sub-99' , self::CODE ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE ) ;
        $this->assertSame( 'Invalid or expired code' , $result[ Output::DETAILS ] ) ;
        $this->assertSame( 'EmailChange/confirm rejected: no user resolved for identifier=zitadel-sub-99' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    public function testAConfirmationWithoutAUsersModelIsRejected() :void
    {
        $this->assertRefused( $this->fixture()->confirm( self::IDENTIFIER , self::CODE ) , HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE ) ;
    }

    public function testAUserWithoutAPendingChangeCannotConfirm() :void
    {
        $logger  = new RecordingLogger() ;
        $fixture = $this->fixture( $this->users( $this->alice() ) ) ;
        $fixture->logger = $logger ;

        $this->assertRefused( $fixture->confirm( self::IDENTIFIER , self::CODE ) , HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE ) ;
        $this->assertStringStartsWith( 'EmailChange/confirm rejected: missing pending state on user 42' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    public function testAWrongCodeIsRejected() :void
    {
        $logger  = new RecordingLogger() ;
        $fixture = $this->fixture( $this->users( $this->pendingAlice() ) ) ;
        $fixture->logger = $logger ;

        $this->assertRefused( $fixture->confirm( self::IDENTIFIER , 'WRONG-0000' ) , HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE ) ;
        $this->assertSame( 'EmailChange/confirm rejected: hash mismatch on user 42' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    public function testAnExpiredCodeIsRejected() :void
    {
        $logger  = new RecordingLogger() ;
        $fixture = $this->fixture( $this->users( $this->pendingAlice( '-1 hour' ) ) ) ;
        $fixture->logger = $logger ;

        $this->assertRefused( $fixture->confirm( self::IDENTIFIER , self::CODE ) , HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE ) ;
        $this->assertStringStartsWith( 'EmailChange/confirm rejected: code expired on user 42' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    public function testACodeRejectedByTheIdentityProviderIsAnOpaqueRejection() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'verifyEmail' )->willReturn( ZitadelOutput::failure( ZitadelError::HTTP_ERROR , HttpStatusCode::BAD_REQUEST ) ) ;

        $result = $this->fixture( $this->users( $this->pendingAlice() ) , $zitadel )->confirm( self::IDENTIFIER , self::CODE ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE ) ;
        $this->assertSame( [] , $this->written ) ;
    }

    public function testAnIdentityProviderFailureOnVerificationIsABadGateway() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'verifyEmail' )->willReturn( ZitadelOutput::failure( ZitadelError::HTTP_ERROR , HttpStatusCode::SERVICE_UNAVAILABLE ) ) ;

        $result = $this->fixture( $this->users( $this->pendingAlice() ) , $zitadel )->confirm( self::IDENTIFIER , self::CODE ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_GATEWAY , ApiReason::ZITADEL_VERIFY_FAILED ) ;
        $this->assertStringStartsWith( 'Identity provider could not verify the email (status 503' , $result[ Output::DETAILS ] ) ;
    }

    /**
     * The swap writes the new address, clears the pending columns, aligns the username and
     * sends the audit mail to the old address.
     */
    public function testAValidCodeSwapsTheAddressAndWarnsTheOldOne() :void
    {
        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->once() )->method( 'verifyEmail' )->with( self::IDENTIFIER , self::CODE )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;
        $zitadel->expects( $this->once() )->method( 'setUsername' )->with( self::IDENTIFIER , self::NEW_EMAIL )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;

        $refetched = $this->alice( [ Schema::EMAIL => self::NEW_EMAIL ] ) ;
        $result    = $this->fixture( $this->users( $this->pendingAlice() , [] , $refetched ) , $zitadel , $this->mailer() )->confirm( self::IDENTIFIER , self::CODE ) ;

        $this->assertTrue( $result[ EmailChangeResult::OK ] ) ;
        $this->assertSame( $refetched , $result[ EmailChangeResult::USER ] ) ;

        $this->assertSame( self::NEW_EMAIL , $this->written[ 0 ][ Schema::EMAIL ] ?? null ) ;
        $this->assertNull( $this->written[ 0 ][ User::PENDING_EMAIL ] ) ;
        $this->assertNull( $this->written[ 0 ][ User::PENDING_EMAIL_CODE_EXPIRES_AT ] ) ;

        $this->assertCount( 1 , $this->sent ) ;
        $this->assertSame( self::OLD_EMAIL , $this->sent[ 0 ][ 'to' ] ) ;
        $this->assertSame( EmailChangeFixture::CHANGE_EMAIL_CONFIRMED_TEMPLATE , $this->sent[ 0 ][ 'template' ] ) ;
        $this->assertSame( EmailChangeFixture::CHANGE_EMAIL_CONFIRMED_SUBJECT , $this->sent[ 0 ][ 'subject' ] ) ;
        $this->assertSame( self::NEW_EMAIL , $this->sent[ 0 ][ 'variables' ][ 'newEmail' ] ) ;
        $this->assertSame( 'Alice Doe' , $this->sent[ 0 ][ 'toName' ] ) ;
    }

    public function testARefusedUsernameAlignmentOfAConfirmationIsOnlyAWarning() :void
    {
        $logger  = new RecordingLogger() ;
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'verifyEmail' )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;
        $zitadel->method( 'setUsername' )->willReturn( ZitadelOutput::failure( ZitadelError::HTTP_ERROR , HttpStatusCode::CONFLICT ) ) ;

        $fixture = $this->fixture( $this->users( $this->pendingAlice() ) , $zitadel ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->confirm( self::IDENTIFIER , self::CODE )[ EmailChangeResult::OK ] ) ;
        $this->assertStringStartsWith( 'Username alignment failed after email confirm for user 42 (status 409' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
    }

    public function testAThrowingUsernameAlignmentOfAConfirmationIsOnlyAWarning() :void
    {
        $logger  = new RecordingLogger() ;
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'verifyEmail' )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;
        $zitadel->method( 'setUsername' )->willThrowException( new RuntimeException( 'timeout' ) ) ;

        $fixture = $this->fixture( $this->users( $this->pendingAlice() ) , $zitadel ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->confirm( self::IDENTIFIER , self::CODE )[ EmailChangeResult::OK ] ) ;
        $this->assertSame( 'Username alignment failed after email confirm for user 42: timeout' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    public function testAUserWithoutAnOldAddressReceivesNoAuditMail() :void
    {
        $this->fixture( $this->users( $this->pendingAlice( '+1 hour' , [ Schema::EMAIL => null ] ) ) , $this->zitadelVerifying() , $this->mailer() )->confirm( self::IDENTIFIER , self::CODE ) ;

        $this->assertSame( [] , $this->sent ) ;
    }

    public function testATransportFailureOfTheAuditMailIsLoggedAndTolerated() :void
    {
        $logger  = new RecordingLogger() ;
        $fixture = $this->fixture( $this->users( $this->pendingAlice() ) , $this->zitadelVerifying() , $this->mailer( new TransportException( 'smtp down' ) ) ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->confirm( self::IDENTIFIER , self::CODE )[ EmailChangeResult::OK ] ) ;
        $this->assertSame( 'Email-change confirmed mail dispatch failed: smtp down' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    public function testAnUnexpectedFailureOfTheAuditMailIsLoggedAndTolerated() :void
    {
        $logger  = new RecordingLogger() ;
        $fixture = $this->fixture( $this->users( $this->pendingAlice() ) , $this->zitadelVerifying() , $this->mailer( new RuntimeException( 'template missing' ) ) ) ;
        $fixture->logger = $logger ;

        $this->assertTrue( $fixture->confirm( self::IDENTIFIER , self::CODE )[ EmailChangeResult::OK ] ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ?? null ) ;
        $this->assertSame( 'Email-change confirmed mail unexpected failure: template missing' , $logger->lines[ 0 ][ 'message' ] ?? null ) ;
    }

    // =========================================================================
    // One request at a time on an account
    // =========================================================================

    /**
     * Two changes asked at the same moment : the second comes while Zitadel answers the
     * first. It is refused, and the code stored is the one of the only mail sent.
     */
    public function testASecondChangeAtTheSameMomentIsRefused() :void
    {
        $init    = [ EmailChangeFixture::ACCOUNT_RESERVATIONS => new InMemoryIdempotencyStore() ] ;
        $users   = $this->users( $this->alice() ) ;
        $mailer  = $this->mailer() ;
        $zitadel = $this->zitadel() ;
        $second  = null ;

        $zitadel->expects( $this->once() )->method( 'setEmail' )->willReturnCallback( function() use ( &$second , $users , $zitadel , $mailer , $init ) :array
        {
            $second = $this->fixture( $users , $zitadel , $mailer , init: $init )->apply( self::KEY , 'carol@example.com' ) ;

            return ZitadelOutput::success( HttpStatusCode::OK , [ 'verificationCode' => self::CODE ] ) ;
        }) ;

        $first = $this->fixture( $users , $zitadel , $mailer , init: $init )->apply( self::KEY , self::NEW_EMAIL ) ;

        $this->assertTrue( $first[ EmailChangeResult::OK ] ) ;
        $this->assertRefused( $second , HttpStatusCode::CONFLICT , ApiReason::ACCOUNT_BUSY ) ;
        $this->assertCount( 1 , $this->written ) ;
        $this->assertSame( self::NEW_EMAIL , $this->written[ 0 ][ User::PENDING_EMAIL ] ) ;
    }

    public function testACancellationWaitsForNoOneAndIsRefusedOnABusyAccount() :void
    {
        $result = $this->fixture( $this->users( $this->pendingAlice() ) , $this->untouchedZitadel() , init: $this->busy() )->cancel( self::KEY ) ;

        $this->assertRefused( $result , HttpStatusCode::CONFLICT , ApiReason::ACCOUNT_BUSY ) ;
        $this->assertSame( [] , $this->written ) ;
    }

    public function testAConfirmationIsRefusedOnABusyAccount() :void
    {
        $result = $this->fixture( $this->users( $this->pendingAlice() ) , $this->untouchedZitadel() , init: $this->busy() )->confirm( self::IDENTIFIER , self::CODE ) ;

        $this->assertRefused( $result , HttpStatusCode::CONFLICT , ApiReason::ACCOUNT_BUSY ) ;
        $this->assertSame( [] , $this->written ) ;
    }

    /**
     * The confirmation is public : who does not hold the code learns nothing of the account.
     */
    public function testABusyAccountIsNotToldToWhoDoesNotHoldTheCode() :void
    {
        $result = $this->fixture( $this->users( $this->pendingAlice() ) , $this->untouchedZitadel() , init: $this->busy() )->confirm( self::IDENTIFIER , 'WRONG' ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE ) ;
    }

    /**
     * A new change was stored between the first reading and the claim : the former code is refused.
     */
    public function testAConfirmationReadsTheAccountAgainOnceReserved() :void
    {
        $users = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'get' , 'update' ] )->getMock() ;

        $users->method( 'get' )->willReturnOnConsecutiveCalls
        (
            $this->pendingAlice() ,
            $this->pendingAlice( fields: [ User::PENDING_EMAIL_CODE_HASH => hash( HashAlgorithm::SHA256 , 'ANOTHER' ) ] )
        ) ;
        $users->expects( $this->never() )->method( 'update' ) ;

        $store  = new InMemoryIdempotencyStore() ;
        $result = $this->fixture( $users , $this->untouchedZitadel() , init: [ EmailChangeFixture::ACCOUNT_RESERVATIONS => $store ] )->confirm( self::IDENTIFIER , self::CODE ) ;

        $this->assertRefused( $result , HttpStatusCode::BAD_REQUEST , ApiReason::INVALID_OR_EXPIRED_CODE ) ;
        $this->assertNull( $store->find( EmailChangeFixture::RESERVATION_PREFIX . self::KEY ) ) ;
    }

    /**
     * Giving the current address cancels the pending change, within the same reservation.
     */
    public function testTheCurrentAddressCancelsAPendingChangeUnderOneReservation() :void
    {
        $init   = [ EmailChangeFixture::ACCOUNT_RESERVATIONS => new InMemoryIdempotencyStore() ] ;
        $result = $this->fixture( $this->users( $this->pendingAlice() ) , $this->zitadelIssuing( [] ) , init: $init )->apply( self::KEY , self::OLD_EMAIL ) ;

        $this->assertTrue( $result[ EmailChangeResult::OK ] ) ;
        $this->assertNull( $this->written[ 0 ][ User::PENDING_EMAIL ] ) ;
    }

    // =========================================================================
    // Response helpers, initialization, formatting
    // =========================================================================

    public function testAnErrorShapeIsForwardedToFailWithItsReason() :void
    {
        $fixture  = $this->fixture() ;
        $response = $fixture->failWith( [ Output::STATUS => HttpStatusCode::CONFLICT , Output::REASON => ApiReason::EMAIL_ALREADY_USED , Output::DETAILS => 'Taken.' ] ) ;

        $this->assertSame( HttpStatusCode::CONFLICT , $response?->getStatusCode() ) ;
        $this->assertSame
        (
            [ [ 'code' => HttpStatusCode::CONFLICT , 'details' => 'Taken.' , 'options' => [ Output::REASON => ApiReason::EMAIL_ALREADY_USED ] ] ] ,
            $fixture->failures
        ) ;
    }

    public function testAnEmptyErrorShapeIsAnInternalErrorWithoutReason() :void
    {
        $fixture = $this->fixture() ;
        $fixture->failWith( [] ) ;

        $this->assertSame
        (
            [ [ 'code' => HttpStatusCode::INTERNAL_SERVER_ERROR , 'details' => 'Email flow failed' , 'options' => [] ] ] ,
            $fixture->failures
        ) ;
    }

    public function testTheDependenciesAreResolvedFromTheContainer() :void
    {
        $users       = $this->users( null ) ;
        $invitations = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'list' ] )->getMock() ;
        $zitadel     = $this->zitadel() ;
        $mailer      = $this->mailer() ;

        $container = new Container
        ([
            'users.model'       => $users ,
            'invitations.model' => $invitations ,
            'zitadel.client'    => $zitadel ,
            'mailer.service'    => $mailer ,
        ]) ;

        $settings = new EmailChangeFixture
        (
            [
                EmailChangeFixture::USERS_MODEL         => 'users.model' ,
                EmailChangeFixture::INVITATIONS_MODEL   => 'invitations.model' ,
                EmailChangeFixture::ZITADEL_CLIENT      => 'zitadel.client' ,
                EmailChangeFixture::MAILER              => 'mailer.service' ,
                EmailChangeFixture::EMAIL_CHANGE_CONFIG => [ 'expiration' => '12' ] ,
            ] ,
            $container
        )
        ->settings() ;

        $this->assertSame( $users       , $settings[ 'usersModel'       ] ) ;
        $this->assertSame( $invitations , $settings[ 'invitationsModel' ] ) ;
        $this->assertSame( $zitadel     , $settings[ 'zitadelClient'    ] ) ;
        $this->assertSame( $mailer      , $settings[ 'mailer'           ] ) ;
        $this->assertSame( 12           , $settings[ 'expiration'       ] ) ;
    }

    public function testWithoutConfigurationTheDefaultsApply() :void
    {
        $settings = $this->fixture()->settings() ;

        $this->assertSame( EmailChangeFixture::DEFAULT_EXPIRATION_HOURS , $settings[ 'expiration' ] ) ;
        $this->assertSame( '' , $settings[ 'verifyUrl' ] ) ;
        $this->assertSame( '' , $settings[ Config::COMPANY_NAME ] ) ;
        $this->assertNull( $settings[ 'mailer' ] ) ;
    }

    public function testANonPositiveExpirationFallsBackOnTheDefault() :void
    {
        $settings = $this->fixture( init : [ EmailChangeFixture::EMAIL_CHANGE_CONFIG => [ 'expiration' => 0 ] ] )->settings() ;

        $this->assertSame( EmailChangeFixture::DEFAULT_EXPIRATION_HOURS , $settings[ 'expiration' ] ) ;
    }

    public function testTheSummaryOfNoUserIsEmpty() :void
    {
        $this->assertSame( [] , $this->fixture()->summarise( null ) ) ;
    }

    public function testTheSummaryKeepsTheFourColumnsOfTheFlow() :void
    {
        $summary = $this->fixture()->summarise( $this->pendingAlice() ) ;

        $this->assertSame
        (
            [ Schema::EMAIL , User::PENDING_EMAIL , User::PENDING_EMAIL_SINCE , User::PENDING_EMAIL_CODE_EXPIRES_AT ] ,
            array_keys( $summary )
        ) ;
        $this->assertSame( self::NEW_EMAIL , $summary[ User::PENDING_EMAIL ] ) ;
        $this->assertNull( $summary[ User::PENDING_EMAIL_SINCE ] ) ;
    }

    public function testADateIsWrittenInFrenchForAMail() :void
    {
        $this->assertStringContainsString( 'mai 2026' , $this->fixture()->formatDate( '2026-05-04T12:00:00Z' ) ) ;
    }

    public function testAnUnreadableDateIsKeptAsItIs() :void
    {
        $this->assertSame( 'not a date' , $this->fixture()->formatDate( 'not a date' ) ) ;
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
                Schema::_KEY        => self::KEY ,
                Schema::IDENTIFIER  => self::IDENTIFIER ,
                Schema::EMAIL       => self::OLD_EMAIL ,
                Schema::GIVEN_NAME  => 'Alice' ,
                Schema::FAMILY_NAME => 'Doe' ,
                User::ACTIVATED     => true ,
            ]
        ) ;
    }

    /**
     * Checks a refused result : its status and its reason.
     *
     * @param array<string,mixed> $result
     */
    private function assertRefused( array $result , int $status , ?string $reason ) :void
    {
        $this->assertFalse( $result[ EmailChangeResult::OK ] ?? null ) ;
        $this->assertSame( $status , $result[ Output::STATUS ] ?? null ) ;
        $this->assertSame( $reason , $result[ Output::REASON ] ?? null ) ;
    }

    /**
     * The initialization of a consumer whose account is held by another request.
     *
     * @return array<string,mixed>
     */
    private function busy() :array
    {
        $store = new InMemoryIdempotencyStore() ;
        $store->begin( EmailChangeFixture::RESERVATION_PREFIX . self::KEY , 'another request' , EmailChangeFixture::RESERVATION_LEASE ) ;

        return [ EmailChangeFixture::ACCOUNT_RESERVATIONS => $store ] ;
    }

    /**
     * Builds the consumer from its real initialization keys.
     *
     * @param array<string,mixed> $init The other keys.
     */
    private function fixture
    (
        ?Documents     $users       = null ,
        ?ZitadelClient $zitadel     = null ,
        ?MailerService $mailer      = null ,
        ?Documents     $invitations = null ,
        array          $init        = []
    )
    :EmailChangeFixture
    {
        return new EmailChangeFixture
        (
            $init +
            [
                EmailChangeFixture::USERS_MODEL       => $users ,
                EmailChangeFixture::INVITATIONS_MODEL => $invitations ,
                EmailChangeFixture::ZITADEL_CLIENT    => $zitadel ,
                EmailChangeFixture::MAILER            => $mailer ,
            ]
        ) ;
    }

    /**
     * A mailer keeping every mail, or throwing the given failure.
     */
    private function mailer( ?Throwable $failure = null ) :MailerService&MockObject
    {
        $mailer = $this->getMockBuilder( MailerService::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'sendTemplate' ] )
            ->getMock() ;

        $mailer->method( 'sendTemplate' )->willReturnCallback
        (
            function( string $to , string $subject , string $template , array $variables = [] , ?string $toName = null ) use ( $failure ) :void
            {
                if( $failure !== null )
                {
                    throw $failure ;
                }

                $this->sent[] = [ 'to' => $to , 'subject' => $subject , 'template' => $template , 'variables' => $variables , 'toName' => $toName ] ;
            }
        ) ;

        return $mailer ;
    }

    /**
     * Alice with a change to bob@example.com pending, whose code expires at the given offset.
     *
     * @param array<string,mixed> $fields
     */
    private function pendingAlice( string $expiresIn = '+1 hour' , array $fields = [] ) :stdClass
    {
        return $this->alice
        (
            $fields +
            [
                User::PENDING_EMAIL                 => self::NEW_EMAIL ,
                User::PENDING_EMAIL_CODE_HASH       => hash( HashAlgorithm::SHA256 , self::CODE ) ,
                User::PENDING_EMAIL_CODE_EXPIRES_AT => gmdate( Iso8601Format::DATE_TIME_ZULU , (int) strtotime( $expiresIn ) ) ,
            ]
        ) ;
    }

    /**
     * A Zitadel client no email call may reach.
     */
    private function untouchedZitadel() :ZitadelClient&MockObject
    {
        $zitadel = $this->zitadel() ;
        $zitadel->expects( $this->never() )->method( 'setEmail'    ) ;
        $zitadel->expects( $this->never() )->method( 'verifyEmail' ) ;

        return $zitadel ;
    }

    /**
     * A users model answering the user on its key and its identifier, the given answers on
     * the other fields (a Throwable is thrown), and keeping every document written.
     *
     * @param array<string,object> $others    The answers by looked-up field.
     * @param object|null          $refetched The user answered once a document was written.
     */
    private function users( ?object $user , array $others = [] , ?object $refetched = null ) :Documents&MockObject
    {
        $users = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' , 'update' ] )
            ->getMock() ;

        $users->method( 'get' )->willReturnCallback( function( array $init ) use ( $user , $others , $refetched ) :?object
        {
            $field = $init[ Arango::KEY ] ?? null ;

            if( $field === null || $field === Schema::IDENTIFIER )
            {
                return $this->written !== [] && $refetched !== null ? $refetched : $user ;
            }

            $answer = $others[ $field ] ?? null ;

            if( $answer instanceof Throwable )
            {
                throw $answer ;
            }

            return $answer ;
        }) ;

        $users->method( 'update' )->willReturnCallback( function( array $init ) :stdClass
        {
            $this->written[] = $init[ Arango::DOC ] ?? [] ;

            return new stdClass() ;
        }) ;

        return $users ;
    }

    /**
     * A Zitadel client whose three email calls are stubbed by each test.
     */
    private function zitadel() :ZitadelClient&MockObject
    {
        return $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'setEmail' , 'setUsername' , 'verifyEmail' ] )
            ->getMock() ;
    }

    /**
     * A Zitadel client accepting the new address and answering the given body.
     */
    private function zitadelIssuing( mixed $body ) :ZitadelClient&MockObject
    {
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'setEmail' )->willReturn( ZitadelOutput::success( HttpStatusCode::OK , $body ) ) ;

        return $zitadel ;
    }

    /**
     * A Zitadel client accepting the code and the username.
     */
    private function zitadelVerifying() :ZitadelClient&MockObject
    {
        $zitadel = $this->zitadel() ;
        $zitadel->method( 'verifyEmail' )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;
        $zitadel->method( 'setUsername' )->willReturn( ZitadelOutput::success( HttpStatusCode::OK ) ) ;

        return $zitadel ;
    }
}
