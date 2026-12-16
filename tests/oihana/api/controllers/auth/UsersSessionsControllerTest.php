<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\UsersSessionsController;
use oihana\arango\models\Documents;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\ZitadelClient;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;

use ReflectionException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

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
}
