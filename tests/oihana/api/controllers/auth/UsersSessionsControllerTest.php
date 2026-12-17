<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\UsersSessionsController;
use oihana\arango\enums\Arango;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Param;
use oihana\models\enums\ModelParam;
use oihana\arango\models\Documents;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\ZitadelClient;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;

use ReflectionException;
use ReflectionProperty;
use RuntimeException;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\middlewares\RecordingLogger;

use xyz\oihana\schema\auth\Session;

/**
 * Tests for the UsersSessionsController: admin delete and deleteAll.
 */
#[CoversClass( UsersSessionsController::class )]
#[AllowMockObjectsWithoutExpectations]
class UsersSessionsControllerTest extends TestCase
{
    /**
     * @param Documents|null $sessionsModel
     * @param Documents|null $usersModel
     * @param ZitadelClient|null $zitadelClient
     * @return UsersSessionsController
     * @throws ReflectionException
     */
    private function createController
    (
        ?Documents     $sessionsModel = null ,
        ?Documents     $usersModel    = null ,
        ?ZitadelClient $zitadelClient = null
    )
    :UsersSessionsController
    {
        $ref        = new ReflectionClass( UsersSessionsController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'model'         )->setValue( $controller , $sessionsModel ) ;
        $ref->getProperty( 'sessionsModel' )->setValue( $controller , $sessionsModel ) ;
        $ref->getProperty( 'usersModel'    )->setValue( $controller , $usersModel ) ;
        $ref->getProperty( 'zitadelClient' )->setValue( $controller , $zitadelClient ) ;
        $ref->getProperty( 'validator'     )->setValue( $controller , new Validator() ) ;

        return $controller ;
    }

