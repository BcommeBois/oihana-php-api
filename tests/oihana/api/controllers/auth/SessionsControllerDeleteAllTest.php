<?php

namespace tests\oihana\api\controllers\auth ;

use RuntimeException ;

use oihana\api\auth\ClosedSessions ;
use oihana\api\auth\SessionsClosedAlerter ;
use oihana\api\auth\SessionsCloser ;
use oihana\api\controllers\auth\enums\AuthResponse ;
use oihana\api\controllers\auth\SessionsController ;
use oihana\api\enums\ApiReason ;
use oihana\api\middlewares\CheckJwtAuthentication ;

use oihana\arango\models\Documents ;

use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use oihana\models\enums\ModelParam ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * `DELETE /sessions` closes the sessions of everyone, once the phrase that confirms it is in the body.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( SessionsController::class )]
final class SessionsControllerDeleteAllTest extends TestCase
{
    /**
     * The body that confirms.
     */
    private const array CONFIRMED = [ SessionsController::CONFIRMATION => 'REVOKE-ALL' ] ;

    /**
     * What was done, in order.
     *
     * @var list<array<int, mixed>>
     */
    private array $done = [] ;

    /**
     * @return array<string, array{0: array<string, mixed>|null}>
     */
    public static function unconfirmed() :array
    {
        return
        [
            'no body'          => [ null ] ,
            'an empty body'    => [ [] ] ,
            'another word'     => [ [ SessionsController::CONFIRMATION => 'yes' ] ] ,
            'in small letters' => [ [ SessionsController::CONFIRMATION => 'revoke-all' ] ] ,
            'a list'           => [ [ SessionsController::CONFIRMATION => [ 'REVOKE-ALL' ] ] ] ,
            'true'             => [ [ SessionsController::CONFIRMATION => true ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed>|null $body The body of the request.
     */
    #[DataProvider( 'unconfirmed' )]
    public function testWithoutThePhraseNothingIsClosed( ?array $body ) :void
    {
        [ $status , $answer ] = $this->ask( $this->sessionsController( $this->closer() ) , $body ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $status ) ;
        $this->assertSame( ApiReason::CONFIRMATION_REQUIRED , $answer[ Output::REASON ] ?? null ) ;
        $this->assertSame( [] , $this->done ) ;
    }

    public function testTheCallerKeepsTheSessionInUse() :void
    {
        $this->ask( $this->sessionsController( $this->closer() ) , self::CONFIRMED ) ;

        $this->assertSame( [ 'close' , [] , 's1' , 1000 ] , $this->done[ 0 ] ) ;
    }

    public function testACallerWithoutASessionKeepsNone() :void
    {
        $this->ask( $this->sessionsController( $this->closer() ) , self::CONFIRMED , null , null ) ;

        $this->assertSame( [ 'close' , [] , null , null ] , $this->done[ 0 ] ) ;
    }

    public function testTheAnswerCountsTheSessionsAndThoseZitadelDidNotClose() :void
    {
        [ $status , $answer ] = $this->ask( $this->sessionsController( $this->closer() ) , self::CONFIRMED ) ;

        $this->assertSame( HttpStatusCode::OK , $status ) ;
        $this->assertSame( 5 , $answer[ Output::RESULT ][ AuthResponse::REVOKED        ] ?? null ) ;
        $this->assertSame( 2 , $answer[ Output::RESULT ][ AuthResponse::ZITADEL_FAILED ] ?? null ) ;
    }

    /**
     * The base comes first : the accesses are cut even when Zitadel does not answer.
     */
    public function testTheBaseComesFirstThenTheAlertThenZitadel() :void
    {
        $this->ask( $this->sessionsController( $this->closer() , $this->alerter() ) , self::CONFIRMED ) ;

        $this->assertSame( [ 'close' , 'alert' , 'zitadel' ] , array_column( $this->done , 0 ) ) ;
        $this->assertSame( [ 'zitadel' , [ 'a' , 'b' , 'c' ] , SessionsController::ZITADEL_BUDGET ] , $this->done[ 2 ] ) ;
    }

    public function testAFailureOfTheBaseAlertsNobody() :void
    {
        [ $status ] = $this->ask( $this->sessionsController( $this->closer( new RuntimeException( 'base down' ) ) , $this->alerter() ) , self::CONFIRMED ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $status ) ;
        $this->assertSame( [] , $this->done ) ;
    }

    public function testWithoutWhatClosesThemItFails() :void
    {
        [ $status ] = $this->ask( $this->sessionsController() , self::CONFIRMED ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $status ) ;
    }

    /**
     * What tells the team.
     *
     * @return SessionsClosedAlerter
     */
    private function alerter() :SessionsClosedAlerter
    {
        $alerter = $this->createStub( SessionsClosedAlerter::class ) ;

        $alerter->method( 'onAllClosed' )->willReturnCallback( function( ClosedSessions $closed ) :void { $this->done[] = [ 'alert' , $closed->sessions ] ; } ) ;

        return $alerter ;
    }

    /**
     * Asks the closing, and gives its status with its answer.
     *
     * @param SessionsController        $controller The controller.
     * @param array<string, mixed>|null $body       The body.
     * @param string|null               $session    The key of the session of the caller ; `null` : it has none.
     * @param int|null                  $issuedAt   When the token of the caller was issued.
     *
     * @return array{ 0 : int , 1 : array<string, mixed> }
     */
    private function ask( SessionsController $controller , ?array $body , ?string $session = 's1' , ?int $issuedAt = 1000 ) :array
    {
        $request = new ServerRequestFactory()->createServerRequest( 'DELETE' , '/sessions' )
            ->withParsedBody( $body )
            ->withAttribute( CheckJwtAuthentication::ATTR_JWT , (object) [ 'iat' => $issuedAt ] )
            ->withAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY , $session ) ;

        $answer = $controller->deleteAll( $request , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $answer ) ;

        return [ $answer->getStatusCode() , (array) json_decode( (string) $answer->getBody() , true ) ] ;
    }

    /**
     * What closes five sessions, of three sign-ins, of which Zitadel closes one.
     *
     * @param RuntimeException|null $failure What the base throws, if it fails.
     *
     * @return SessionsCloser
     */
    private function closer( ?RuntimeException $failure = null ) :SessionsCloser
    {
        $closer = $this->createStub( SessionsCloser::class ) ;

        $closer->method( 'close' )->willReturnCallback( function( array $spared , ?string $session , ?int $issuedAt ) use ( $failure ) :ClosedSessions
        {
            if( $failure !== null )
            {
                throw $failure ;
            }

            $this->done[] = [ 'close' , $spared , $session , $issuedAt ] ;

            return new ClosedSessions( 5 , 3 , [ 'a' , 'b' , 'c' ] ) ;
        }) ;

        $closer->method( 'tellZitadel' )->willReturnCallback( function( array $sids , ?int $budget ) :int
        {
            $this->done[] = [ 'zitadel' , $sids , $budget ] ;

            return 1 ;
        }) ;

        return $closer ;
    }

    /**
     * The controller under test.
     *
     * @param SessionsCloser|null        $closer  What closes the sessions.
     * @param SessionsClosedAlerter|null $alerter What tells the team.
     *
     * @return SessionsController
     */
    private function sessionsController( ?SessionsCloser $closer = null , ?SessionsClosedAlerter $alerter = null ) :SessionsController
    {
        return new SessionsController( ControllerContainer::create() ,
        [
            ModelParam::MODEL           => $this->createStub( Documents::class ) ,
            SessionsController::ALERTER => $alerter ,
            SessionsController::CLOSER  => $closer ,
        ]) ;
    }
}
