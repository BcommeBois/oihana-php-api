<?php

namespace tests\oihana\api\controllers ;

use ReflectionProperty ;

use GuzzleHttp\Client ;
use GuzzleHttp\Handler\MockHandler ;
use GuzzleHttp\HandlerStack ;
use GuzzleHttp\Middleware ;
use GuzzleHttp\Psr7\Response as GuzzleResponse ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\RequestInterface ;
use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Log\LogLevel ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use oihana\api\auth\AccountPhotos ;
use oihana\api\controllers\CallbackController ;
use oihana\api\enums\SessionKey ;
use oihana\controllers\enums\ControllerParam ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\oauth2\OAuth2Parameter ;
use oihana\zitadel\enums\ZitadelCookie ;
use oihana\zitadel\enums\ZitadelEndpoint ;
use oihana\zitadel\ZitadelClient ;

use tests\oihana\api\auth\AccountUsersModel ;
use tests\oihana\api\middlewares\RecordingLogger ;

/**
 * `GET /callback` : the code of the authorization is exchanged only when the state matches
 * the one of the session, and a failed exchange never shows its cause to the visitor.
 *
 * The token endpoint of Zitadel is answered by a Guzzle mock handler given to the controller
 * as its `tokenClient` : nothing reaches the network. Without a client, the controller builds
 * its own ; without an issuer its address is malformed, and it fails at once.
 *
 * @package tests\oihana\api\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( CallbackController::class )]
final class CallbackControllerTest extends TestCase
{
    private const string BASE_URL = 'https://api.example.com' ;

    /**
     * An id_token whose claims are `{"sub":"Z1","sid":"zitadel-sid"}` : only its payload is read.
     */
    private const string ID_TOKEN = 'eyJhbGciOiJub25lIn0.eyJzdWIiOiJaMSIsInNpZCI6InppdGFkZWwtc2lkIn0.c2ln' ;

    private const string ISSUER = 'https://auth.example.com' ;

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function invalidCallbacks() :array
    {
        return
        [
            'no code'            => [ [ OAuth2Parameter::STATE => 'state-1' ] ] ,
            'no state'           => [ [ OAuth2Parameter::CODE  => 'code-1'  ] ] ,
            'a state of another' => [ [ OAuth2Parameter::CODE  => 'code-1' , OAuth2Parameter::STATE => 'state-2' ] ] ,
        ] ;
    }

    protected function setUp() :void
    {
        $_SESSION = [ SessionKey::PKCE_STATE => 'state-1' , SessionKey::PKCE_CODE_VERIFIER => 'verifier-1' ] ;
    }

    protected function tearDown() :void
    {
        $_SESSION = [] ;
    }

    public function testTheClientIsReadFromTheInit() :void
    {
        $controller = new CallbackController
        (
            ControllerContainer::create() ,
            [
                ControllerParam::BASE_URL             => self::BASE_URL ,
                CallbackController::ISSUER           => 'https://auth.example.com' ,
                CallbackController::CLIENT_ID        => 'client-1' ,
                CallbackController::COOKIE_OPTIONS   => [ 'secure' => true ] ,
                CallbackController::REDIRECT_URI     => self::BASE_URL . '/signed-in' ,
                CallbackController::SESSION_DURATION => '3600' ,
            ]
        ) ;

        $this->assertSame( 'https://auth.example.com'    , $this->property( $controller , 'issuer'          ) ) ;
        $this->assertSame( 'client-1'                    , $this->property( $controller , 'clientId'        ) ) ;
        $this->assertSame( [ 'secure' => true ]          , $this->property( $controller , 'cookieOptions'   ) ) ;
        $this->assertSame( self::BASE_URL . '/signed-in' , $this->property( $controller , 'redirectUri'     ) ) ;
        $this->assertSame( 3600                          , $this->property( $controller , 'sessionDuration' ) ) ;
    }

    public function testTheDefaultsAreTheCallbackOfThisApiAndThirtyDays() :void
    {
        $controller = $this->controller() ;

        $this->assertSame( self::BASE_URL . CallbackController::CALLBACK_PATH , $this->property( $controller , 'redirectUri'     ) ) ;
        $this->assertSame( 2592000                                           , $this->property( $controller , 'sessionDuration' ) ) ;
        $this->assertNull( $this->property( $controller , 'oauthClientResolver' ) ) ;
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider( 'invalidCallbacks' )]
    public function testAnInvalidCallbackIsRefusedBeforeAnyExchange( array $query ) :void
    {
        $logger   = new RecordingLogger() ;
        $response = $this->answer( $query , $logger ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;
        $this->assertSame( [] , $logger->lines , 'no exchange was tried' ) ;
        $this->assertSame( 'verifier-1' , $_SESSION[ SessionKey::PKCE_CODE_VERIFIER ] , 'the session is left as it was' ) ;
    }

    public function testAFailedExchangeIsLoggedAndHiddenFromTheVisitor() :void
    {
        $logger   = new RecordingLogger() ;
        $response = $this->answer( [ OAuth2Parameter::CODE => 'code-1' , OAuth2Parameter::STATE => 'state-1' ] , $logger ) ;
        $body     = (string) $response->getBody() ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $response->getStatusCode() ) ;
        $this->assertStringContainsString( 'Token exchange failed' , $body ) ;
        $this->assertCount( 1 , $logger->lines ) ;
        $this->assertSame( LogLevel::ERROR , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertStringStartsWith( 'Callback failed: ' , $logger->lines[ 0 ][ 'message' ] ) ;
        $this->assertStringNotContainsString( substr( $logger->lines[ 0 ][ 'message' ] , strlen( 'Callback failed: ' ) ) , $body ) ;
    }

    /**
     * 🔑 The exchange that works : the code and its PKCE proof are sent, the tokens come back
     * as two cookies, the id_token is kept for the logout, what the login stored in the
     * session is consumed, and the browser goes back where it came from.
     */
    public function testASuccessfulExchangeSignsTheBrowserIn() :void
    {
        $_SESSION[ SessionKey::POST_LOGIN_REDIRECT ] = '/version' ;

        $history  = [] ;
        $response = $this->exchange
        (
            [ $this->tokens( [ 'access_token' => 'AT' , 'refresh_token' => 'RT' , 'id_token' => self::ID_TOKEN , 'expires_in' => 3600 ] ) ] ,
            $history
        ) ;

        $this->assertSame( HttpStatusCode::FOUND , $response->getStatusCode() ) ;
        $this->assertSame( self::BASE_URL . '/version' , $response->getHeaderLine( HttpHeader::LOCATION ) ) ;

        $cookies = $response->getHeader( HttpHeader::SET_COOKIE ) ;

        $this->assertCount( 2 , $cookies ) ;
        $this->assertStringStartsWith( ZitadelCookie::ACCESS_TOKEN  . '=AT;' , $cookies[ 0 ] ) ;
        $this->assertStringContainsString( 'Max-Age=3600;' , $cookies[ 0 ] , 'the access token lives as long as Zitadel says' ) ;
        $this->assertStringStartsWith( ZitadelCookie::REFRESH_TOKEN . '=RT;' , $cookies[ 1 ] ) ;
        $this->assertStringContainsString( 'Max-Age=2592000;' , $cookies[ 1 ] , 'the refresh token lives as long as the session' ) ;

        $this->assertSame( [ SessionKey::ID_TOKEN => self::ID_TOKEN ] , $_SESSION , 'the id_token is kept, the login state is consumed' ) ;

        $this->assertCount( 1 , $history ) ;
        $request = $history[ 0 ][ 'request' ] ;
        $this->assertInstanceOf( RequestInterface::class , $request ) ;
        $this->assertSame( 'POST' , $request->getMethod() ) ;
        $this->assertSame( self::ISSUER . ZitadelEndpoint::TOKEN , (string) $request->getUri() ) ;

        parse_str( (string) $request->getBody() , $form ) ;

        $this->assertSame
        (
            [
                'grant_type'    => 'authorization_code' ,
                'client_id'     => 'client-1' ,
                'code'          => 'code-1' ,
                'redirect_uri'  => self::BASE_URL . CallbackController::CALLBACK_PATH ,
                'code_verifier' => 'verifier-1' ,
            ] ,
            $form
        ) ;
    }

    public function testWithoutAKeptPathTheBrowserGoesHome() :void
    {
        $history  = [] ;
        $response = $this->exchange( [ $this->tokens( [ 'access_token' => 'AT' , 'refresh_token' => 'RT' ] ) ] , $history ) ;

        $this->assertSame( self::BASE_URL . '/' , $response->getHeaderLine( HttpHeader::LOCATION ) ) ;
        $this->assertStringContainsString( 'Max-Age=43200;' , $response->getHeader( HttpHeader::SET_COOKIE )[ 0 ] , 'twelve hours when Zitadel says nothing' ) ;
        $this->assertSame( [ SessionKey::ID_TOKEN => null ] , $_SESSION ) ;
    }

    /**
     * The session itself is created by the session creator of `php-zitadel`, essayed there :
     * here, only that the controller hands it the claims of the id_token, then records the
     * login of the user it answers.
     */
    public function testTheCreatedSessionRecordsTheLoginOfItsUser() :void
    {
        $users = new AccountUsersModel( [ 'U1' => [ '_key' => 'U1' , 'identifier' => 'Z1' ] ] ) ;

        $zitadel = static::getStubBuilder( ZitadelClient::class )->disableOriginalConstructor()->onlyMethods( [ 'getUser' ] )->getStub() ;
        $zitadel->method( 'getUser' )->willReturn( (object) [ 'user' => (object) [ 'human' => (object) [ 'profile' => (object) [ 'avatarUrl' => 'https://id.example.org/avatar' ] ] ] ] ) ;

        $controller = new class( ControllerContainer::create() , [ ControllerParam::BASE_URL => self::BASE_URL , CallbackController::ISSUER => self::ISSUER , CallbackController::ACCOUNT_PHOTOS => new AccountPhotos( $users , $zitadel ) ] ) extends CallbackController
        {
            /** @var list<mixed> */
            public array $calls = [] ;

            protected function createSession( ?Request $request , ?string $accessToken , ?string $identifier = null , ?string $clientId = null , object|array|null $idTokenClaims = null , ?string $clientIp = null ) :?string
            {
                $this->calls[] = [ 'createSession' , $accessToken , $idTokenClaims ] ;
                return 'U1' ;
            }

            protected function recordSuccessfulLogin( string $userKey ) :void
            {
                $this->calls[] = [ 'recordSuccessfulLogin' , $userKey ] ;
            }
        } ;

        $history = [] ;
        $this->exchange( [ $this->tokens( [ 'access_token' => 'AT' , 'id_token' => self::ID_TOKEN ] ) ] , $history , $controller ) ;

        $this->assertSame
        (
            [
                [ 'createSession' , 'AT' , [ 'sub' => 'Z1' , 'sid' => 'zitadel-sid' ] ] ,
                [ 'recordSuccessfulLogin' , 'U1' ] ,
            ] ,
            $controller->calls
        ) ;
        $this->assertSame( [ [ 'U1' , [ 'accountImage' => 'https://id.example.org/avatar' ] ] ] , $users->written , 'the photo of the account is read again' ) ;
    }

    public function testATokenEndpointThatRefusesTheCodeFailsTheExchange() :void
    {
        $logger  = new RecordingLogger() ;
        $history = [] ;

        $response = $this->exchange( [ new GuzzleResponse( 400 , [] , '{"error":"invalid_grant"}' ) ] , $history , logger : $logger ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $response->getStatusCode() ) ;
        $this->assertStringNotContainsString( 'invalid_grant' , (string) $response->getBody() ) ;
        $this->assertStringContainsString( 'invalid_grant' , $logger->lines[ 0 ][ 'message' ] ?? '' ) ;
        $this->assertSame( 'state-1' , $_SESSION[ SessionKey::PKCE_STATE ] , 'nothing of the login is consumed' ) ;
    }

    /**
     * @param array<string, string> $query
     */
    private function answer( array $query , RecordingLogger $logger ) :ResponseInterface
    {
        $controller = $this->controller() ;
        $controller->setLogger( $logger ) ;

        $response = $controller->get
        (
            new ServerRequestFactory()->createServerRequest( 'GET' , '/callback' )->withQueryParams( $query ) ,
            new Response()
        ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        return $response ;
    }

    /**
     * Runs a valid callback against a token endpoint answering the given responses.
     *
     * @param list<GuzzleResponse>         $answers
     * @param array<int, array<string, mixed>> $history The requests sent, filled by Guzzle.
     */
    private function exchange( array $answers , array &$history , ?CallbackController $controller = null , ?RecordingLogger $logger = null ) :ResponseInterface
    {
        $stack = HandlerStack::create( new MockHandler( $answers ) ) ;
        $stack->push( Middleware::history( $history ) ) ;

        $controller ??= new CallbackController
        (
            ControllerContainer::create() ,
            [
                ControllerParam::BASE_URL     => self::BASE_URL ,
                CallbackController::ISSUER    => self::ISSUER ,
                CallbackController::CLIENT_ID => 'client-1' ,
            ]
        ) ;

        new ReflectionProperty( CallbackController::class , 'tokenClient' )->setValue( $controller , new Client( [ 'handler' => $stack ] ) ) ;
        $controller->setLogger( $logger ?? new RecordingLogger() ) ;

        $response = $controller->get
        (
            new ServerRequestFactory()->createServerRequest( 'GET' , '/callback' )->withQueryParams( [ OAuth2Parameter::CODE => 'code-1' , OAuth2Parameter::STATE => 'state-1' ] ) ,
            new Response()
        ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        return $response ;
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function tokens( array $fields ) :GuzzleResponse
    {
        return new GuzzleResponse( 200 , [ 'Content-Type' => 'application/json' ] , (string) json_encode( $fields ) ) ;
    }

    private function controller() :CallbackController
    {
        return new CallbackController( ControllerContainer::create() , [ ControllerParam::BASE_URL => self::BASE_URL ] ) ;
    }

    private function property( CallbackController $controller , string $name ) :mixed
    {
        return new ReflectionProperty( $controller , $name )->getValue( $controller ) ;
    }
}
