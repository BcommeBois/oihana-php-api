<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\PasswordResetValidateController;
use oihana\api\controllers\auth\enums\PasswordResetValidateReason;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\models\enums\ModelParam;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\middlewares\RecordingLogger;
use ReflectionException;
use Psr\Log\AbstractLogger;
use Stringable;
use RuntimeException;
use xyz\oihana\schema\auth\PasswordReset;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use ReflectionClass;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

/**
 * Tests for {@see PasswordResetValidateController}.
 *
 * Pins the JSON contract consumed by the NextJS UI: status + reason pairs
 * for every documented branch (missing token, unknown token, status
 * cancelled / consumed / pending+expired, orphan, user missing identifier,
 * happy path). The token never gets consumed at this step — that only
 * happens at the SET step (POST /password-reset/confirm, commit A4).
 */
#[CoversClass( PasswordResetValidateController::class )]
#[AllowMockObjectsWithoutExpectations]
class PasswordResetValidateControllerTest extends TestCase
{
    /**
     * @throws ReflectionException
     */
    private function createController
    (
        ?Documents $passwordResetsModel = null ,
        ?Documents $usersModel          = null
    )
    :PasswordResetValidateController
    {
        $ref        = new ReflectionClass( PasswordResetValidateController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'validator'           )->setValue( $controller , new Validator() ) ;
        $ref->getProperty( 'model'               )->setValue( $controller , $passwordResetsModel ) ;
        $ref->getProperty( 'passwordResetsModel' )->setValue( $controller , $passwordResetsModel ) ;
        $ref->getProperty( 'usersModel'          )->setValue( $controller , $usersModel ) ;

        return $controller ;
    }

    /**
     * @param string|null $token
     * @return ServerRequestInterface
     */
    private function createRequest( ?string $token = null ) : ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/password-reset/validate' ) ;

        if( $token !== null )
        {
            $request = $request->withQueryParams([ 'token' => $token ]) ;
        }

