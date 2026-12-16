<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\InvitationValidateController;
use oihana\api\controllers\auth\enums\InvitationValidateReason;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionException;
use Psr\Log\AbstractLogger;
use Stringable;
use RuntimeException;
use stdClass;
use xyz\oihana\schema\auth\Invitation;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use ReflectionClass;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

/**
 * Tests for {@see InvitationValidateController}.
 *
 * Pins the JSON contract consumed by the Next.js UI on
 * `/invitations/confirm`: status + reason pairs for every documented
 * rejection branch (missing / unknown / status mismatch / expired /
 * orphan / user-missing-identifier), and the nine-field happy-path
 * payload (`userId`, `email`, `givenName`, `familyName`, `inviterName`,
 * `redirectUrl`, `expiresAt`, `expiresInSec`, `verificationCode`).
 *
 * The token never gets consumed at this step — that only happens at
 * the SET step (`POST /invitations/accept-password`).
 */
#[CoversClass( InvitationValidateController::class )]
#[AllowMockObjectsWithoutExpectations]
class InvitationValidateControllerTest extends TestCase
{
    private const string DEFAULT_REDIRECT_URL = 'http://localhost:3010/login?welcome=1' ;
    private const string INVITER_KEY          = 'admin-1' ;
    private const string INVITED_KEY          = '42' ;
    private const string IDENTIFIER           = 'zitadel-sub-42' ;
    private const string EMAIL                = 'alice@example.com' ;

    /**
     * @throws ReflectionException
     */
    private function createController
    (
        ?Documents $invitationsModel = null ,
        ?Documents $usersModel       = null ,
        string     $redirectUrl      = self::DEFAULT_REDIRECT_URL
    )
    :InvitationValidateController
    {
        $ref        = new ReflectionClass( InvitationValidateController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'validator'   )->setValue( $controller , new Validator() ) ;
        $ref->getProperty( 'model'       )->setValue( $controller , $invitationsModel ) ;
        $ref->getProperty( 'usersModel'  )->setValue( $controller , $usersModel ) ;
        $ref->getProperty( 'redirectUrl' )->setValue( $controller , $redirectUrl ) ;

        return $controller ;
    }

    private function createRequest( ?string $token = null ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/invitations/validate' ) ;

        if( $token !== null )
        {
            $request = $request->withQueryParams([ 'token' => $token ]) ;
        }

        return $request ;
    }

    private function createInvitationsMock( array $listResult = [] , bool $expectUpdate = false ) :Documents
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

    /**
     * Stubs `Documents::get()` so the controller can resolve both the
     * invited user (Arango key `$invitedKey`) and the inviting admin
     * (Arango key `$inviterKey`) through the same model instance.
     *
     * @param object|null $invited The invited user document, or null to
     *                             simulate a missing record.
     * @param object|null $inviter The inviting admin document, or null
     *                             to short-circuit the inviter lookup.
     */
    private function createUsersMock( ?object $invited , ?object $inviter = null ) :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' ])
            ->getMock() ;

        $mock->method( 'get' )->willReturnCallback
        (
            function( array $args ) use ( $invited , $inviter ) :?object
            {
                return match( $args[ Arango::VALUE ] ?? '' )
                {
                    self::INVITED_KEY => $invited ,
                    self::INVITER_KEY => $inviter ,
                    default           => null ,
                } ;
            }
        ) ;

