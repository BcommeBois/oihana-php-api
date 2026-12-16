<?php

namespace tests\oihana\api\controllers;

use Closure;
use ReflectionClass;
use ReflectionProperty;
use Stringable;

use oihana\api\controllers\LoginController;
use oihana\api\enums\SessionKey;
use oihana\controllers\enums\ControllerParam;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpStatusCode;
use oihana\zitadel\enums\ZitadelCookie;
use oihana\zitadel\enums\ZitadelEndpoint;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Tests that `/login` only redirects to a path of this API, now and after the callback.
 *
 * The rule itself is covered by `IsSafeRedirectPathTest` ; these cases prove the controller applies it
 * on both of its exits : the immediate redirect of a signed-in user, and the path stored in the
 * session for `CallbackController`. The controller is built without its DI constructor.
 */
#[CoversClass( LoginController::class )]
class LoginControllerTest extends TestCase
{
    private const string BASE_URL = 'https://api.example.com' ;

    private const string ISSUER = 'https://auth.example.com' ;

    /**
     * The warnings the controller logged during the test.
     *
     * @var list<string>
     */
    private array $warnings = [] ;

    public function testALoggedInUserFollowsAPathOfThisApi() :void
    {
        $response = $this->login( [ LoginController::QUERY_REDIRECT => '/version' ] , true ) ;

        $this->assertSame( HttpStatusCode::FOUND , $response->getStatusCode() ) ;
        $this->assertSame( self::BASE_URL . '/version' , $response->getHeaderLine( HttpHeader::LOCATION ) ) ;
        $this->assertCount( 0 , $this->warnings ) ;
    }

    public function testALoggedInUserIsNeverSentToAnotherSite() :void
    {
        $response = $this->login( [ LoginController::QUERY_REDIRECT => '@site.example' ] , true ) ;

        $this->assertSame( HttpStatusCode::FOUND , $response->getStatusCode() ) ;
        $this->assertSame( self::BASE_URL . '/' , $response->getHeaderLine( HttpHeader::LOCATION ) ) ;
        $this->assertCount( 1 , $this->warnings ) ;
    }

    public function testALoginWithoutRedirectReplacesAPathLeftInTheSession() :void
    {
        $_SESSION[ SessionKey::POST_LOGIN_REDIRECT ] = '/products' ;

        $this->login( [] , false ) ;

        $this->assertSame( '/' , $_SESSION[ SessionKey::POST_LOGIN_REDIRECT ] ) ;
    }

    public function testARefusedRedirectIsNeverStoredForTheCallback() :void
    {
        $response = $this->login( [ LoginController::QUERY_REDIRECT => '//site.example' ] , false ) ;

        $this->assertSame( '/' , $_SESSION[ SessionKey::POST_LOGIN_REDIRECT ] ) ;
        $this->assertStringStartsWith( self::ISSUER . ZitadelEndpoint::AUTHORIZE , $response->getHeaderLine( HttpHeader::LOCATION ) ) ;
        $this->assertCount( 1 , $this->warnings ) ;
    }

    public function testTheWarningCannotCarryALineBreak() :void
    {
        $this->login( [ LoginController::QUERY_REDIRECT => "@site.example\nforged line" ] , true ) ;

        $this->assertCount( 1 , $this->warnings ) ;
        $this->assertStringNotContainsString( "\n" , $this->warnings[ 0 ] ) ;
        $this->assertStringContainsString( '@site.example\nforged line' , $this->warnings[ 0 ] ) ;
    }

    protected function setUp() :void
    {
        $_SESSION       = [] ;
        $this->warnings = [] ;
    }

    public function testTheClientIsReadFromTheInit() :void
    {
        $controller = new LoginController
        (
            ControllerContainer::create() ,
            [
                ControllerParam::BASE_URL      => self::BASE_URL ,
                LoginController::ISSUER        => self::ISSUER ,
                LoginController::CLIENT_ID     => 'client-1' ,
                LoginController::PROJECT_ID    => 'project-1' ,
                LoginController::REDIRECT_URI  => self::BASE_URL . '/signed-in' ,
            ]
        ) ;

        $this->assertSame( self::ISSUER                  , $this->property( $controller , 'issuer'      ) ) ;
        $this->assertSame( 'client-1'                    , $this->property( $controller , 'clientId'    ) ) ;
        $this->assertSame( 'project-1'                   , $this->property( $controller , 'projectId'   ) ) ;
        $this->assertSame( self::BASE_URL . '/signed-in' , $this->property( $controller , 'redirectUri' ) ) ;
    }

    public function testTheCallbackOfThisApiIsTheDefaultRedirect() :void
    {
        $controller = new LoginController( ControllerContainer::create() , [ ControllerParam::BASE_URL => self::BASE_URL ] ) ;

        $this->assertSame( ''                          , $this->property( $controller , 'issuer'      ) ) ;
        $this->assertSame( self::BASE_URL . '/callback' , $this->property( $controller , 'redirectUri' ) ) ;
    }

    protected function tearDown() :void
    {
        $_SESSION = [] ;
    }

    /**
     * Runs `GET /login` through a controller built without its DI constructor.
     *
     * @param array<string, mixed> $query    The query parameters.
     * @param bool                 $loggedIn Whether the browser already carries an access token cookie.
     */
    private function login( array $query , bool $loggedIn ) :ResponseInterface
    {
        $reflection = new ReflectionClass( LoginController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $controller->baseUrl = self::BASE_URL ;
        $reflection->getProperty( 'issuer' )->setValue( $controller , self::ISSUER ) ;

        $controller->setLogger( new class( $this->recordWarning( ... ) ) extends AbstractLogger
        {
            public function __construct( private readonly Closure $record ) {}

            public function log( $level , string|Stringable $message , array $context = [] ) :void
            {
                if( $level === LogLevel::WARNING )
                {
                    ( $this->record )( (string) $message ) ;
                }
            }
        }) ;

        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/login' )->withQueryParams( $query ) ;

        if( $loggedIn )
        {
            $request = $request->withCookieParams( [ ZitadelCookie::ACCESS_TOKEN => 'an-access-token' ] ) ;
        }

        return $controller->get( $request , new Response() ) ;
    }

    private function property( LoginController $controller , string $name ) :mixed
    {
        return new ReflectionProperty( $controller , $name )->getValue( $controller ) ;
    }

    private function recordWarning( string $message ) :void
    {
        $this->warnings[] = $message ;
    }
}
