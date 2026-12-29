<?php

namespace tests\oihana\api\middlewares ;

use Closure ;
use ReflectionClass ;
use RuntimeException ;
use stdClass ;
use Throwable ;

use Firebase\JWT\JWT ;
use Firebase\JWT\Key ;

use GuzzleHttp\Client ;
use GuzzleHttp\Handler\MockHandler ;
use GuzzleHttp\HandlerStack ;
use GuzzleHttp\Psr7\Response as GuzzleResponse ;

use oihana\api\auth\CurrentCaller ;
use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\enums\ApiHeader ;
use oihana\api\enums\ApiReason ;
use oihana\api\middlewares\CheckJwtAuthentication ;
use oihana\api\middlewares\ClientIp ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\auth\jwt\IdTokenValidator ;
use oihana\auth\jwt\JwksKeyFetcher ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\RequestAttribute ;
use oihana\enums\Output ;
use oihana\zitadel\enums\ZitadelCookie ;
use oihana\zitadel\OAuthClientResolver ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;
use Psr\Log\LogLevel ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\auth\Service ;
use xyz\oihana\schema\auth\Session ;
use xyz\oihana\schema\auth\User ;
use xyz\oihana\schema\constants\SessionRevocationReason ;
use xyz\oihana\schema\constants\UserStatus ;

