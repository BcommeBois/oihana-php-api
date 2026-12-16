<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\MeSessionsController;
use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\arango\db\enums\AQL;
use oihana\enums\http\RequestAttribute;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\controllers\enums\ControllerParam;
use oihana\enums\HashAlgorithm;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\ZitadelClient;
use xyz\oihana\schema\auth\Session;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use ReflectionClass;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

/**
 * Tests for the MeSessionsController: delete and deleteAll.
 *
 * Note: list() delegates to DocumentsController which requires full DI initialization,
 * so we only test delete/deleteAll overrides here.
 */
#[CoversClass( MeSessionsController::class )]
#[AllowMockObjectsWithoutExpectations]
class MeSessionsControllerTest extends TestCase
{
    private function createController
    (
        ?Documents     $sessionsModel = null ,
        ?Documents     $usersModel    = null ,
        ?ZitadelClient $zitadelClient = null
    )
    :MeSessionsController
    {
        $ref        = new ReflectionClass( MeSessionsController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'model'         )->setValue( $controller , $sessionsModel ) ;
        $ref->getProperty( 'sessionsModel' )->setValue( $controller , $sessionsModel ) ;
        $ref->getProperty( 'usersModel'    )->setValue( $controller , $usersModel ) ;
        $ref->getProperty( 'zitadelClient' )->setValue( $controller , $zitadelClient ) ;
        $ref->getProperty( 'validator'     )->setValue( $controller , new Validator() ) ;

        return $controller ;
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

    /**
     * Builds the `user` row returned by `usersModel->get()` so the trait
     * can resolve the Zitadel identifier needed by the lock/unlock dance.
     */
    private function userObject( string $identifier = 'zid-1' ) :stdClass
    {
        $u             = new stdClass() ;
        $u->_key       = '42' ;
        $u->identifier = $identifier ;
        return $u ;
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

    private function createRequest( ?string $userId = null , ?string $bearer = null ) :\Psr\Http\Message\ServerRequestInterface
    {
        $factory = new ServerRequestFactory() ;
        $request = $factory->createServerRequest( 'DELETE' , '/' ) ;

        if( $userId )
        {
            $request = $request->withAttribute( RequestAttribute::USER_ID , $userId ) ;
        }

        if( $bearer )
        {
            $request = $request->withHeader( 'Authorization' , "Bearer $bearer" ) ;
        }

        return $request ;
    }

    // =========================================================================
    // delete()
    // =========================================================================

    public function testDeleteReturns401WhenNotAuthenticated() :void
    {
        $controller = $this->createController() ;
        $result     = $controller->delete( $this->createRequest() , new Response() , [ 'id' => 's1' ] ) ;

        $this->assertSame( 401 , $result->getStatusCode() ) ;
    }

    public function testDeleteReturns400WhenMissingSessionId() :void
    {
        $user       = new stdClass() ;
        $user->_key = '42' ;

        $usersModel = $this->createDocumentsMock( getResult: $user ) ;

        $controller = $this->createController( usersModel: $usersModel ) ;
        $result     = $controller->delete( $this->createRequest( 'zitadel-123' ) , new Response() , [] ) ;

        $this->assertSame( 400 , $result->getStatusCode() ) ;
    }

    public function testDeleteReturns403WhenNotOwner() :void
    {
        $user       = new stdClass() ;
        $user->_key = '42' ;

        $usersModel = $this->createDocumentsMock( getResult: $user ) ;

        $session         = new stdClass() ;
        $session->_key   = 's1' ;
        $session->userId = '99' ;

        $sessionsModel = $this->createDocumentsMock( getResult: $session ) ;

        $controller = $this->createController( $sessionsModel , $usersModel ) ;
        $result     = $controller->delete( $this->createRequest( 'zitadel-123' ) , new Response() , [ 'id' => 's1' ] ) ;

        $this->assertSame( 403 , $result->getStatusCode() ) ;
    }

    public function testDeleteRevokesOwnSession() :void
    {
        $user       = new stdClass() ;
        $user->_key = '42' ;

        $usersModel = $this->createDocumentsMock( getResult: $user ) ;

        $session         = new stdClass() ;
        $session->_key   = 's1' ;
        $session->userId = '42' ;

        $sessionsModel = $this->createDocumentsMock( getResult: $session ) ;

        $controller = $this->createController( $sessionsModel , $usersModel ) ;
        $result     = $controller->delete( $this->createRequest( 'zitadel-123' ) , new Response() , [ 'id' => 's1' ] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testDeleteDoesNotCutRefreshChain() :void
    {
        // Surgical revocation must NOT trigger lockUser / unlockUser —
        // the user's other devices keep their refresh tokens alive.
        $user       = new stdClass() ;
        $user->_key = '42' ;

        $usersModel = $this->createDocumentsMock( getResult: $user ) ;

        $session         = new stdClass() ;
        $session->_key   = 's1' ;
        $session->userId = '42' ;

        $sessionsModel = $this->createDocumentsMock( getResult: $session ) ;

        $zitadel = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'lockUser' , 'unlockUser' ])
            ->getMock() ;

        $zitadel->expects( $this->never() )->method( 'lockUser'   ) ;
        $zitadel->expects( $this->never() )->method( 'unlockUser' ) ;

        $controller = $this->createController( $sessionsModel , $usersModel , $zitadel ) ;
        $result     = $controller->delete( $this->createRequest( 'zitadel-123' ) , new Response() , [ 'id' => 's1' ] ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    // =========================================================================
    // deleteAll()
    // =========================================================================

    public function testDeleteAllReturns401WhenNotAuthenticated() :void
    {
        $controller = $this->createController() ;
        $result     = $controller->deleteAll( $this->createRequest() , new Response() ) ;

        $this->assertSame( 401 , $result->getStatusCode() ) ;
    }

    public function testDeleteAllRevokesAllOtherSessions() :void
    {
        $usersModel = $this->createDocumentsMock( getResult: $this->userObject( 'zid-42' ) ) ;

        $session1            = new stdClass() ;
        $session1->_key      = 's1' ;
        $session1->tokenHash = 'other-hash' ;

        $sessionsModel = $this->createDocumentsMock( listResult: [ $session1 ] ) ;
        $zitadel       = $this->createZitadelClientMock() ;

        $controller = $this->createController( $sessionsModel , $usersModel , $zitadel ) ;
        $result     = $controller->deleteAll( $this->createRequest( 'zitadel-123' , 'mytoken' ) , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testDeleteAllCutsRefreshChainViaLockUnlock() :void
    {
        // Option B trade-off : deleteAll on /me/sessions must invalidate
        // the refresh chain server-side, even though the originating
        // Arango row is excluded from the soft-delete. The user will be
        // logged out from the originating device at the next silent
        // refresh.
        $usersModel = $this->createDocumentsMock( getResult: $this->userObject( 'zid-42' ) ) ;

        $session            = new stdClass() ;
        $session->_key      = 's1' ;
        $session->tokenHash = 'other-hash' ;

        $sessionsModel = $this->createDocumentsMock( listResult: [ $session ] ) ;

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
        $result     = $controller->deleteAll( $this->createRequest( 'zitadel-123' , 'mytoken' ) , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    // =========================================================================
    // deleteCurrent()
    // =========================================================================

    public function testDeleteCurrentReturns401WhenNotAuthenticated() :void
    {
        $controller = $this->createController() ;
        $result     = $controller->deleteCurrent( $this->createRequest() , new Response() ) ;

        $this->assertSame( 401 , $result->getStatusCode() ) ;
    }

    public function testDeleteCurrentReturns404WhenNoSessionKeyResolvable() :void
    {
        // M2M-shaped call : authenticated `sub` is present but no Bearer
        // header and no ATTR_SESSION_KEY attribute → nothing to revoke.
        $user       = new stdClass() ;
        $user->_key = '42' ;

        $usersModel    = $this->createDocumentsMock( getResult: $user ) ;
        $sessionsModel = $this->createDocumentsMock( getResult: null ) ;

        $controller = $this->createController( $sessionsModel , $usersModel ) ;
        $result     = $controller->deleteCurrent( $this->createRequest( 'zitadel-123' ) , new Response() ) ;

        $this->assertSame( 404 , $result->getStatusCode() ) ;
    }

    public function testDeleteCurrentReturns404WhenSessionRowMissing() :void
    {
        // ATTR_SESSION_KEY is set (middleware vouched for it) but the row
        // has vanished between the middleware lookup and the controller
        // delegation (race / TTL eviction / DB hiccup). Surface a clean
        // 404 instead of soft-failing.
        $user       = new stdClass() ;
        $user->_key = '42' ;

        $usersModel    = $this->createDocumentsMock( getResult: $user ) ;
        $sessionsModel = $this->createDocumentsMock( getResult: null ) ;

        $controller = $this->createController( $sessionsModel , $usersModel ) ;

        $request = $this->createRequest( 'zitadel-123' )
            ->withAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY , 's-vanished' ) ;

        $result = $controller->deleteCurrent( $request , new Response() ) ;

        $this->assertSame( 404 , $result->getStatusCode() ) ;
    }

    public function testDeleteCurrentRevokesUsingSessionKeyAttribute() :void
    {
        // Happy path : the middleware posted ATTR_SESSION_KEY, the row
        // exists, we soft-delete it.
        $user       = new stdClass() ;
        $user->_key = '42' ;

        $usersModel = $this->createDocumentsMock( getResult: $user ) ;

        $session         = new stdClass() ;
        $session->_key   = 's-current' ;
        $session->userId = '42' ;
        $session->id     = 'zitadel-sid-abc' ;

        $sessionsModel = $this->createDocumentsMock( getResult: $session ) ;

        $controller = $this->createController( $sessionsModel , $usersModel ) ;

        $request = $this->createRequest( 'zitadel-123' )
            ->withAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY , 's-current' ) ;

        $result = $controller->deleteCurrent( $request , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testDeleteCurrentDoesNotCutRefreshChain() :void
    {
        // Voluntary logout terminates only the current session — it must
        // NOT invoke lockUser/unlockUser, otherwise the user's other
        // devices would lose their refresh tokens.
        $user       = new stdClass() ;
        $user->_key = '42' ;

        $usersModel = $this->createDocumentsMock( getResult: $user ) ;

        $session         = new stdClass() ;
        $session->_key   = 's-current' ;
        $session->userId = '42' ;
        $session->id     = 'zitadel-sid-abc' ;

        $sessionsModel = $this->createDocumentsMock( getResult: $session ) ;

        $zitadel = $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'lockUser' , 'unlockUser' ])
            ->getMock() ;

        $zitadel->expects( $this->never() )->method( 'lockUser'   ) ;
        $zitadel->expects( $this->never() )->method( 'unlockUser' ) ;

        $controller = $this->createController( $sessionsModel , $usersModel , $zitadel ) ;

        $request = $this->createRequest( 'zitadel-123' )
            ->withAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY , 's-current' ) ;

        $result = $controller->deleteCurrent( $request , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    public function testDeleteCurrentFallsBackToTokenHashWhenAttributeMissing() :void
    {
        // Tests + custom middleware chains where ATTR_SESSION_KEY is not
        // populated by the upstream chain : the controller falls back to
        // a tokenHash lookup. The Bearer header carries the token, the
        // mocked sessionsModel returns the matching row on `get`.
        $user       = new stdClass() ;
        $user->_key = '42' ;

        $usersModel = $this->createDocumentsMock( getResult: $user ) ;

        $session         = new stdClass() ;
        $session->_key   = 's-current' ;
        $session->userId = '42' ;
        $session->id     = null ;

        $sessionsModel = $this->createDocumentsMock( getResult: $session ) ;

        $controller = $this->createController( $sessionsModel , $usersModel ) ;
        $result     = $controller->deleteCurrent( $this->createRequest( 'zitadel-123' , 'mytoken' ) , new Response() ) ;

        $this->assertSame( 200 , $result->getStatusCode() ) ;
    }

    // =========================================================================
    // injectCurrentFilterCondition()
    // =========================================================================

    /**
     * Invokes the protected `injectCurrentFilterCondition()` method via
     * reflection. `$init` is passed by reference in the real signature so we
     * use `invokeArgs()` with an explicit reference slot.
     *
     * @param array<string, mixed> $init
     * @return array<string, mixed> The mutated init array.
     */
    private function invokeInject( MeSessionsController $controller , ?\Psr\Http\Message\ServerRequestInterface $request , array $init = [] ) :array
    {
        $method = new \ReflectionMethod( MeSessionsController::class , 'injectCurrentFilterCondition' ) ;
        $args   = [ $request , &$init ] ;
        $method->invokeArgs( $controller , $args ) ;

        return $init ;
    }

    private function encodeFilter( array $filter ) :string
    {
        return json_encode( $filter , JSON_THROW_ON_ERROR ) ;
    }

    private function createRequestWithFilter( string $filter , ?string $bearer = 'mytoken' ) :\Psr\Http\Message\ServerRequestInterface
    {
        $factory = new ServerRequestFactory() ;
        $request = $factory->createServerRequest( 'GET' , '/me/sessions' )
            ->withQueryParams([ ControllerParam::FILTER => $filter ]) ;

        if( $bearer )
        {
            $request = $request->withHeader( 'Authorization' , "Bearer $bearer" ) ;
        }

        return $request ;
    }

    public function testInjectCurrentFilterIsNoOpWhenNoFilter() :void
    {
        $controller = $this->createController() ;
        $request    = ( new ServerRequestFactory() )->createServerRequest( 'GET' , '/me/sessions' ) ;

        $init = $this->invokeInject( $controller , $request ) ;

        $this->assertArrayNotHasKey( AQL::CONDITIONS , $init ) ;
        $this->assertArrayNotHasKey( AQL::BINDS      , $init ) ;
    }

    public function testInjectCurrentFilterIsNoOpWhenFilterIsNotCurrent() :void
    {
        $controller = $this->createController() ;
        $filter     = $this->encodeFilter([ FilterParam::KEY => 'active' , FilterParam::VAL => true ]) ;
        $request    = $this->createRequestWithFilter( $filter ) ;

        $init = $this->invokeInject( $controller , $request ) ;

        $this->assertArrayNotHasKey( AQL::CONDITIONS , $init ) ;
        $this->assertArrayNotHasKey( AQL::BINDS      , $init ) ;
    }

    public function testInjectCurrentFilterTrueEmitsTokenHashEqualityCondition() :void
    {
        $controller   = $this->createController() ;
        $expectedHash = hash( HashAlgorithm::SHA256 , 'mytoken' ) ;

        $filter  = $this->encodeFilter([ FilterParam::KEY => Session::CURRENT , FilterParam::VAL => true ]) ;
        $request = $this->createRequestWithFilter( $filter ) ;

        $init = $this->invokeInject( $controller , $request ) ;

        $this->assertSame( [ 'doc.tokenHash == @meSessionsCurrentHash' ] , $init[ AQL::CONDITIONS ] ) ;
        $this->assertSame( $expectedHash , $init[ AQL::BINDS ][ 'meSessionsCurrentHash' ] ) ;
    }

    public function testInjectCurrentFilterFalseEmitsTokenHashInequalityCondition() :void
    {
        $controller   = $this->createController() ;
        $expectedHash = hash( HashAlgorithm::SHA256 , 'mytoken' ) ;

        $filter  = $this->encodeFilter([ FilterParam::KEY => Session::CURRENT , FilterParam::VAL => false ]) ;
        $request = $this->createRequestWithFilter( $filter ) ;

        $init = $this->invokeInject( $controller , $request ) ;

        $this->assertSame( [ 'doc.tokenHash != @meSessionsCurrentHash' ] , $init[ AQL::CONDITIONS ] ) ;
        $this->assertSame( $expectedHash , $init[ AQL::BINDS ][ 'meSessionsCurrentHash' ] ) ;
    }

    public function testInjectCurrentFilterWithoutHashIsSilentNoop() :void
    {
        // CheckJwtAuthentication normally guarantees a resolvable token at
        // this point; defensive branch drops the clause silently, fallback
        // to every session of the user.
        $controller = $this->createController() ;
        $filter     = $this->encodeFilter([ FilterParam::KEY => Session::CURRENT , FilterParam::VAL => true ]) ;
        $request    = $this->createRequestWithFilter( $filter , bearer: null ) ;

        $init = $this->invokeInject( $controller , $request ) ;

        $this->assertArrayNotHasKey( AQL::CONDITIONS , $init ) ;
        $this->assertArrayNotHasKey( AQL::BINDS      , $init ) ;
    }

    public function testInjectCurrentFilterMixedClausesKeepsRequestIntactAndInjectsTokenHash() :void
    {
        // The new contract: the request is never mutated, so the raw
        // `?filter=` in the response `url` still reflects what the client
        // sent (including `current:...`). The no-op handler registered in
        // the sessions DI handles the virtual `current` key downstream.
        $controller   = $this->createController() ;
        $expectedHash = hash( HashAlgorithm::SHA256 , 'mytoken' ) ;

        $filter = $this->encodeFilter
        ([
            [ FilterParam::KEY => 'active'          , FilterParam::VAL => true  ] ,
            [ FilterParam::KEY => Session::CURRENT  , FilterParam::VAL => false ] ,
        ]) ;

        $request = $this->createRequestWithFilter( $filter ) ;

        $init = $this->invokeInject( $controller , $request ) ;

        // Request query params must be untouched — `current` survives in the URL
        $this->assertSame( $filter , $request->getQueryParams()[ ControllerParam::FILTER ] ) ;

        $this->assertSame( [ 'doc.tokenHash != @meSessionsCurrentHash' ] , $init[ AQL::CONDITIONS ] ) ;
        $this->assertSame( $expectedHash , $init[ AQL::BINDS ][ 'meSessionsCurrentHash' ] ) ;
    }

    public function testInjectCurrentFilterIgnoresInvalidJson() :void
    {
        $controller = $this->createController() ;
        $request    = $this->createRequestWithFilter( 'not-json' ) ;

        $init = $this->invokeInject( $controller , $request ) ;

        $this->assertSame( 'not-json' , $request->getQueryParams()[ ControllerParam::FILTER ] ) ;
        $this->assertArrayNotHasKey( AQL::CONDITIONS , $init ) ;
    }
}