        return $mock ;
    }

    /**
     * Builds a real `Invitation` instance so the strict
     * `?Invitation` return type of `findInvitationByToken()` is honoured.
     */
    private function invitationDoc
    (
        string  $status      = Invitation::ACTION_STATUS_PENDING ,
        string  $endTime     = '2099-01-01T00:00:00Z' ,
        string  $object      = self::INVITED_KEY ,
        ?string $email       = self::EMAIL ,
        string  $agent       = self::INVITER_KEY ,
        ?string $redirectUrl = null ,
        string  $key         = 'invitation-1'
    )
    :Invitation
    {
        $i = new ReflectionClass( Invitation::class )->newInstanceWithoutConstructor() ;

        $i->_key         = $key ;
        $i->actionStatus = $status ;
        $i->endTime      = $endTime ;
        $i->object       = $object ;
        $i->email        = $email ;
        $i->agent        = $agent ;
        $i->redirectUrl  = $redirectUrl ;

        return $i ;
    }

    private function invitedUserDoc
    (
        ?string $identifier = self::IDENTIFIER ,
        ?string $givenName  = 'Alice' ,
        ?string $familyName = 'Martin'
    )
    :stdClass
    {
        $u             = new stdClass() ;
        $u->_key       = self::INVITED_KEY ;
        $u->identifier = $identifier ;
        $u->email      = self::EMAIL ;
        $u->givenName  = $givenName ;
        $u->familyName = $familyName ;

        return $u ;
    }

    private function inviterUserDoc
    (
        ?string $givenName  = 'Marc' ,
        ?string $familyName = 'Alcaraz' ,
        ?string $email      = 'marc@example.com'
    )
    :stdClass
    {
        $u             = new stdClass() ;
        $u->_key       = self::INVITER_KEY ;
        $u->givenName  = $givenName ;
        $u->familyName = $familyName ;
        $u->email      = $email ;

        return $u ;
    }

    private function decode( Response $response ) :array
    {
        $body = (string) $response->getBody() ;

        return json_decode( $body , true ) ?? [] ;
    }

    // =========================================================================

    /**
     * @throws ReflectionException
     */
    public function testMissingTokenReturns400() :void
    {
        $controller = $this->createController() ;
        $result     = $controller->get( $this->createRequest() , new Response() ) ;

        $this->assertSame( 400 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            InvitationValidateReason::MISSING_TOKEN ,
            $this->decode( $result )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testEmptyTokenReturns400() :void
    {
        $controller = $this->createController() ;
        $result     = $controller->get( $this->createRequest( '  ' ) , new Response() ) ;

        $this->assertSame( 400 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            InvitationValidateReason::MISSING_TOKEN ,
            $this->decode( $result )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testUnknownTokenReturns410NotFound() :void
    {
        $controller = $this->createController
        (
            invitationsModel: $this->createInvitationsMock() ,
            usersModel      : $this->createUsersMock( null )
        ) ;

        $result = $controller->get( $this->createRequest( 'ghost' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            InvitationValidateReason::NOT_FOUND ,
            $this->decode( $result )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testCancelledStatusReturns410Cancelled() :void
    {
        $controller = $this->createController
        (
            invitationsModel: $this->createInvitationsMock
            (
                [ $this->invitationDoc( status: Invitation::ACTION_STATUS_CANCELLED ) ]
            ) ,
            usersModel: $this->createUsersMock( null )
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            InvitationValidateReason::CANCELLED ,
            $this->decode( $result )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testAcceptedStatusReturns410Accepted() :void
    {
        $controller = $this->createController
        (
            invitationsModel: $this->createInvitationsMock
            (
                [ $this->invitationDoc( status: Invitation::ACTION_STATUS_ACCEPTED ) ]
            ) ,
            usersModel: $this->createUsersMock( null )
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            InvitationValidateReason::ACCEPTED ,
            $this->decode( $result )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testRogueStatusReturns410InvalidStatus() :void
    {
        $controller = $this->createController
        (
            invitationsModel: $this->createInvitationsMock
            (
                [ $this->invitationDoc( status: 'rogue-value' ) ]
            ) ,
            usersModel: $this->createUsersMock( null )
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            InvitationValidateReason::INVALID_STATUS ,
            $this->decode( $result )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testExpiredEndTimeReturns410ExpiredAndLazilyMarks() :void
    {
        $controller = $this->createController
        (
            invitationsModel: $this->createInvitationsMock
            (
                listResult  : [ $this->invitationDoc( endTime: '2000-01-01T00:00:00Z' ) ] ,
                expectUpdate: true
            ) ,
            usersModel: $this->createUsersMock( null )
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            InvitationValidateReason::EXPIRED ,
            $this->decode( $result )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testOrphanInvitationReturns410OrphanInvitation() :void
    {
        $controller = $this->createController
        (
            invitationsModel: $this->createInvitationsMock
            (
                [ $this->invitationDoc( object: '' ) ]
            ) ,
            usersModel: $this->createUsersMock( null )
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            InvitationValidateReason::ORPHAN_INVITATION ,
            $this->decode( $result )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testUserWithoutIdentifierReturns410() :void
    {
        $controller = $this->createController
        (
            invitationsModel: $this->createInvitationsMock
            (
                [ $this->invitationDoc() ]
            ) ,
            usersModel: $this->createUsersMock( $this->invitedUserDoc( identifier: null ) )
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            InvitationValidateReason::USER_MISSING_IDENTIFIER ,
            $this->decode( $result )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testHappyPathReturns200WithCompleteNineFieldPayload() :void
    {
        $controller = $this->createController
        (
            invitationsModel: $this->createInvitationsMock
            (
                [ $this->invitationDoc() ]
            ) ,
            usersModel: $this->createUsersMock
            (
                invited: $this->invitedUserDoc() ,
                inviter: $this->inviterUserDoc()
            )
        ) ;

        $result = $controller->get( $this->createRequest( 'live-token' ) , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;

        $payload = $this->decode( $result ) ;
        $data    = $payload[ 'result' ] ?? [] ;

        $this->assertSame( 'success'                  , $payload[ 'status' ] ?? null ) ;
        $this->assertSame( self::IDENTIFIER           , $data[ 'userId' ]           ?? null ) ;
        $this->assertSame( self::EMAIL                , $data[ 'email' ]            ?? null ) ;
        $this->assertSame( 'Alice'                    , $data[ 'givenName' ]        ?? null ) ;
        $this->assertSame( 'Martin'                   , $data[ 'familyName' ]       ?? null ) ;
        $this->assertSame( 'Marc Alcaraz'             , $data[ 'inviterName' ]      ?? null ) ;
        $this->assertSame( self::DEFAULT_REDIRECT_URL , $data[ 'redirectUrl' ]      ?? null ) ;
        $this->assertSame( '2099-01-01T00:00:00Z'     , $data[ 'expiresAt' ]        ?? null ) ;
        $this->assertSame( 'live-token'               , $data[ 'verificationCode' ] ?? null ) ;
        $this->assertGreaterThan( 0 , $data[ 'expiresInSec' ] ?? 0 ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testHappyPathFallsBackToInviterEmailWhenNamesEmpty() :void
    {
        $controller = $this->createController
        (
            invitationsModel: $this->createInvitationsMock
            (
                [ $this->invitationDoc() ]
            ) ,
            usersModel: $this->createUsersMock
            (
                invited: $this->invitedUserDoc() ,
                inviter: $this->inviterUserDoc( givenName: '' , familyName: '' )
            )
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            'marc@example.com' ,
            $this->decode( $result )[ 'result' ][ 'inviterName' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testHappyPathPrefersPerRowRedirectUrlOverControllerDefault() :void
    {
        $controller = $this->createController
        (
            invitationsModel: $this->createInvitationsMock
            (
                [ $this->invitationDoc( redirectUrl: 'http://localhost:3010/welcome?utm_campaign=invite' ) ]
            ) ,
            usersModel: $this->createUsersMock
            (
                invited: $this->invitedUserDoc() ,
                inviter: $this->inviterUserDoc()
            )
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            'http://localhost:3010/welcome?utm_campaign=invite' ,
            $this->decode( $result )[ 'result' ][ 'redirectUrl' ] ?? null
        ) ;
    }

    /**
     * 🚨 What the lazy expiry writeback answers when the write is refused, and nothing
     * covered it here.
     *
     * `markExpired()` is housekeeping : it is called while answering a read, so it must
     * never let an exception travel — a invitation that is merely late to be stamped must not
     * turn the read into a `500`. The policy was settled on 2026-10-10 and the three copies
     * now agree : log a warning, answer `false`. Only the copy of the resend surface was
     * pinned ; this pins the one this surface uses.
     *
     * @throws ReflectionException
     */
    public function testAFailedExpiryAnswersFalseAndIsLogged() :void
    {
        $logger = $this->expiryLogger() ;

        $this->assertFalse( $this->markExpired( $this->refusingModel() , $logger ) ) ;

        $this->assertCount( 1 , $logger->lines , 'A failed expiry must leave a warning behind.' ) ;
        $this->assertStringContainsString( 'warning' , $logger->lines[ 0 ] ) ;
        $this->assertStringContainsString( 'expired' , $logger->lines[ 0 ] ) ;
    }

    /**
     * A write that lands answers true.
     *
     * @throws ReflectionException
     */
    public function testAnExpiryThatLandsAnswersTrue() :void
    {
        $model = $this->createMock( Documents::class ) ;
        $model->method( 'update' )->willReturn( (object) [ '_key' => 'fictional-key' ] ) ;

        $this->assertTrue( $this->markExpired( $model ) ) ;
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
     * Calls the writeback on a controller built without its constructor.
     *
     * @throws ReflectionException
     */
    private function markExpired( ?Documents $model , ?object $logger = null ) :bool
    {
        $class      = new ReflectionClass( InvitationValidateController::class ) ;
        $controller = $class->newInstanceWithoutConstructor() ;

        $class->getProperty( 'model' )->setValue( $controller , $model  ) ;
        $class->getProperty( 'logger'       )->setValue( $controller , $logger ) ;

        return (bool) $class->getMethod( 'markExpired' )->invoke( $controller , 'fictional-key' ) ;
    }

    /**
     * A model that refuses to write.
     */
    private function refusingModel() :Documents
    {
        $model = $this->createMock( Documents::class ) ;
        $model->method( 'update' )->willThrowException( new RuntimeException( 'write refused' ) ) ;

        return $model ;
    }

    /**
     * A logger that only remembers what it was told.
     */
    private function expiryLogger() :object
    {
        return new class extends AbstractLogger
        {
            /** @var array<int,string> */
            public array $lines = [] ;

            /**
             * @param mixed              $level
             * @param string|Stringable  $message
             * @param array<string,mixed> $context
             */
            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                $this->lines[] = $level . ' ' . $message ;
            }
        } ;
    }
}
