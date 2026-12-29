<?php

namespace tests\oihana\api\controllers\auth ;

use InvalidArgumentException ;

use oihana\api\controllers\auth\SessionsController ;
use oihana\api\controllers\auth\traits\CurrentSessionTrait ;
use oihana\api\middlewares\CheckJwtAuthentication ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Documents ;
use oihana\controllers\enums\ControllerParam ;
use oihana\enums\HashAlgorithm ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;
use oihana\medias\enums\MediaRelation ;
use oihana\medias\MediaPortraitFallback ;
use oihana\medias\MediaPortraits ;
use oihana\models\enums\ModelParam ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\PortraitTestCase ;

use xyz\oihana\schema\auth\Session ;
use xyz\oihana\schema\auth\User ;

/**
 * The sessions of every account are listed, with the person each belongs to and the one of the caller told apart.
 *
 * Léa Martin (`73005`) has a photo in the media library ; Paul Morel (`73006`) has none.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( SessionsController::class )]
#[CoversTrait( CurrentSessionTrait::class )]
final class SessionsControllerTest extends PortraitTestCase implements MediaPortraitFallback
{
    /**
     * The persons without a photo in the media library, one list for each reading.
     *
     * @var list<list<string>>
     */
    private array $asked = [] ;

    /**
     * What the model was last asked.
     *
     * @var array<string, mixed>
     */
    private array $captured = [] ;

    /**
     * Gives Léa a photo.
     *
     * @return void
     */
    protected function setUp() :void
    {
        parent::setUp() ;

        $this->portraits->replace( '73005' , $this->photo( 'black' ) ) ;
    }

    /**
     * Nobody has a photo elsewhere : what was asked is kept.
     *
     * @param list<string> $persons The keys of the persons.
     *
     * @return array<array-key, string> The addresses, none here.
     */
    public function addresses( array $persons ) :array
    {
        $this->asked[] = $persons ;

        return [] ;
    }

    public function testTheSessionsOfEveryAccountAreListed() :void
    {
        [ $status , $sessions ] = $this->read( $this->sessionsController( $this->rows() ) , $this->requestFrom() ) ;

        $this->assertSame( HttpStatusCode::OK , $status ) ;
        $this->assertSame( [ 's1' , 's2' , 's3' , 's4' ] , array_column( $sessions , Schema::_KEY ) ) ;
        $this->assertSame( [] , $this->captured[ AQL::CONDITIONS ] ?? [] ) ;
        $this->assertStringNotContainsString( Session::USER_ID , (string) json_encode( $this->captured ) , 'the list is not narrowed to an account' ) ;
    }

    public function testTheSessionOfTheCallerIsToldApart() :void
    {
        $sessions = $this->read( $this->sessionsController( $this->rows() ) , $this->requestFrom( 's2' ) )[ 1 ] ;

        $this->assertSame( [ false , true , false , false ] , array_column( $sessions , Session::CURRENT ) ) ;
    }

    /**
     * A service has no session : none is the current one.
     */
    public function testWithoutASessionNoneIsTheCurrentOne() :void
    {
        $sessions = $this->read( $this->sessionsController( $this->rows() ) , $this->requestFrom() )[ 1 ] ;

        $this->assertSame( [ false , false , false , false ] , array_column( $sessions , Session::CURRENT ) ) ;
    }

    /**
     * The person of a session : an array, as a model gives it, or a user once hydrated.
     *
     * @return array<string, array{0: bool}>
     */
    public static function persons() :array
    {
        return [ 'an array' => [ false ] , 'a user' => [ true ] ] ;
    }

    /**
     * The photo of each person is on their sessions, read once for the whole list ; a session that no longer tells whose it is
     * has nobody.
     */
    #[DataProvider( 'persons' )]
    public function testThePersonsHaveTheirPhoto( bool $hydrated ) :void
    {
        $sessions = $this->read( $this->sessionsController( $this->rows( $hydrated ) , $this->withFallback() ) , $this->requestFrom() )[ 1 ] ;
        $address  = self::USERS . '/73005/image' ;

        $this->assertSame( $address , $sessions[ 0 ][ Session::USER ][ Schema::IMAGE ][ Schema::CONTENT_URL ] ?? null ) ;
        $this->assertSame( $address , $sessions[ 2 ][ Session::USER ][ Schema::IMAGE ][ Schema::CONTENT_URL ] ?? null ) ;
        $this->assertSame( 'Paul' , $sessions[ 1 ][ Session::USER ][ Schema::GIVEN_NAME ] ?? null ) ;
        $this->assertNull( $sessions[ 1 ][ Session::USER ][ Schema::IMAGE ] ?? null ) ;
        $this->assertNull( $sessions[ 3 ][ Session::USER ] ?? null ) ;
        $this->assertCount( 1 , $this->asked ) ;
        $this->assertSame( [ '73006' ] , array_values( array_unique( $this->asked[ 0 ] ) ) ) ;
    }

    public function testWithoutTheOptionNoPhotoIsRead() :void
    {
        $sessions = $this->read( $this->sessionsController( $this->rows() ) , $this->requestFrom() )[ 1 ] ;

        $this->assertStringNotContainsString( '"image"' , (string) json_encode( $sessions ) ) ;
    }

    public function testAnOptionThatReadsNoPhotoIsRefused() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        $this->sessionsController( [] , $this ) ;
    }

    /**
     * `?group=active` answers groups, which are not sessions : nothing is written on them.
     */
    public function testAGroupIsLeftAsItIs() :void
    {
        $groups = [ (object) [ Schema::ACTIVE => true , 'count' => 3 ] , (object) [ Schema::ACTIVE => false , 'count' => 7 ] ] ;

        $this->assertSame
        (
            [ [ Schema::ACTIVE => true , 'count' => 3 ] , [ Schema::ACTIVE => false , 'count' => 7 ] ] ,
            $this->read( $this->sessionsController( $groups ) , $this->requestFrom( 's2' ) )[ 1 ]
        ) ;
    }

    public function testAnEmptyListIsAnEmptyList() :void
    {
        [ $status , $sessions ] = $this->read( $this->sessionsController( [] ) , $this->requestFrom( 's2' ) ) ;

        $this->assertSame( HttpStatusCode::OK , $status ) ;
        $this->assertSame( [] , $sessions ) ;
    }

    /**
     * `current` is no field of the base : the clause is written on the hash of the token, which the answer never holds.
     */
    public function testTheSessionOfTheCallerCanBeLeftOut() :void
    {
        $request = $this->requestFrom( 's2' )
                        ->withHeader( 'Authorization' , 'Bearer mytoken' )
                        ->withQueryParams( [ ControllerParam::FILTER => '{"key":"current","val":false}' ] ) ;

        $hash   = hash( HashAlgorithm::SHA256 , 'mytoken' ) ;
        $answer = $this->sessionsController( $this->rows() )->list( $request , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $answer ) ;
        $this->assertCount( 1 , $this->captured[ AQL::CONDITIONS ] ?? [] ) ;
        $this->assertStringContainsString( Session::TOKEN_HASH . ' != ' , $this->captured[ AQL::CONDITIONS ][ 0 ] ) ;
        $this->assertContains( $hash , $this->captured[ AQL::BINDS ] ?? [] ) ;
        $this->assertStringNotContainsString( $hash , (string) $answer->getBody() ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * A controller whose model answers the given rows.
     *
     * @param array<object> $rows      The sessions the model answers.
     * @param object|null   $portraits What reads the photos, if anything does.
     *
     * @return SessionsController
     */
    private function sessionsController( array $rows , ?object $portraits = null ) :SessionsController
    {
        $model = $this->createStub( Documents::class ) ;

        $model->method( 'foundRows' )->willReturn( count( $rows ) ) ;
        $model->method( 'list'      )->willReturnCallback( function( array $init ) use ( $rows ) :array
        {
            $this->captured = $init ;

            return $rows ;
        }) ;

        return new SessionsController( ControllerContainer::create() , [ ModelParam::MODEL => $model , MediaRelation::PORTRAITS => $portraits ] ) ;
    }

    /**
     * Asks the list, and gives its status with its rows.
     *
     * @param SessionsController     $controller The controller asked.
     * @param ServerRequestInterface $request    The request.
     *
     * @return array{ 0 : int , 1 : array<array-key, mixed> }
     */
    private function read( SessionsController $controller , ServerRequestInterface $request ) :array
    {
        $answer = $controller->list( $request , new Response() ) ;

        $this->assertInstanceOf( ResponseInterface::class , $answer ) ;

        return [ $answer->getStatusCode() , json_decode( (string) $answer->getBody() , true )[ Output::RESULT ] ?? [] ] ;
    }

    /**
     * A request, and the session it comes from.
     *
     * @param string|null $session The key of the session, null when the caller has none.
     *
     * @return ServerRequestInterface
     */
    private function requestFrom( ?string $session = null ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/sessions' )->withAttribute( CheckJwtAuthentication::ATTR_SESSION_KEY , $session ) ;
    }

    /**
     * Two sessions of Léa, one of Paul, and one that no longer tells whose it is, built as a model builds them.
     *
     * @param bool $hydrated Whether each person is a user, rather than an array.
     *
     * @return list<Session>
     */
    private function rows( bool $hydrated = false ) :array
    {
        $row = static function( string $key , ?string $user , ?string $name ) use ( $hydrated ) :Session
        {
            $person = $user === null ? null : [ Schema::_KEY => $user , Schema::GIVEN_NAME => $name ] ;

            return new Session( [ Schema::_KEY => $key , Session::USER => $hydrated && $person !== null ? new User( $person ) : $person ] ) ;
        } ;

        return [ $row( 's1' , '73005' , 'Léa' ) , $row( 's2' , '73006' , 'Paul' ) , $row( 's3' , '73005' , 'Léa' ) , $row( 's4' , null , null ) ] ;
    }

    /**
     * What reads the photos, and asks this test for those the media library does not hold.
     *
     * @return MediaPortraits
     */
    private function withFallback() :MediaPortraits
    {
        return new MediaPortraits
        (
            $this->attacher , $this->recorder() , $this->releaser() , $this->purger() , $this->records , $this->catalogues , $this->users , self::USERS , fallback : $this
        ) ;
    }
}
