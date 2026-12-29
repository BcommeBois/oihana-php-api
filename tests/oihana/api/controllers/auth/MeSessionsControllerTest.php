<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\MeSessionsController;
use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\enums\http\RequestAttribute;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\controllers\enums\ControllerParam;
use oihana\enums\HashAlgorithm;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\enums\Param;
use oihana\models\enums\ModelParam;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\ZitadelClient;
use xyz\oihana\schema\auth\Session;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;

use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\middlewares\RecordingLogger;

/**
 * The sessions of the caller : they are listed, closed one by one or all at once, and the current one is told apart.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( MeSessionsController::class )]
#[AllowMockObjectsWithoutExpectations]
class MeSessionsControllerTest extends TestCase
{
    /**
     * A controller built without its constructor, with the given services.
     *
     * @param Documents|null     $sessionsModel The model of the sessions.
     * @param Documents|null     $usersModel    The model of the users.
     * @param ZitadelClient|null $zitadelClient The client of the identity provider.
     *
     * @return MeSessionsController
     */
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

    /**
     * A client of the identity provider that accepts to lock and unlock a user.
     *
     * @return ZitadelClient
     */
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
     *
     * @param string $identifier The identifier of the user at the identity provider.
     *
     * @return stdClass
     */
    private function userObject( string $identifier = 'zid-1' ) :stdClass
    {
        $u             = new stdClass() ;
        $u->_key       = '42' ;
        $u->identifier = $identifier ;
        return $u ;
    }

    /**
     * A model that answers the given documents, and accepts every update.
     *
     * @param object|null        $getResult  The document a read answers.
     * @param array<object>|null $listResult The documents a list answers, none when null.
     *
     * @return Documents
     */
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

    /**
     * A request, and who it comes from.
     *
     * @param string|null $userId The identifier of the caller, null when nobody is signed in.
     * @param string|null $bearer The access token of the request, if any.
     *
     * @return \Psr\Http\Message\ServerRequestInterface
     */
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
     * @param MeSessionsController                          $controller The controller.
     * @param \Psr\Http\Message\ServerRequestInterface|null $request    The request.
     * @param array<string, mixed>                          $init       The options given to the model.
     *
     * @return array<string, mixed> The mutated init array.
     */
    private function invokeInject( MeSessionsController $controller , ?\Psr\Http\Message\ServerRequestInterface $request , array $init = [] ) :array
    {
        $method = new \ReflectionMethod( MeSessionsController::class , 'injectCurrentFilterCondition' ) ;
        $args   = [ $request , &$init ] ;
        $method->invokeArgs( $controller , $args ) ;

        return $init ;
    }

    /**
     * Writes a filter as the address holds it.
     *
     * @param array<mixed> $filter The filter.
     *
     * @return string
     */
    private function encodeFilter( array $filter ) :string
    {
        return json_encode( $filter , JSON_THROW_ON_ERROR ) ;
    }

    /**
     * A request whose address holds a filter.
     *
     * @param string      $filter The filter, as the address holds it.
     * @param string|null $bearer The access token of the request, if any.
     *
     * @return \Psr\Http\Message\ServerRequestInterface
     */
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

    public function testInjectCurrentFilterIsNoOpWithoutRequest() :void
    {
        $init = $this->invokeInject( $this->createController() , null ) ;

        $this->assertSame( [] , $init ) ;
    }

    /**
     * A filter that is valid JSON but not an object nor a list — a bare string — is ignored.
     */
    public function testInjectCurrentFilterIgnoresAScalarJson() :void
    {
        $init = $this->invokeInject( $this->createController() , $this->createRequestWithFilter( '"current"' ) ) ;

        $this->assertArrayNotHasKey( AQL::CONDITIONS , $init ) ;
    }

    // =========================================================================
    // The real constructor
    // =========================================================================

    /**
     * The constructor wires the users model, the sessions model and the client.
     */
    public function testTheConstructorWiresItsDependencies() :void
    {
        $sessions = $this->createDocumentsMock() ;
        $users    = $this->createDocumentsMock() ;
        $zitadel  = $this->createZitadelClientMock() ;

        $controller = $this->wiredController
        ([
            ModelParam::MODEL                     => $sessions ,
            MeSessionsController::SESSIONS_MODEL  => $sessions ,
            MeSessionsController::USERS_MODEL     => $users ,
            MeSessionsController::ZITADEL_CLIENT  => $zitadel ,
        ]) ;

        $this->assertSame( $sessions , new ReflectionProperty( $controller , 'sessionsModel' )->getValue( $controller ) ) ;
        $this->assertSame( $users    , new ReflectionProperty( $controller , 'usersModel'    )->getValue( $controller ) ) ;
        $this->assertSame( $zitadel  , new ReflectionProperty( $controller , 'zitadelClient' )->getValue( $controller ) ) ;
    }

    // =========================================================================
    // delete() — the remaining branches
    // =========================================================================

    public function testDeleteReturns404WhenTheUserIsUnknown() :void
    {
        $controller = $this->createController( usersModel: $this->createDocumentsMock() ) ;
        $result     = $controller->delete( $this->createRequest( 'zitadel-123' ) , new Response() , [ Param::ID => 's1' ] ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $result->getStatusCode() ) ;
    }

    public function testDeleteReturns404WhenTheSessionIsUnknown() :void
    {
        $controller = $this->createController
        (
            sessionsModel : $this->createDocumentsMock() ,
            usersModel    : $this->createDocumentsMock( getResult: $this->userObject() )
        ) ;

        $result = $controller->delete( $this->createRequest( 'zitadel-123' ) , new Response() , [ Param::ID => 's1' ] ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $result->getStatusCode() ) ;
    }

    /**
     * A session that cannot be read answers 500 and is logged.
     */
    public function testDeleteAnswers500WhenTheSessionCannotBeRead() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController
        (
            [
                ModelParam::MODEL                 => $this->failingModel() ,
                MeSessionsController::USERS_MODEL => $this->createDocumentsMock( getResult: $this->userObject() ) ,
            ] ,
            $logger
        ) ;

        $result = $controller->delete( $this->createRequest( 'zitadel-123' ) , new Response() , [ Param::ID => 's1' ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $result->getStatusCode() ) ;
        $this->assertSame( 'Failed to revoke session: read refused' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    // =========================================================================
    // deleteAll() — the remaining branches
    // =========================================================================

    public function testDeleteAllReturns404WhenTheUserIsUnknown() :void
    {
        $controller = $this->createController( usersModel: $this->createDocumentsMock() ) ;
        $result     = $controller->deleteAll( $this->createRequest( 'zitadel-123' ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $result->getStatusCode() ) ;
    }

    /**
     * The session named by the JWT middleware is kept ; and when the tokens cannot be cut,
     * the revocation is still answered and the failure logged.
     */
    public function testDeleteAllKeepsTheSessionOfTheRequestAndLogsAFailedCut() :void
    {
        $updated  = [] ;
        $sessions = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' , 'update' ])->getMock() ;
        $sessions->method( 'list' )->willReturn([ (object) [ Schema::_KEY => 's1' ] , (object) [ Schema::_KEY => 's2' ] ]) ;
        $sessions->method( 'update' )->willReturnCallback
        (
            function( array $init ) use ( &$updated ) :object
            {
                $updated[] = $init[ Arango::VALUE ] ;
                return new stdClass() ;
            }
        ) ;

        $users = $this->createStub( Documents::class ) ;
        $users->method( 'get'    )->willReturn( $this->userObject() ) ;
        $users->method( 'update' )->willThrowException( new RuntimeException( 'write refused' ) ) ;

        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController
        (
            [
                MeSessionsController::SESSIONS_MODEL => $sessions ,
                MeSessionsController::USERS_MODEL    => $users ,
            ] ,
            $logger
        ) ;

        $request = $this->createRequest( 'zitadel-123' )->withAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY , 's1' ) ;
        $result  = $controller->deleteAll( $request , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $result->getStatusCode() ) ;
        $this->assertSame( [ 's2' ] , $updated , 'The session of the request must be kept.' ) ;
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
        $controller = new class
        (
            ControllerContainer::create([ LoggerInterface::class => $logger ]) ,
            [ MeSessionsController::USERS_MODEL => $this->createDocumentsMock( getResult: $this->userObject() ) ]
        )
        extends MeSessionsController
        {
            protected function revokeActiveSessions( string $userKey , ?string $excludeSessionKey = null , ?string $reason = null , bool $anonymize = false ) :int
            {
                throw new RuntimeException( 'revocation refused' ) ;
            }
        } ;

        $result = $controller->deleteAll( $this->createRequest( 'zitadel-123' ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $result->getStatusCode() ) ;
        $this->assertSame( 'Failed to revoke all sessions: revocation refused' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    // =========================================================================
    // deleteCurrent() — the remaining branches
    // =========================================================================

    /**
     * A current session that cannot be read answers 500 and is logged.
     */
    public function testDeleteCurrentAnswers500WhenTheSessionCannotBeRead() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController( [ ModelParam::MODEL => $this->failingModel() ] , $logger ) ;

        $request = $this->createRequest( 'zitadel-123' )->withAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY , 's1' ) ;
        $result  = $controller->deleteCurrent( $request , new Response() ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $result->getStatusCode() ) ;
        $this->assertSame( 'Failed to revoke current session: read refused' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * When the session of the token cannot be looked up, the failure is logged and there is
     * no current session to revoke.
     */
    public function testDeleteCurrentAnswers404WhenTheTokenLookupFails() :void
    {
        $logger     = new RecordingLogger() ;
        $controller = $this->wiredController( [ ModelParam::MODEL => $this->failingModel() ] , $logger ) ;

        $result = $controller->deleteCurrent( $this->createRequest( 'zitadel-123' , 'mytoken' ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $result->getStatusCode() ) ;
        $this->assertSame( 'Failed to resolve current session key: read refused' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    /**
     * Without a request there is no token, hence no hash — a guard no route reaches, every
     * route answering 401 first, so it is called directly.
     */
    public function testNoRequestHasNoTokenHash() :void
    {
        $controller = $this->createController() ;

        $this->assertNull( new ReflectionMethod( $controller , 'getCurrentTokenHash' )->invoke( $controller , null ) ) ;
    }

    // =========================================================================
    // list()
    // =========================================================================

    public function testListReturns401WhenNotAuthenticated() :void
    {
        $result = $this->wiredController( [] )->list( $this->createRequest() , new Response() ) ;

        $this->assertSame( HttpStatusCode::UNAUTHORIZED , $result->getStatusCode() ) ;
    }

    public function testListReturns404WhenTheUserIsUnknown() :void
    {
        $controller = $this->wiredController([ MeSessionsController::USERS_MODEL => $this->createDocumentsMock() ]) ;
        $result     = $controller->list( $this->createRequest( 'zitadel-123' ) , new Response() ) ;

        $this->assertSame( HttpStatusCode::NOT_FOUND , $result->getStatusCode() ) ;
    }

    /**
     * The listing is narrowed to the sessions of the caller, and the session of the request is flagged as the current one :
     * the rows do not have to hold the hash of the token.
     */
    public function testListIsNarrowedToTheCallerAndFlagsTheCurrentSession() :void
    {
        $captured = null ;
        $sessions = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' , 'foundRows' , 'get' ])->getMock() ;
        $sessions->expects( $this->never() )->method( 'get' ) ;
        $sessions->expects( $this->once() )->method( 'list' )->willReturnCallback
        (
            function( array $init ) use ( &$captured ) :array
            {
                $captured = $init ;

                return
                [
                    (object) [ Schema::_KEY => 's1' ] ,
                    (object) [ Schema::_KEY => 's2' ] ,
                ] ;
            }
        ) ;

        $sessions->method( 'foundRows' )->willReturn( 2 ) ;

        $controller = $this->wiredController
        ([
            ModelParam::MODEL                 => $sessions ,
            MeSessionsController::USERS_MODEL => $this->createDocumentsMock( getResult: $this->userObject() ) ,
        ]) ;

        $request = $this->createRequest( 'zitadel-123' , 'mytoken' )->withAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY , 's1' ) ;
        $result  = $controller->list( $request , new Response() ) ;

        $this->assertSame( HttpStatusCode::OK , $result->getStatusCode() ) ;
        $this->assertStringContainsString( Session::USER_ID , json_encode( $captured[ Arango::FILTER ] ?? null ) ) ;

        $documents = json_decode( (string) $result->getBody() , true )[ Output::RESULT ] ?? [] ;

        $this->assertSame( [ true , false ] , array_column( $documents , Session::CURRENT ) ) ;
    }

    /**
     * When the middleware did not tell the session, it is looked for once by the hash of the token.
     */
    public function testListLooksForTheCurrentSessionByItsTokenOtherwise() :void
    {
        $asked    = [] ;
        $sessions = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'list' , 'foundRows' , 'get' ])->getMock() ;

        $sessions->method( 'foundRows' )->willReturn( 2 ) ;
        $sessions->method( 'list' )->willReturn([ (object) [ Schema::_KEY => 's1' ] , (object) [ Schema::_KEY => 's2' ] ]) ;
        $sessions->method( 'get'  )->willReturnCallback
        (
            function( array $init ) use ( &$asked ) :object
            {
                $asked[] = [ $init[ Arango::KEY ] ?? null , $init[ Arango::VALUE ] ?? null ] ;
                return (object) [ Schema::_KEY => 's2' ] ;
            }
        ) ;

        $controller = $this->wiredController
        ([
            ModelParam::MODEL                 => $sessions ,
            MeSessionsController::USERS_MODEL => $this->createDocumentsMock( getResult: $this->userObject() ) ,
        ]) ;

        $result    = $controller->list( $this->createRequest( 'zitadel-123' , 'mytoken' ) , new Response() ) ;
        $documents = json_decode( (string) $result->getBody() , true )[ Output::RESULT ] ?? [] ;

        $this->assertSame( [ false , true ] , array_column( $documents , Session::CURRENT ) ) ;
        $this->assertSame( [ [ Session::TOKEN_HASH , hash( HashAlgorithm::SHA256 , 'mytoken' ) ] ] , $asked ) ;
    }

    // =========================================================================
    // Helpers of the real constructor
    // =========================================================================

    /**
     * A model whose read fails.
     *
     * @return Documents
     */
    private function failingModel() :Documents
    {
        $model = $this->createStub( Documents::class ) ;
        $model->method( 'get' )->willThrowException( new RuntimeException( 'read refused' ) ) ;

        return $model ;
    }

    /**
     * A controller built through its real constructor.
     *
     * @param array<string, mixed>  $init   The initialization keys.
     * @param RecordingLogger|null $logger The logger the container hands over, if any.
     *
     * @return MeSessionsController
     */
    private function wiredController( array $init , ?RecordingLogger $logger = null ) :MeSessionsController
    {
        $entries = $logger !== null ? [ LoggerInterface::class => $logger ] : [] ;

        return new MeSessionsController( ControllerContainer::create( $entries ) , $init ) ;
    }
}
