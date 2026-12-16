<?php

namespace tests\oihana\api\controllers ;

use ReflectionProperty ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Log\LogLevel ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use oihana\api\controllers\CallbackController ;
use oihana\api\enums\SessionKey ;
use oihana\controllers\enums\ControllerParam ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\oauth2\OAuth2Parameter ;

use tests\oihana\api\middlewares\RecordingLogger ;

/**
 * `GET /callback` : the code of the authorization is exchanged only when the state matches
 * the one of the session, and a failed exchange never shows its cause to the visitor.
 *
 * The exchange itself calls the token endpoint of Zitadel through a client the controller
 * builds : without an issuer, the address is malformed and the client fails at once, with no
 * network — the failure path is all that can be reached here.
 *
 * @package tests\oihana\api\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( CallbackController::class )]
final class CallbackControllerTest extends TestCase
{
    private const string BASE_URL = 'https://api.example.com' ;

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

    private function controller() :CallbackController
    {
        return new CallbackController( ControllerContainer::create() , [ ControllerParam::BASE_URL => self::BASE_URL ] ) ;
    }

    private function property( CallbackController $controller , string $name ) :mixed
    {
        return new ReflectionProperty( $controller , $name )->getValue( $controller ) ;
    }
}
