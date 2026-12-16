<?php

namespace tests\oihana\api\controllers ;

use RuntimeException ;
use stdClass ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\RunInSeparateProcess ;
use PHPUnit\Framework\MockObject\MockObject ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Log\LoggerInterface ;
use Psr\Log\LogLevel ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use oihana\api\controllers\LogoutController ;
use oihana\api\enums\SessionKey ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\controllers\enums\ControllerParam ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpStatusCode ;
use oihana\zitadel\enums\ZitadelCookie ;
use oihana\zitadel\enums\ZitadelEndpoint ;
use oihana\zitadel\ZitadelClient ;

use org\schema\constants\Schema ;

use xyz\oihana\schema\auth\Session ;
use xyz\oihana\schema\constants\SessionRevocationReason ;

use tests\oihana\api\middlewares\RecordingLogger ;

/**
 * `GET /logout` : the session of the token is revoked, the cookies expire, and the browser
 * goes to the end of the Zitadel session — or home when no id_token was kept.
 *
 * @package tests\oihana\api\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( LogoutController::class )]
final class LogoutControllerTest extends TestCase
{
    private const string BASE_URL = 'https://api.example.com' ;

    private const string ISSUER = 'https://auth.example.com' ;

    protected function tearDown() :void
    {
        $_SESSION = [] ;
    }

    public function testWithoutIdTokenTheBrowserGoesHome() :void
    {
        $response = $this->controller()->get( $this->request() , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::FOUND , $response->getStatusCode() ) ;
        $this->assertSame( self::BASE_URL . '/' , $response->getHeaderLine( HttpHeader::LOCATION ) ) ;
    }

    public function testWithAnIdTokenTheBrowserEndsTheZitadelSession() :void
    {
        $_SESSION = [ SessionKey::ID_TOKEN => 'an-id-token' ] ;

        $response = $this->controller()->get( $this->request() , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame
        (
            self::ISSUER . ZitadelEndpoint::END_SESSION . '?' . http_build_query( [ 'id_token_hint' => 'an-id-token' , 'post_logout_redirect_uri' => self::BASE_URL . '/' ] ) ,
            $response->getHeaderLine( HttpHeader::LOCATION )
        ) ;
        $this->assertSame( [] , $_SESSION , 'the PHP session is emptied' ) ;
    }

    public function testBothAuthCookiesExpire() :void
    {
        $response = $this->controller()->get( $this->request() , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        $cookies = $response->getHeader( HttpHeader::SET_COOKIE ) ;

        $this->assertCount( 2 , $cookies ) ;
        $this->assertStringStartsWith( ZitadelCookie::ACCESS_TOKEN  . '=' , $cookies[ 0 ] ) ;
        $this->assertStringStartsWith( ZitadelCookie::REFRESH_TOKEN . '=' , $cookies[ 1 ] ) ;
    }

    public function testTheActiveSessionOfTheCookieIsRevokedHereAndOnZitadel() :void
    {
        $sessions = $this->sessionsModel( $this->session( active : true ) ) ;
        $sessions->expects( $this->once() )->method( 'get' )->with( [ Arango::KEY => Session::TOKEN_HASH , Arango::VALUE => hash( 'sha256' , 'an-access-token' ) ] ) ;
        $sessions->expects( $this->once() )->method( 'update' )->with( $this->callback
        (
            fn( array $update ) :bool => $update[ Arango::VALUE ] === 'S1'
                && $update[ Arango::DOC ][ Schema::ACTIVE ] === false
                && $update[ Arango::DOC ][ Session::REVOCATION_REASON ] === SessionRevocationReason::LOGOUT
        )) ;

        $zitadel = $this->zitadelClient() ;
        $zitadel->expects( $this->once() )->method( 'revokeSession' )->with( 'zitadel-sid' )->willReturn( [ 'success' => true ] ) ;

        $this->controller( $sessions , $zitadel )->get( $this->request( cookie : 'an-access-token' ) , new Response() ) ;
    }

    public function testTheBearerTokenIsReadWhenNoCookieIsSent() :void
    {
        $sessions = $this->sessionsModel( null ) ;
        $sessions->expects( $this->once() )->method( 'get' )->with( [ Arango::KEY => Session::TOKEN_HASH , Arango::VALUE => hash( 'sha256' , 'a-bearer-token' ) ] ) ;
        $sessions->expects( $this->never() )->method( 'update' ) ;

        $this->controller( $sessions )->get( $this->request( bearer : 'a-bearer-token' ) , new Response() ) ;
    }

    public function testWithoutTokenNoSessionIsLookedFor() :void
    {
        $sessions = $this->sessionsModel( null ) ;
        $sessions->expects( $this->never() )->method( 'get' ) ;

        $this->controller( $sessions )->get( $this->request() , new Response() ) ;
    }

    public function testASessionAlreadyInactiveIsNotRevokedAgain() :void
    {
        $sessions = $this->sessionsModel( $this->session( active : false ) ) ;
        $sessions->expects( $this->never() )->method( 'update' ) ;

        $this->controller( $sessions )->get( $this->request( cookie : 'an-access-token' ) , new Response() ) ;
    }

    public function testAFailingRevocationNeverStopsTheLogout() :void
    {
        $sessions = $this->sessionsModel( null ) ;
        $sessions->expects( $this->once() )->method( 'get' )->willThrowException( new RuntimeException( 'arango down' ) ) ;

        $logger   = new RecordingLogger() ;
        $response = $this->controller( $sessions , null , $logger )->get( $this->request( cookie : 'an-access-token' ) , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::FOUND , $response->getStatusCode() ) ;
        $this->assertSame( [ LogLevel::WARNING , 'Failed to revoke session on logout: arango down' ] , [ $logger->lines[ 0 ][ 'level' ] ?? null , $logger->lines[ 0 ][ 'message' ] ?? null ] ) ;
    }

    /**
     * A PHP session started for the visitor is destroyed, not only emptied. It runs in a process
     * of its own : a session can only start before anything is written.
     */
    #[RunInSeparateProcess]
    public function testAStartedPhpSessionIsDestroyed() :void
    {
        ini_set( 'session.use_cookies' , '0' ) ;
        ini_set( 'session.save_path'   , sys_get_temp_dir() ) ;

        session_start() ;
        $_SESSION[ SessionKey::ID_TOKEN ] = 'an-id-token' ;

        $this->controller()->get( $this->request() , new Response() ) ;

        $this->assertSame( PHP_SESSION_NONE , session_status() ) ;
    }

    private function controller( ?Documents $sessions = null , ?ZitadelClient $zitadel = null , ?LoggerInterface $logger = null ) :LogoutController
    {
        $controller = new LogoutController
        (
            ControllerContainer::create() ,
            [
                ControllerParam::BASE_URL         => self::BASE_URL ,
                LogoutController::ISSUER          => self::ISSUER ,
                LogoutController::SESSIONS_MODEL  => $sessions ,
                LogoutController::ZITADEL_CLIENT  => $zitadel ,
            ]
        ) ;

        if( $logger !== null )
        {
            $controller->setLogger( $logger ) ;
        }

        return $controller ;
    }

    private function request( ?string $cookie = null , ?string $bearer = null ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/logout' ) ;

        if( $cookie !== null )
        {
            $request = $request->withCookieParams( [ ZitadelCookie::ACCESS_TOKEN => $cookie ] ) ;
        }

        if( $bearer !== null )
        {
            $request = $request->withHeader( HttpHeader::AUTHORIZATION , 'Bearer ' . $bearer ) ;
        }

        return $request ;
    }

    private function session( bool $active ) :stdClass
    {
        $session         = new stdClass() ;
        $session->_key   = 'S1' ;
        $session->id     = 'zitadel-sid' ;
        $session->active = $active ;

        return $session ;
    }

    private function sessionsModel( ?stdClass $found ) :Documents&MockObject
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'get' , 'update' ] )
            ->getMock() ;

        $model->method( 'get' )->willReturn( $found ) ;

        return $model ;
    }

    private function zitadelClient() :ZitadelClient&MockObject
    {
        return $this->getMockBuilder( ZitadelClient::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'revokeSession' ] )
            ->getMock() ;
    }
}