    private function createDocumentsMock( ?object $getResult = null , ?array $listResult = null ) :Documents
    {
        $mock = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'list' , 'update' ])
            ->getMock() ;

        $mock->method( 'get' )->willReturn( $getResult ) ;
        $mock->method( 'list' )->willReturn( $listResult ?? [] ) ;
        $mock->method( 'update' )->willReturn( new stdClass() ) ;

        return $mock ;
    }

    private function createZitadelClientMock() :ZitadelClient
    {
        $mock = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'lockUser' , 'unlockUser' ])
            ->getMock() ;

        $ok = ZitadelOutput::success( 200 ) ;

        $mock->method( 'lockUser'   )->willReturn( $ok ) ;
        $mock->method( 'unlockUser' )->willReturn( $ok ) ;

        return $mock ;
    }

    private function createRequest() : ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'DELETE' , '/' ) ;
    }

    private function userObject( string $identifier ) :stdClass
    {
        $u             = new stdClass() ;
        $u->_key       = '42' ;
        $u->identifier = $identifier ;
        return $u ;
    }

    // =========================================================================
    // delete()
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDeleteReturns400WhenMissingUserId() :void
    {
        $controller = $this->createController() ;
        $result     = $controller->delete( $this->createRequest() , new Response() , [] ) ;

        $this->assertSame( 400 , $result->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDeleteReturns400WhenMissingSessionId() :void
    {
        $controller = $this->createController() ;
        $result     = $controller->delete( $this->createRequest() , new Response() , [ 'id' => '42' ] ) ;

        $this->assertSame( 400 , $result->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDeleteReturns404WhenSessionNotFound() :void
    {
        $sessionsModel = $this->createDocumentsMock() ;

        $controller = $this->createController( $sessionsModel ) ;
        $result     = $controller->delete( $this->createRequest() , new Response() , [ 'id' => '42' , 'sessionId' => 's1' ] ) ;

        $this->assertSame( 404 , $result->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDeleteReturns404WhenSessionBelongsToDifferentUser() :void
    {
        $session         = new stdClass() ;
        $session->_key   = 's1' ;
        $session->userId = '99' ;

        $sessionsModel = $this->createDocumentsMock( getResult: $session ) ;

        $controller = $this->createController( $sessionsModel ) ;
        $result     = $controller->delete( $this->createRequest() , new Response() , [ 'id' => '42' , 'sessionId' => 's1' ] ) ;

        $this->assertSame( 404 , $result->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDeleteRevokesSession() :void
    {
        $session         = new stdClass() ;
        $session->_key   = 's1' ;
        $session->userId = '42' ;

        $sessionsModel = $this->createDocumentsMock( getResult: $session ) ;

        $controller = $this->createController( $sessionsModel ) ;
        $result     = $controller->delete( $this->createRequest() , new Response() , [ 'id' => '42' , 'sessionId' => 's1' ] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDeleteDoesNotCutRefreshChain() :void
    {
        // Surgical revocation must NOT trigger lockUser / unlockUser —
        // the user's other devices keep their refresh tokens alive.
        $session         = new stdClass() ;
        $session->_key   = 's1' ;
        $session->userId = '42' ;

        $sessionsModel = $this->createDocumentsMock( getResult: $session ) ;
        $usersModel    = $this->createDocumentsMock( getResult: $this->userObject( 'zid-1' ) ) ;

        $zitadel = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'lockUser' , 'unlockUser' ])
            ->getMock() ;

        $zitadel->expects( $this->never() )->method( 'lockUser'   ) ;
        $zitadel->expects( $this->never() )->method( 'unlockUser' ) ;

        $controller = $this->createController( $sessionsModel , $usersModel , $zitadel ) ;
        $result     = $controller->delete( $this->createRequest() , new Response() , [ 'id' => '42' , 'sessionId' => 's1' ] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    // =========================================================================
    // deleteAll()
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDeleteAllReturns400WhenMissingUserId() :void
    {
        $controller = $this->createController() ;
        $result     = $controller->deleteAll( $this->createRequest() , new Response() , [] ) ;

        $this->assertSame( 400 , $result->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDeleteAllRevokesAllSessions() :void
    {
        $session       = new stdClass() ;
        $session->_key = 's1' ;

        $sessionsModel = $this->createDocumentsMock( listResult: [ $session ] ) ;
        $usersModel    = $this->createDocumentsMock( getResult: $this->userObject( 'zid-1' ) ) ;
        $zitadel       = $this->createZitadelClientMock() ;

        $controller = $this->createController( $sessionsModel , $usersModel , $zitadel ) ;
        $result     = $controller->deleteAll( $this->createRequest() , new Response() , [ 'id' => '42' ] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDeleteAllCutsRefreshChainViaLockUnlock() :void
    {
        $session       = new stdClass() ;
        $session->_key = 's1' ;

        $sessionsModel = $this->createDocumentsMock( listResult: [ $session ] ) ;
        $usersModel    = $this->createDocumentsMock( getResult: $this->userObject( 'zid-42' ) ) ;

        $zitadel = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'lockUser' , 'unlockUser' ])
            ->getMock() ;

        $ok = ZitadelOutput::success( 200 ) ;

        $zitadel->expects( $this->once() )
            ->method( 'lockUser' )
            ->with   ( 'zid-42'  )
            ->willReturn( $ok ) ;

        $zitadel->expects( $this->once() )
            ->method( 'unlockUser' )
            ->with   ( 'zid-42'    )
            ->willReturn( $ok ) ;

        $controller = $this->createController( $sessionsModel , $usersModel , $zitadel ) ;
        $result     = $controller->deleteAll( $this->createRequest() , new Response() , [ 'id' => '42' ] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    // =========================================================================
    // The real constructor
    // =========================================================================

    /**
     * The constructor wires the sessions model under both of its names, the users model and
     * the Zitadel client.
     */
    public function testTheConstructorWiresItsDependencies() :void
    {
        $sessions = $this->createDocumentsMock() ;
        $users    = $this->createDocumentsMock() ;
        $zitadel  = $this->createZitadelClientMock() ;

        $controller = $this->wiredController
        ([
            ModelParam::MODEL                         => $sessions ,
            UsersSessionsController::SESSIONS_MODEL   => $sessions ,
            UsersSessionsController::USERS_MODEL      => $users ,
            UsersSessionsController::ZITADEL_CLIENT   => $zitadel ,
        ]) ;

        $this->assertSame( $sessions , new ReflectionProperty( $controller , 'model'         )->getValue( $controller ) ) ;
        $this->assertSame( $sessions , new ReflectionProperty( $controller , 'sessionsModel' )->getValue( $controller ) ) ;
        $this->assertSame( $users    , new ReflectionProperty( $controller , 'usersModel'    )->getValue( $controller ) ) ;
        $this->assertSame( $zitadel  , new ReflectionProperty( $controller , 'zitadelClient' )->getValue( $controller ) ) ;
    }

    // =========================================================================
    // Failures
    // =========================================================================

    /**
     * A session that cannot be read answers 500 and is logged.
     */
    public function testDeleteAnswers500WhenTheSessionCannotBeRead() :void
    {
        $sessions = $this->createStub( Documents::class ) ;
        $sessions->method( 'get' )->willThrowException( new RuntimeException( 'read refused' ) ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController([ ModelParam::MODEL => $sessions ] , $logger ) ;

        $result = $controller->delete( $this->createRequest() , new Response() , [ Param::ID => '42' , 'sessionId' => 's1' ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $result->getStatusCode() ) ;
        $this->assertSame( 'Failed to revoke user session: read refused' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * When the tokens cannot be cut, the sessions are still answered revoked, and the failure
     * is logged.
     */
    public function testDeleteAllLogsWhenTheTokensCannotBeCut() :void
    {
        $session       = new stdClass() ;
        $session->_key = 's1' ;

        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController
        ([
            UsersSessionsController::SESSIONS_MODEL => $this->createDocumentsMock( listResult: [ $session ] ) ,
        ] , $logger ) ;

        $result = $controller->deleteAll( $this->createRequest() , new Response() , [ Param::ID => '42' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $result->getStatusCode() ) ;
        $this->assertStringContainsString
        (
            'UserTokensRevokerTrait reported a failure for user 42' ,
            $logger->lines[ array_key_last( $logger->lines ) ][ 'message' ]
        ) ;
    }

    /**
     * An unexpected failure of the revocation answers 500 and is logged.
     */
    public function testDeleteAllAnswers500OnAnUnexpectedFailure() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = new class( ControllerContainer::create([ LoggerInterface::class => $logger ]) ) extends UsersSessionsController
        {
            protected function revokeActiveSessions( string $userKey , ?string $excludeSessionKey = null , ?string $reason = null , bool $anonymize = false ) :int
            {
                throw new RuntimeException( 'revocation refused' ) ;
            }
        } ;

        $result = $controller->deleteAll( $this->createRequest() , new Response() , [ Param::ID => '42' ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $result->getStatusCode() ) ;
        $this->assertSame( 'Failed to revoke all user sessions: revocation refused' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    // =========================================================================
    // list()
    // =========================================================================

    public function testListAnswers400WithoutUserId() :void
    {
        $result = $this->wiredController( [] )->list( $this->createRequest() , new Response() , [] ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $result->getStatusCode() ) ;
    }

    /**
     * The listing is narrowed to the sessions of the user named in the path.
     */
    public function testListIsNarrowedToTheUser() :void
    {
        $captured = null ;

        $sessions = $this->getMockBuilder( Documents::class )
                         ->disableOriginalConstructor()
                         ->onlyMethods([ 'list' , 'foundRows' ])
                         ->getMock() ;

        $sessions->expects( $this->once() )->method( 'list' )->willReturnCallback
        (
            function( array $init ) use ( &$captured ) :array
            {
                $captured = $init ;
                return [ (object) [ Session::USER_ID => '42' ] ] ;
            }
        ) ;

        $sessions->method( 'foundRows' )->willReturn( 1 ) ;

        $controller = $this->wiredController([ ModelParam::MODEL => $sessions ]) ;
        $result     = $controller->list( $this->createRequest() , new Response() , [ Param::ID => '42' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $result->getStatusCode() ) ;
        $this->assertStringContainsString( '42' , json_encode( $captured[ Arango::FILTER ] ?? null ) ) ;
        $this->assertStringContainsString( Session::USER_ID , json_encode( $captured[ Arango::FILTER ] ?? null ) ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * A controller built through its real constructor.
     *
     * @param array<string, mixed>  $init   The initialization keys.
     * @param RecordingLogger|null $logger The logger the container hands over, if any.
     */
    private function wiredController( array $init , ?RecordingLogger $logger = null ) :UsersSessionsController
    {
        $entries = $logger !== null ? [ LoggerInterface::class => $logger ] : [] ;

        return new UsersSessionsController( ControllerContainer::create( $entries ) , $init ) ;
    }
}