        return $request ;
    }

    private function createPasswordResetsMock( array $listResult = [] , bool $expectUpdate = false ) :Documents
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

    private function createUsersMock( ?object $getResult = null ) :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' ])
            ->getMock() ;

        $mock->method( 'get' )->willReturn( $getResult ) ;

        return $mock ;
    }

    private function resetDoc
    (
        string $status     = PasswordReset::ACTION_STATUS_PENDING ,
        string $endTime    = '2099-01-01T00:00:00Z' ,
        string $object     = '42' ,
        ?string $email     = 'alice@example.com' ,
        string $key        = 'reset-1'
    )
    :stdClass
    {
        $r = new stdClass() ;

        $r->_key         = $key ;
        $r->actionStatus = $status ;
        $r->endTime      = $endTime ;
        $r->object       = $object ;
        $r->email        = $email ;

        return $r ;
    }

    private function userDoc( ?string $identifier = 'zitadel-sub-42' ) :stdClass
    {
        $u             = new stdClass() ;
        $u->_key       = '42' ;
        $u->identifier = $identifier ;
        $u->email      = 'alice@example.com' ;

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
            PasswordResetValidateReason::MISSING_TOKEN ,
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
            PasswordResetValidateReason::MISSING_TOKEN ,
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
            passwordResetsModel: $this->createPasswordResetsMock() ,
            usersModel         : $this->createUsersMock()
        ) ;

        $result = $controller->get( $this->createRequest( 'ghost' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            PasswordResetValidateReason::NOT_FOUND ,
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
            passwordResetsModel: $this->createPasswordResetsMock
            (
                [ $this->resetDoc( status: PasswordReset::ACTION_STATUS_CANCELLED ) ]
            ) ,
            usersModel: $this->createUsersMock()
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            PasswordResetValidateReason::CANCELLED ,
            $this->decode( $result )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testConsumedStatusReturns410Consumed() :void
    {
        $controller = $this->createController
        (
            passwordResetsModel: $this->createPasswordResetsMock
            (
                [ $this->resetDoc( status: PasswordReset::ACTION_STATUS_CONSUMED ) ]
            ) ,
            usersModel: $this->createUsersMock()
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            PasswordResetValidateReason::CONSUMED ,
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
            passwordResetsModel: $this->createPasswordResetsMock
            (
                listResult  : [ $this->resetDoc( endTime: '2000-01-01T00:00:00Z' ) ] ,
                expectUpdate: true
            ) ,
            usersModel: $this->createUsersMock()
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            PasswordResetValidateReason::EXPIRED ,
            $this->decode( $result )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testOrphanResetReturns410Orphan() :void
    {
        $controller = $this->createController
        (
            passwordResetsModel: $this->createPasswordResetsMock
            (
                [ $this->resetDoc( object: '' ) ]
            ) ,
            usersModel: $this->createUsersMock()
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            PasswordResetValidateReason::ORPHAN ,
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
            passwordResetsModel: $this->createPasswordResetsMock
            (
                [ $this->resetDoc() ]
            ) ,
            usersModel: $this->createUsersMock( $this->userDoc( identifier: null ) )
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 410 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            PasswordResetValidateReason::USER_MISSING_IDENTIFIER ,
            $this->decode( $result )[ 'reason' ] ?? null
        ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testHappyPathReturns200WithUserIdAndEmail() :void
    {
        $controller = $this->createController
        (
            passwordResetsModel: $this->createPasswordResetsMock
            (
                [ $this->resetDoc() ]
            ) ,
            usersModel: $this->createUsersMock( $this->userDoc() )
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;

        $payload = $this->decode( $result ) ;
        $resultData = $payload[ 'result' ] ?? [] ;

        $this->assertSame( 'success'           , $payload[ 'status' ] ?? null ) ;
        $this->assertSame( 'zitadel-sub-42'    , $resultData[ 'userId' ] ?? null ) ;
        $this->assertSame( 'alice@example.com' , $resultData[ 'email'  ] ?? null ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testHappyPathFallsBackToUserEmailWhenResetEmailIsEmpty() :void
    {
        $controller = $this->createController
        (
            passwordResetsModel: $this->createPasswordResetsMock
            (
                [ $this->resetDoc( email: null ) ]
            ) ,
            usersModel: $this->createUsersMock( $this->userDoc() )
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
        $this->assertSame
        (
            'alice@example.com' ,
            $this->decode( $result )[ 'result' ][ 'email' ] ?? null
        ) ;
    }

    /**
     * 🚨 What the lazy expiry writeback answers when the write is refused, and nothing
     * covered it here.
     *
     * `markExpired()` is housekeeping : it is called while answering a read, so it must
     * never let an exception travel — a password reset that is merely late to be stamped must not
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
        $class      = new ReflectionClass( PasswordResetValidateController::class ) ;
        $controller = $class->newInstanceWithoutConstructor() ;

        $class->getProperty( 'passwordResetsModel' )->setValue( $controller , $model  ) ;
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

    // =========================================================================
    // The real constructor and the remaining branches
    // =========================================================================

    /**
     * The constructor wires the password-resets model and the users model.
     */
    public function testTheConstructorWiresItsModels() :void
    {
        $resets = $this->createPasswordResetsMock() ;
        $users  = $this->createUsersMock() ;

        $controller = $this->wiredController
        ([
            ModelParam::MODEL                                       => $resets ,
            PasswordResetValidateController::PASSWORD_RESETS_MODEL  => $resets ,
            PasswordResetValidateController::USERS_MODEL            => $users ,
        ]) ;

        $this->assertSame( $resets , new ReflectionProperty( $controller , 'passwordResetsModel' )->getValue( $controller ) ) ;
        $this->assertSame( $users  , new ReflectionProperty( $controller , 'usersModel'          )->getValue( $controller ) ) ;
    }

    /**
     * Without a response there is nothing to answer with.
     */
    public function testWithoutAResponseNothingIsAnswered() :void
    {
        $this->assertNull( $this->wiredController( [] )->get( $this->createRequest( 'xyz' ) , null ) ) ;
    }

    /**
     * A status the contract does not know is answered as an invalid status, never echoed.
     *
     * @throws ReflectionException
     */
    public function testAnUnknownStatusIsAnInvalidStatus() :void
    {
        $controller = $this->createController
        (
            passwordResetsModel : $this->createPasswordResetsMock([ $this->resetDoc( status: 'archived' ) ]) ,
            usersModel          : $this->createUsersMock()
        ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::GONE , $result->getStatusCode() ) ;
        $this->assertSame( PasswordResetValidateReason::INVALID_STATUS , $this->decode( $result )[ Output::REASON ] ?? null ) ;
    }

    /**
     * A read that fails answers 500 with the `error` reason, and is logged.
     */
    public function testAFailingReadAnswers500() :void
    {
        $resets = $this->createStub( Documents::class ) ;
        $resets->method( 'list' )->willThrowException( new RuntimeException( 'read refused' ) ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController( [ PasswordResetValidateController::PASSWORD_RESETS_MODEL => $resets ] , $logger ) ;

        $result = $controller->get( $this->createRequest( 'xyz' ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $result->getStatusCode() ) ;
        $this->assertSame( PasswordResetValidateReason::ERROR , $this->decode( $result )[ Output::REASON ] ?? null ) ;
        $this->assertSame( 'Password-reset validate flow failed: read refused' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * A controller built through its real constructor.
     *
     * @param array<string, mixed>  $init   The initialization keys.
     * @param RecordingLogger|null $logger The logger the container hands over, if any.
     */
    private function wiredController( array $init , ?RecordingLogger $logger = null ) :PasswordResetValidateController
    {
        $entries = $logger !== null ? [ LoggerInterface::class => $logger ] : [] ;

        return new PasswordResetValidateController( ControllerContainer::create( $entries ) , $init ) ;
    }
}