/**
 * The whole path of a request through the middleware, from the token it carries
 * to what the next handler receives.
 *
 * The other essays of the middleware take its parts one by one — the decoding,
 * the checks of a service, the cutoff, the lazy session. Here a request goes
 * through `process()` : a real token, signed with a key pair generated for the
 * run, and the models of Arango answered by stand-ins. What is read is what the
 * caller would read — the status, the reason — and what the next handler is
 * given : who the caller is, how they signed in, which session they hold.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass( CheckJwtAuthentication::class )]
final class CheckJwtAuthenticationProcessTest extends TestCase
{
    /**
     * The algorithm the tokens are signed with.
     */
    private const string ALGORITHM = 'RS256' ;

    /**
     * The identity provider.
     */
    private const string ISSUER = 'https://auth.example.test' ;

    /**
     * The identifier of the key the tokens are signed with.
     */
    private const string KEY_ID = 'key-1' ;

    /**
     * The identifier of the caller at the identity provider.
     */
    private const string SUB = 'account-1' ;

    /**
     * The private and the public key the tokens are signed with.
     *
     * @var array{private:string,public:string}
     */
    private static array $pair = [ 'private' => '' , 'public' => '' ] ;

    /**
     * The lines the middleware logged.
     */
    private RecordingLogger $logger ;

    /**
     * The request the next handler received, or null when the middleware answered.
     */
    private ?ServerRequestInterface $reached = null ;

    /**
     * Makes the pair of keys the tokens are signed with.
     *
     * @return void
     */
    public static function setUpBeforeClass() :void
    {
        $resource = openssl_pkey_new([ 'private_key_bits' => 2048 , 'private_key_type' => OPENSSL_KEYTYPE_RSA ]) ;

        self::assertNotFalse( $resource , 'openssl could not generate a key pair' ) ;

        openssl_pkey_export( $resource , $private ) ;

        $details = openssl_pkey_get_details( $resource ) ;

        self::assertIsArray( $details ) ;

        self::$pair = [ 'private' => (string) $private , 'public' => (string) $details[ 'key' ] ] ;
    }

    /**
     * Starts each test with an empty log, and no request received.
     *
     * @return void
     */
    protected function setUp() :void
    {
        $this->logger  = new RecordingLogger() ;
        $this->reached = null ;
    }

    // ------------------------------------------------------------------
    // The constructor
    // ------------------------------------------------------------------

    public function testTheConstructorReadsItsSettingsAndItsServices() :void
    {
        $fetcher = $this->fetcher() ;
        $call    = new ServiceCall() ;
        $caller  = new CurrentCaller() ;

        $middleware = new CheckJwtAuthentication
        (
            ControllerContainer::create( [ 'caller' => $caller , 'jwks' => $fetcher , 'service.call' => $call ] ) ,
            [
                CheckJwtAuthentication::ISSUER           => self::ISSUER ,
                CheckJwtAuthentication::AUDIENCE         => 'project-1' ,
                CheckJwtAuthentication::CLIENT_ID        => 'client-1' ,
                CheckJwtAuthentication::COOKIE_OPTIONS   => [ 'secure' => true ] ,
                CheckJwtAuthentication::CURRENT_CALLER   => 'caller' ,
                CheckJwtAuthentication::SESSION_DURATION => '3600' ,
                CheckJwtAuthentication::FETCHER          => 'jwks' ,
                CheckJwtAuthentication::SERVICE_CALL     => 'service.call' ,
            ]
        ) ;

        $this->assertSame( self::ISSUER        , $this->read( $middleware , 'expectedIssuer'   ) ) ;
        $this->assertSame( 'project-1'         , $this->read( $middleware , 'expectedAudience' ) ) ;
        $this->assertSame( 'client-1'          , $this->read( $middleware , 'clientId'         ) ) ;
        $this->assertSame( [ 'secure' => true ] , $this->read( $middleware , 'cookieOptions'    ) ) ;
        $this->assertSame( 3600                , $this->read( $middleware , 'sessionDuration'  ) ) ;
        $this->assertSame( $caller             , $this->read( $middleware , 'caller'           ) ) ;
        $this->assertSame( $fetcher            , $this->read( $middleware , 'fetcher'          ) ) ;
        $this->assertSame( $call               , $this->read( $middleware , 'serviceCall'      ) ) ;
        $this->assertNull( $this->read( $middleware , 'idTokenValidator'    ) ) ;
        $this->assertNull( $this->read( $middleware , 'oauthClientResolver' ) ) ;
    }

    public function testWithoutSettingsTheConstructorKeepsItsDefaults() :void
    {
        $middleware = new CheckJwtAuthentication( ControllerContainer::create() , [ CheckJwtAuthentication::CURRENT_CALLER => 'missing' , CheckJwtAuthentication::SERVICE_CALL => 'missing' ] ) ;

        $this->assertSame( ''      , $this->read( $middleware , 'expectedIssuer'  ) ) ;
        $this->assertSame( 2592000 , $this->read( $middleware , 'sessionDuration' ) ) ;
        $this->assertNull( $this->read( $middleware , 'caller'      ) ) ;
        $this->assertNull( $this->read( $middleware , 'fetcher'     ) ) ;
        $this->assertNull( $this->read( $middleware , 'serviceCall' ) ) ;
    }

    // ------------------------------------------------------------------
    // Before the token is read
    // ------------------------------------------------------------------

    public function testWithoutAuthenticationEveryRequestGoesThrough() :void
    {
        $response = $this->middleware( [ 'authEnabled' => false ] )->process( $this->request() , $this->handler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertNotNull( $this->reached ) ;
    }

    public function testARequestWithoutATokenIsTurnedDown() :void
    {
        $response = $this->middleware()->process( $this->request() , $this->handler() ) ;

        $this->assertRefused( $response , 401 , ApiReason::SESSION_EXPIRED ) ;
    }

    public function testWithoutAKeyFetcherNoTokenCanBeChecked() :void
    {
        $response = $this->middleware( [ 'fetcher' => null ] )->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertSame( 500 , $response->getStatusCode() ) ;
        $this->assertNull( $this->reached ) ;
    }

    // ------------------------------------------------------------------
    // The claims of the token
    // ------------------------------------------------------------------

    public function testATokenOfAnotherIssuerIsTurnedDown() :void
    {
        $response = $this->middleware()->process( $this->request( $this->token( [ 'iss' => 'https://other.example.test' ] ) ) , $this->handler() ) ;

        $this->assertRefused( $response , 401 , ApiReason::SESSION_EXPIRED ) ;
        $this->assertLogged( LogLevel::WARNING , 'JWT issuer mismatch' ) ;
    }

    public function testATokenForAnotherAudienceIsTurnedDown() :void
    {
        $middleware = $this->middleware( [ 'expectedAudience' => 'project-1' ] ) ;

        $response = $middleware->process( $this->request( $this->token( [ 'aud' => [ 'project-2' ] ] ) ) , $this->handler() ) ;

        $this->assertRefused( $response , 401 , ApiReason::SESSION_EXPIRED ) ;
        $this->assertLogged( LogLevel::WARNING , 'JWT audience mismatch' ) ;
    }

    public function testATokenForTheAudienceGoesThroughEvenAsASingleValue() :void
    {
        $middleware = $this->middleware( [ 'expectedAudience' => 'project-1' ] ) ;

        $response = $middleware->process( $this->request( $this->token( [ 'aud' => 'project-1' ] ) ) , $this->handler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( self::SUB , $this->reached?->getAttribute( RequestAttribute::USER_ID ) ) ;
        $this->assertSame( CheckJwtAuthentication::AUTH_TYPE_PKCE , $this->reached?->getAttribute( CheckJwtAuthentication::ATTR_AUTH_TYPE ) ) ;
        $this->assertNull( $this->reached?->getAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY ) ) ;
    }

    // ------------------------------------------------------------------
    // The record of who is connected
    // ------------------------------------------------------------------

    public function testAnAcceptedTokenTellsWhoIsConnected() :void
    {
        $caller = new CurrentCaller() ;

        $this->middleware( [ 'caller' => $caller ] )->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertSame( self::SUB , $caller->identifier ) ;
        $this->assertSame( self::SUB , $this->reached?->getAttribute( RequestAttribute::USER_ID ) ) ;
    }

    public function testAServiceIsConnectedUnderItsOwnName() :void
    {
        $caller   = new CurrentCaller() ;
        $services = $this->model( [ 'get' => $this->service() , 'update' => null ] ) ;

        $this->middleware( [ 'caller' => $caller , 'servicesModel' => $services ] )->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertSame( 'service:1001' , $caller->identifier ) ;
    }

    public function testATokenTurnedDownConnectsNobody() :void
    {
        $caller = new CurrentCaller() ;

        $this->middleware( [ 'caller' => $caller ] )->process( $this->request( $this->token( [ 'iss' => 'https://other.example.test' ] ) ) , $this->handler() ) ;

        $this->assertNull( $this->reached ) ;
        $this->assertNull( $caller->identifier ) ;
    }

    // ------------------------------------------------------------------
    // A service (M2M)
    // ------------------------------------------------------------------

    public function testAServiceGoesThroughUnderItsOwnNameAndIsSeen() :void
    {
        $updates  = [] ;
        $services = $this->model( [ 'get' => $this->service( owner : '42' ) , 'update' => $this->capture( $updates ) ] ) ;
        $users    = $this->model( [ 'get' => $this->user( UserStatus::ACTIVE ) ] ) ;

        $middleware = $this->middleware( [ 'servicesModel' => $services , 'usersModel' => $users , 'sessionsModel' => $this->model( [ 'get' => new RuntimeException( 'never read' ) ] ) ] ) ;

        $request  = $this->request( $this->token() )->withAttribute( ClientIp::ATTRIBUTE , '192.0.2.8' ) ;
        $response = $middleware->process( $request , $this->handler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( 'service:1001' , $this->reached?->getAttribute( RequestAttribute::USER_ID ) ) ;
        $this->assertSame( CheckJwtAuthentication::AUTH_TYPE_M2M , $this->reached?->getAttribute( CheckJwtAuthentication::ATTR_AUTH_TYPE ) ) ;
        $this->assertNull( $this->reached?->getAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY ) , 'a service holds no session' ) ;

        $this->assertCount( 1 , $updates ) ;
        $this->assertSame( '1001' , $updates[ 0 ][ 'value' ] ) ;
        $this->assertSame( '192.0.2.8' , $updates[ 0 ][ 'doc' ][ Service::LAST_SEEN_IP ] ?? null ) ;
        $this->assertArrayHasKey( Service::LAST_USED_AT , $updates[ 0 ][ 'doc' ] ) ;
    }

    public function testAServiceSeenWithoutAnAddressOnlyKeepsTheTime() :void
    {
        $updates  = [] ;
        $services = $this->model( [ 'get' => $this->service() , 'update' => $this->capture( $updates ) ] ) ;

        $this->middleware( [ 'servicesModel' => $services ] )->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertSame( [ Service::LAST_USED_AT ] , array_keys( $updates[ 0 ][ 'doc' ] ) ) ;
    }

    public function testAServiceThatCannotBeMarkedSeenStillGoesThrough() :void
    {
        $services = $this->model( [ 'get' => $this->service() , 'update' => new RuntimeException( 'Arango down' ) ] ) ;

        $response = $this->middleware( [ 'servicesModel' => $services ] )->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
    }

    public function testAnInactiveServiceIsTurnedDownAndLogged() :void
    {
        $services = $this->model( [ 'get' => $this->service( active : false ) ] ) ;

        $request  = $this->request( $this->token() )->withAttribute( ClientIp::ATTRIBUTE , '192.0.2.8' ) ;
        $response = $this->middleware( [ 'servicesModel' => $services ] )->process( $request , $this->handler() ) ;

        $this->assertRefused( $response , 401 , ApiReason::SERVICE_INACTIVE ) ;
        $this->assertLogged( LogLevel::WARNING , 'M2M refused : service_inactive for service "partner" (1001) from 192.0.2.8' ) ;
    }

    public function testAServiceWhoseOwnerLeftIsTurnedDown() :void
    {
        $services = $this->model( [ 'get' => $this->service( owner : '42' ) ] ) ;
        $users    = $this->model( [ 'get' => $this->user( 'disabled' ) ] ) ;

        $response = $this->middleware( [ 'servicesModel' => $services , 'usersModel' => $users ] )->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertRefused( $response , 401 , ApiReason::ACCOUNT_DISABLED ) ;
        $this->assertLogged( LogLevel::WARNING , 'M2M refused : account_disabled for service "partner" (1001) from an unknown address' ) ;
    }

    /**
     * An owner that cannot be read says nothing of the owner : not a refusal.
     */
    public function testAServiceWhoseOwnerCannotBeReadIsAnsweredUnavailable() :void
    {
        $services = $this->model( [ 'get' => $this->service( owner : '42' ) ] ) ;
        $users    = $this->model( [ 'get' => new RuntimeException( 'Arango down' ) ] ) ;

        $response = $this->middleware( [ 'servicesModel' => $services , 'usersModel' => $users ] )->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertRefused( $response , 503 , ApiReason::AUTHENTICATION_UNAVAILABLE ) ;
    }

    /**
     * Only the status decides : nothing else is read of the owner.
     */
    public function testTheOwnerOfAServiceIsReadForItsStatusAlone() :void
    {
        $read     = [] ;
        $services = $this->model( [ 'get' => $this->service( owner : '42' ) , 'update' => null ] ) ;
        $users    = $this->model( [ 'get' => $this->reader( $read , $this->user( UserStatus::ACTIVE ) ) ] ) ;

        $response = $this->middleware( [ 'servicesModel' => $services , 'usersModel' => $users ] )->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( [ $this->statusRead( Schema::_KEY , '42' ) ] , $read ) ;
    }

    public function testWhenTheServicesCannotBeReadTheCallerIsAUser() :void
    {
        $services = $this->model( [ 'get' => new RuntimeException( 'Arango down' ) ] ) ;

        $this->middleware( [ 'servicesModel' => $services ] )->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertSame( CheckJwtAuthentication::AUTH_TYPE_PKCE , $this->reached?->getAttribute( CheckJwtAuthentication::ATTR_AUTH_TYPE ) ) ;
        $this->assertSame( self::SUB , $this->reached?->getAttribute( RequestAttribute::USER_ID ) ) ;
    }

    // ------------------------------------------------------------------
    // A user (PKCE) and the session
    // ------------------------------------------------------------------

    public function testATokenIssuedBeforeTheCutoffIsTurnedDown() :void
    {
        $user = $this->user( UserStatus::ACTIVE ) ;
        $user->tokensInvalidBefore = time() + 60 ;

        $middleware = $this->middleware( [ 'sessionsModel' => $this->model( [ 'get' => $this->session() ] ) , 'usersModel' => $this->model( [ 'get' => $user ] ) ] ) ;

        $response = $middleware->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertRefused( $response , 401 , ApiReason::TOKENS_REVOKED ) ;
    }

    /**
     * What a revoked session tells depends on the account as it is now, whatever the reason written when it was revoked.
     *
     * @return array<string, array{0: string|null, 1: string|null, 2: string}> The reason written on the session, the status of
     *                                                                         the account (null when it is gone), and the answer.
     */
    public static function revokedSessions() :array
    {
        return
        [
            'an account still disabled'                      => [ SessionRevocationReason::USER_DISABLED , UserStatus::DISABLED , ApiReason::ACCOUNT_DISABLED ] ,
            'an account activated again'                     => [ SessionRevocationReason::USER_DISABLED , UserStatus::ACTIVE   , ApiReason::SESSION_EXPIRED  ] ,
            'a session closed before the account was disabled' => [ SessionRevocationReason::ADMIN_REVOKED , UserStatus::DISABLED , ApiReason::ACCOUNT_DISABLED ] ,
            'a session closed on an active account'          => [ SessionRevocationReason::LOGOUT        , UserStatus::ACTIVE   , ApiReason::SESSION_EXPIRED  ] ,
            'an account that is gone'                        => [ SessionRevocationReason::USER_DELETED  , null                 , ApiReason::ACCOUNT_DISABLED ] ,
            'a session closed without a reason'              => [ null                                   , UserStatus::ACTIVE   , ApiReason::SESSION_EXPIRED  ] ,
        ] ;
    }

    #[DataProvider( 'revokedSessions' )]
    public function testARevokedSessionTellsTheAccountAsItIsNow( ?string $revocation , ?string $status , string $reason ) :void
    {
        $session = $this->session( active : false ) ;
        $session->revocationReason = $revocation ;

        $middleware = $this->middleware
        ([
            'sessionsModel' => $this->model( [ 'get' => $session ] ) ,
            'usersModel'    => $this->model( [ 'get' => $status === null ? null : $this->user( $status ) ] ) ,
        ]) ;

        $response = $middleware->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertRefused( $response , 401 , $reason ) ;
    }

    /**
     * No session, and none can be created : the reason says whether the account is gone.
     *
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function accounts() :array
    {
        $active   = new stdClass() ;
        $active->status = UserStatus::ACTIVE ;

        $disabled = new stdClass() ;
        $disabled->status = 'disabled' ;

        return
        [
            'an active account'            => [ $active                           , ApiReason::SESSION_EXPIRED  ] ,
            'a disabled account'           => [ $disabled                         , ApiReason::ACCOUNT_DISABLED ] ,
            'an account that is gone'      => [ null                              , ApiReason::ACCOUNT_DISABLED ] ,
            'an account that cannot be read' => [ new RuntimeException( 'Arango down' ) , ApiReason::SESSION_EXPIRED  ] ,
        ] ;
    }

    #[DataProvider( 'accounts' )]
    public function testWithoutASessionTheReasonSaysWhetherTheAccountIsGone( mixed $user , string $reason ) :void
    {
        $resolver = $this->createMock( OAuthClientResolver::class ) ;
        $resolver->method( 'resolve' )->willReturn( null ) ;

        $middleware = $this->middleware
        ([
            'sessionsModel'       => $this->model( [ 'get' => null ] ) ,
            'usersModel'          => $this->model( [ 'get' => $user ] ) ,
            'oauthClientResolver' => $resolver ,
        ]) ;

        $response = $middleware->process( $this->request( $this->token( [ 'client_id' => 'stale-key' ] ) ) , $this->handler() ) ;

        $this->assertRefused( $response , 401 , $reason ) ;
        $this->assertLogged( LogLevel::WARNING , 'lazyCreateSession refused: client_id stale-key is not a known OIDC application' ) ;
    }

    /**
     * A session revoked without a reason : the account is read for its status alone.
     */
    public function testTheAccountOfARevokedSessionIsReadForItsStatusAlone() :void
    {
        $read       = [] ;
        $middleware = $this->middleware
        ([
            'sessionsModel' => $this->model( [ 'get' => $this->session( active : false ) ] ) ,
            'usersModel'    => $this->model( [ 'get' => $this->reader( $read , $this->user( 'disabled' ) ) ] ) ,
        ]) ;

        $response = $middleware->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertRefused( $response , 401 , ApiReason::ACCOUNT_DISABLED ) ;
        $this->assertContains( $this->statusRead( Schema::IDENTIFIER , self::SUB ) , $read ) ;
        $this->assertNotContains( [ Arango::KEY => Schema::IDENTIFIER , Arango::VALUE => self::SUB ] , $read ) ;
    }

    public function testATokenWithoutASessionGetsOne() :void
    {
        $inserted = false ;

        $sessions = $this->model
        ([
            'get'    => function() use ( &$inserted ) { return $inserted ? $this->session() : null ; } ,
            'insert' => function() use ( &$inserted ) { $inserted = true ; return null ; } ,
            'list'   => [] ,
            'update' => null ,
        ]) ;

        $middleware = $this->middleware
        ([
            'sessionsModel'    => $sessions ,
            'usersModel'       => $this->model( [ 'get' => $this->user( UserStatus::ACTIVE ) , 'update' => null ] ) ,
            'invitationsModel' => $this->model( [ 'list' => [] , 'get' => null ] ) ,
        ]) ;

        $response = $middleware->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertTrue( $inserted ) ;
        $this->assertSame( 's1' , $this->reached?->getAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY ) ) ;
    }

    /**
     * Arango out of reach does not shut every caller out : the token alone is trusted.
     */
    public function testSessionsThatCannotBeReadDoNotBlockTheRequest() :void
    {
        $middleware = $this->middleware( [ 'sessionsModel' => $this->model( [ 'get' => new RuntimeException( 'Arango down' ) ] ) ] ) ;

        $response = $middleware->process( $this->request( $this->token() ) , $this->handler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertNull( $this->reached?->getAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY ) ) ;
        $this->assertLogged( LogLevel::WARNING , 'Session validation failed: Arango down' ) ;
    }

    // ------------------------------------------------------------------
    // The id_token and the session id
    // ------------------------------------------------------------------

    public function testTheSidOfTheIdTokenIsWrittenOnASessionThatHasNone() :void
    {
        $updates  = [] ;
        $sessions = $this->model( [ 'get' => $this->session() , 'update' => $this->capture( $updates ) ] ) ;

        $response = $this->idTokenMiddleware( $sessions )->process( $this->idTokenRequest() , $this->handler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertEquals( (object) [ 'sid' => 'zitadel-sid' ] , $this->reached?->getAttribute( CheckJwtAuthentication::ATTR_ID_TOKEN_CLAIMS ) ) ;
        $this->assertSame( [ [ 'value' => 's1' , 'doc' => [ Schema::ID => 'zitadel-sid' ] ] ] , $updates ) ;
    }

    public function testASessionThatHasItsSidIsLeftAlone() :void
    {
        $updates = [] ;
        $session = $this->session() ;
        $session->id = 'zitadel-sid' ;

        $this->idTokenMiddleware( $this->model( [ 'get' => $session , 'update' => $this->capture( $updates ) ] ) )->process( $this->idTokenRequest() , $this->handler() ) ;

        $this->assertSame( [] , $updates ) ;
    }

    public function testAnIdTokenWithoutASidWritesNothing() :void
    {
        $updates = [] ;

        $this->idTokenMiddleware( $this->model( [ 'get' => $this->session() , 'update' => $this->capture( $updates ) ] ) , new stdClass() )->process( $this->idTokenRequest() , $this->handler() ) ;

        $this->assertSame( [] , $updates ) ;
    }

    public function testASidThatCannotBeWrittenDoesNotBlockTheRequest() :void
    {
        $sessions = $this->model( [ 'get' => $this->session() , 'update' => new RuntimeException( 'Arango down' ) ] ) ;

        $response = $this->idTokenMiddleware( $sessions )->process( $this->idTokenRequest() , $this->handler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertLogged( LogLevel::WARNING , 'Failed to backfill session.id for sessionKey=s1: Arango down' ) ;
    }

    // ------------------------------------------------------------------
    // The renewal of a token read from the cookie
    // ------------------------------------------------------------------

    /**
     * 🔑 An expired token from the cookie is renewed : the new cookies go back to the
     * browser, and the session follows the new token.
     */
    public function testAnExpiredCookieIsRenewedAndTheSessionFollows() :void
    {
        $updates  = [] ;
        $session  = $this->session() ;
        $session->id = 'zitadel-sid' ;
        $renewed  = $this->token() ;

        $middleware = $this->middleware
        ([
            'sessionsModel'   => $this->model( [ 'get' => $session , 'update' => $this->capture( $updates ) ] ) ,
            'sessionDuration' => 3600 ,
            'tokenClient'     => $this->tokenEndpoint( [ 'access_token' => $renewed , 'refresh_token' => 'RT2' , 'expires_in' => 900 ] ) ,
        ]) ;

        $response = $middleware->process( $this->cookieRequest() , $this->handler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;

        $cookies = $response->getHeader( HttpHeader::SET_COOKIE ) ;

        $this->assertCount( 2 , $cookies ) ;
        $this->assertStringStartsWith( ZitadelCookie::ACCESS_TOKEN  . '=' . $renewed . ';' , $cookies[ 0 ] ) ;
        $this->assertStringStartsWith( ZitadelCookie::REFRESH_TOKEN . '=RT2;' , $cookies[ 1 ] ) ;

        $this->assertCount( 1 , $updates ) ;
        $this->assertSame( 's1' , $updates[ 0 ][ 'value' ] ) ;
        $this->assertSame( hash( 'sha256' , $renewed ) , $updates[ 0 ][ 'doc' ][ Session::TOKEN_HASH ] ?? null ) ;
        $this->assertArrayHasKey( Session::EXPIRES_AT , $updates[ 0 ][ 'doc' ] ) ;
        $this->assertLogged( LogLevel::INFO , 'JWT access token refreshed for sub: ' . self::SUB ) ;
    }

    public function testARenewalLeavesARevokedSessionAlone() :void
    {
        $updates = [] ;
        $session = $this->session( active : false ) ;

        $middleware = $this->middleware
        ([
            'sessionsModel' => $this->model( [ 'get' => $session , 'update' => $this->capture( $updates ) ] ) ,
            'tokenClient'   => $this->tokenEndpoint( [ 'access_token' => $this->token() , 'refresh_token' => 'RT2' ] ) ,
        ]) ;

        $middleware->process( $this->cookieRequest() , $this->handler() ) ;

        $this->assertSame( [] , $updates , 'a revoked session is not given the new token' ) ;
    }

    public function testASessionThatCannotFollowTheRenewalIsLogged() :void
    {
        $session = $this->session() ;
        $session->id = 'zitadel-sid' ;

        $middleware = $this->middleware
        ([
            'sessionsModel' => $this->model( [ 'get' => $session , 'update' => new RuntimeException( 'Arango down' ) ] ) ,
            'tokenClient'   => $this->tokenEndpoint( [ 'access_token' => $this->token() , 'refresh_token' => 'RT2' ] ) ,
        ]) ;

        $response = $middleware->process( $this->cookieRequest() , $this->handler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertLogged( LogLevel::WARNING , 'Session refresh update failed: Arango down' ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}>
     */
    public static function renewalsTurnedDown() :array
    {
        return
        [
            'no client id to renew with'    => [ [ 'clientId' => '' ] , [ 'access_token' => 'unused' ] ] ,
            'an answer without a token'     => [ []                    , [ 'refresh_token' => 'RT2' ] ] ,
            'a new token that is no token'  => [ []                    , [ 'access_token' => 'not-a-token' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $properties
     * @param array<string, mixed> $answer
     */
    #[DataProvider( 'renewalsTurnedDown' )]
    public function testARenewalThatGivesNoUsableTokenEndsTheSession( array $properties , array $answer ) :void
    {
        $middleware = $this->middleware( [ 'tokenClient' => $this->tokenEndpoint( $answer ) , ...$properties ] ) ;

        $response = $middleware->process( $this->cookieRequest() , $this->handler() ) ;

        $this->assertRefused( $response , 401 , ApiReason::SESSION_EXPIRED ) ;
    }

    // ------------------------------------------------------------------
    // Fixtures
    // ------------------------------------------------------------------

    /**
     * Checks that the log holds a line of this level, with this message.
     *
     * @param string $level   The level of the line.
     * @param string $message A part of its message.
     *
     * @return void
     */
    private function assertLogged( string $level , string $message ) :void
    {
        foreach( $this->logger->lines as $line )
        {
            if( $line[ 'level' ] === $level && str_contains( $line[ 'message' ] , $message ) )
            {
                $this->addToAssertionCount( 1 ) ;
                return ;
            }
        }

        $this->fail( "No $level line holds « $message » : " . json_encode( $this->logger->lines ) ) ;
    }

    /**
     * Checks that the middleware answered itself, with this status and this reason.
     *
     * @param ResponseInterface $response The answer.
     * @param int               $status   The status expected.
     * @param string            $reason   The reason expected.
     *
     * @return void
     */
    private function assertRefused( ResponseInterface $response , int $status , string $reason ) :void
    {
        $this->assertSame( $status , $response->getStatusCode() ) ;
        $this->assertNull( $this->reached , 'the next handler is never reached' ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        $this->assertIsArray( $body ) ;
        $this->assertSame( $reason , $body[ Output::REASON ] ?? null ) ;
    }

    /**
     * An update of a model, kept as its key and its document.
     *
     * @param list<array{value: mixed, doc: mixed}> $updates What was written, one entry for each update (by reference).
     *
     * @return Closure
     */
    private function capture( array &$updates ) :Closure
    {
        return function( array $init ) use ( &$updates )
        {
            $updates[] = [ 'value' => $init[ 'value' ] ?? null , 'doc' => $init[ 'doc' ] ?? null ] ;
            return null ;
        } ;
    }

    /**
     * A request of a browser whose access token has expired, and that holds a refresh token.
     *
     * @return ServerRequestInterface
     */
    private function cookieRequest() :ServerRequestInterface
    {
        return $this->request()->withCookieParams
        ([
            ZitadelCookie::ACCESS_TOKEN  => $this->token( [ 'exp' => time() - 60 ] ) ,
            ZitadelCookie::REFRESH_TOKEN => 'RT1' ,
        ]) ;
    }

    /**
     * The keys of the provider, always the ones of this test.
     *
     * @return JwksKeyFetcher
     */
    private function fetcher() :JwksKeyFetcher
    {
        $keys    = [ self::KEY_ID => new Key( self::$pair[ 'public' ] , self::ALGORITHM ) ] ;
        $fetcher = $this->getMockBuilder( JwksKeyFetcher::class )->disableOriginalConstructor()->onlyMethods([ 'getKeys' , 'refreshKeys' ])->getMock() ;

        $fetcher->method( 'getKeys'     )->willReturn( $keys ) ;
        $fetcher->method( 'refreshKeys' )->willReturn( $keys ) ;

        return $fetcher ;
    }

    /**
     * The handler after the middleware, which keeps the request it is given.
     *
     * @return RequestHandlerInterface
     */
    private function handler() :RequestHandlerInterface
    {
        return new class( $this->reached ) implements RequestHandlerInterface
        {
            public function __construct( private ?ServerRequestInterface &$reached ) {}

            public function handle( ServerRequestInterface $request ) :ResponseInterface
            {
                $this->reached = $request ;
                return new Response() ;
            }
        } ;
    }

    /**
     * A middleware that checks the id_token, whose claims are the given ones.
     *
     * @param Documents   $sessions The model of the sessions.
     * @param object|null $claims   The claims, `{"sid":"zitadel-sid"}` when null.
     *
     * @return CheckJwtAuthentication
     */
    private function idTokenMiddleware( Documents $sessions , ?object $claims = null ) :CheckJwtAuthentication
    {
        $claims ??= (object) [ 'sid' => 'zitadel-sid' ] ;

        $validator = $this->getMockBuilder( IdTokenValidator::class )->disableOriginalConstructor()->onlyMethods([ 'validate' ])->getMock() ;
        $validator->method( 'validate' )->willReturn( $claims ) ;

        return $this->middleware( [ 'sessionsModel' => $sessions , 'idTokenValidator' => $validator ] ) ;
    }

    /**
     * A request signed in, that also sends an id_token.
     *
     * @return ServerRequestInterface
     */
    private function idTokenRequest() :ServerRequestInterface
    {
        return $this->request( $this->token() )->withHeader( ApiHeader::X_ID_TOKEN , 'an-id-token' ) ;
    }

    /**
     * The middleware, built without its constructor : the issuer, the client and the
     * keys of the provider, then the given properties.
     *
     * @param array<string, mixed> $properties The properties to set, by their name.
     *
     * @return CheckJwtAuthentication
     */
    private function middleware( array $properties = [] ) :CheckJwtAuthentication
    {
        $ref        = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $properties +=
        [
            'authEnabled'    => true ,
            'clientId'       => 'client-1' ,
            'expectedIssuer' => self::ISSUER ,
            'fetcher'        => $this->fetcher() ,
        ] ;

        foreach( $properties as $name => $value )
        {
            $ref->getProperty( $name )->setValue( $middleware , $value ) ;
        }

        $middleware->setLogger( $this->logger ) ;

        return $middleware ;
    }

    /**
     * A model answering each of its methods : a value, a closure, or a throwable it raises.
     *
     * @param array<string, mixed> $answers What each method answers, by its name.
     *
     * @return Documents
     */
    private function model( array $answers ) :Documents
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( array_keys( $answers ) )->getMock() ;

        foreach( $answers as $method => $answer )
        {
            match( true )
            {
                $answer instanceof Throwable => $model->method( $method )->willThrowException( $answer ) ,
                $answer instanceof Closure   => $model->method( $method )->willReturnCallback( $answer ) ,
                default                      => $model->method( $method )->willReturn( $answer ) ,
            } ;
        }

        return $model ;
    }

    /**
     * Reads a property the middleware keeps to itself.
     *
     * @param CheckJwtAuthentication $middleware The middleware.
     * @param string                 $property   The name of the property.
     *
     * @return mixed
     */
    private function read( CheckJwtAuthentication $middleware , string $property ) :mixed
    {
        return new ReflectionClass( CheckJwtAuthentication::class )->getProperty( $property )->getValue( $middleware ) ;
    }

    /**
     * A read of a model that keeps what is asked, and answers the given document.
     *
     * @param list<array<string, mixed>> $read     What the model was asked, one entry for each read (by reference).
     * @param object|null                $document The document to answer.
     *
     * @return Closure
     */
    private function reader( array &$read , ?object $document ) :Closure
    {
        return function( array $init ) use ( &$read , $document ) :?object
        {
            $read[] = $init ;
            return $document ;
        } ;
    }

    /**
     * A request, with its access token if it has one.
     *
     * @param string|null $token The access token.
     *
     * @return ServerRequestInterface
     */
    private function request( ?string $token = null ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.test/products' ) ;

        return $token === null ? $request : $request->withHeader( 'Authorization' , 'Bearer ' . $token ) ;
    }

    /**
     * A service account.
     *
     * @param bool        $active Whether the service is active.
     * @param string|null $owner  The key of the user who owns it, if any.
     *
     * @return stdClass
     */
    private function service( bool $active = true , ?string $owner = null ) :stdClass
    {
        $service             = new stdClass() ;
        $service->_key       = '1001' ;
        $service->name       = 'partner' ;
        $service->active     = $active ;
        $service->expiresAt  = null ;
        $service->allowedIPs = null ;
        $service->owner      = $owner ;

        return $service ;
    }

    /**
     * A session.
     *
     * @param bool $active Whether the session is open.
     *
     * @return stdClass
     */
    private function session( bool $active = true ) :stdClass
    {
        $session         = new stdClass() ;
        $session->_key   = 's1' ;
        $session->active = $active ;

        return $session ;
    }

    /**
     * The read of an account for its status.
     *
     * @param string $key   The property the account is looked for by.
     * @param string $value The value of this property.
     *
     * @return array<string, mixed>
     */
    private function statusRead( string $key , string $value ) :array
    {
        return
        [
            Arango::KEY          => $key ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT , User::STATUS => Filter::DEFAULT ] ,
            Arango::VALUE        => $value ,
        ] ;
    }

    /**
     * A token signed by the provider.
     *
     * @param array<string, mixed> $claims Claims added to, or replacing, the default ones.
     *
     * @return string
     */
    private function token( array $claims = [] ) :string
    {
        return JWT::encode
        (
            [ 'iss' => self::ISSUER , 'sub' => self::SUB , 'iat' => time() - 10 , 'exp' => time() + 600 , ...$claims ] ,
            self::$pair[ 'private' ] ,
            self::ALGORITHM ,
            self::KEY_ID
        ) ;
    }

    /**
     * The token endpoint of the provider, answering the given fields.
     *
     * @param array<string, mixed> $fields The fields of the answer.
     *
     * @return Client
     */
    private function tokenEndpoint( array $fields ) :Client
    {
        return new Client( [ 'handler' => HandlerStack::create( new MockHandler( [ new GuzzleResponse( 200 , [] , (string) json_encode( $fields ) ) ] ) ) ] ) ;
    }

    /**
     * An account.
     *
     * @param string $status The status of the account.
     *
     * @return stdClass
     */
    private function user( string $status ) :stdClass
    {
        $user         = new stdClass() ;
        $user->_key   = '42' ;
        $user->status = $status ;

        return $user ;
    }
}
