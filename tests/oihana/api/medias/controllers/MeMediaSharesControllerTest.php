<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;

use oihana\api\medias\controllers\MeMediaSharesController ;
use oihana\api\medias\MediaShares ;
use oihana\enums\http\RequestAttribute ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;
use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaSharesModel ;

/**
 * Tests of {@see MeMediaSharesController} : the shares the caller receives, himself or through his roles, and one of
 * them.
 *
 * The caller is the user {@see self::USER}, of the role `sellers`. The folder « Decks » (200) is shared with him (the
 * share 9000), the media `deck.jpg` (100042) with his role (9001), the folder « Paid » (201, of `invoices`) with another
 * user (9002).
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MeMediaSharesController::class )]
final class MeMediaSharesControllerTest extends TestCase
{
    use MediaAccountsStubTrait ;

    private MediaSharesModel $edges ;

    private MediaShareEndsModel $folders ;

    private MediaShareEndsModel $medias ;

    private MediaShares $shares ;

    protected function setUp() :void
    {
        $this->edges = new MediaSharesModel() ;

        $this->folders = new MediaShareEndsModel
        ([
            '200' => [ 'name' => 'Decks' , 'catalogue' => 'posters'  ] ,
            '201' => [ 'name' => 'Paid'  , 'catalogue' => 'invoices' ] ,
        ]) ;

        $this->medias = new MediaShareEndsModel( [ '100042' => [ 'name' => 'deck.jpg' , 'catalogue' => 'posters' , 'owner' => '1203' , 'trashed' => null ] ] ) ;

        $users = new MediaShareEndsModel
        ([
            self::USER       => [ 'givenName' => 'Paul' , 'familyName' => 'Martin' , 'status' => 'active' ] ,
            self::OTHER_USER => [ 'givenName' => 'Zoe'  , 'familyName' => 'Roux'   , 'status' => 'active' ] ,
        ]) ;

        $this->shares = new MediaShares
        (
            $this->edges ,
            [ 'folder' => $this->folders , 'media' => $this->medias , 'user' => $users , 'role' => new MediaShareEndsModel( [ 'sellers' => [ 'name' => 'Sellers' ] ] ) ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel( edges : [ [ '_from' => 'users/' . self::USER , '_to' => 'roles/sellers' ] ] ) ,
            static fn() :string => '2027-01-12T08:00:00.000Z'
        ) ;

        $decks = $this->shares->object( 'folder' , '200' ) ;
        $deck  = $this->shares->object( 'media'  , '100042' ) ;
        $paid  = $this->shares->object( 'folder' , '201' ) ;

        $this->assertIsObject( $decks ) ;
        $this->assertIsObject( $deck ) ;
        $this->assertIsObject( $paid ) ;

        $this->shares->create( 'folder' , $decks , 'user' , self::USER       , [ 'role' => 'view' ] , '1203' ) ;
        $this->shares->create( 'media'  , $deck  , 'role' , 'sellers'        , [ 'role' => 'view' ] , '1203' ) ;
        $this->shares->create( 'folder' , $paid  , 'user' , self::OTHER_USER , [ 'role' => 'view' ] , '1203' ) ;
    }

    /**
     * Asks the shares of the caller.
     *
     * @param array<string, string> $query
     */
    private function ask( array $query = [] , bool $m2m = false ) :Response
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/me/shares' )
            ->withAttribute( RequestAttribute::USER_ID , 'u42' )
            ->withQueryParams( $query ) ;

        $response = $this->withAccounts( $this->controller() , $m2m )->list( $request , new SlimResponse() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Asks one share the caller receives.
     */
    private function askOne( string $key , bool $m2m = false ) :Response
    {
        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , '/me/shares/' . $key )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;
        $response = $this->withAccounts( $this->controller() , $m2m )->get( $request , new SlimResponse() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * The controller.
     */
    private function controller() :MeMediaSharesController
    {
        $reflection = new ReflectionClass( MeMediaSharesController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $reflection->getProperty( 'baseUrl' )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'shares'  )->setValue( $controller , $this->shares ) ;

        return $controller ;
    }

    /**
     * Decodes the body of a response.
     *
     * @return array<mixed>
     */
    private static function json( Response $response ) :array
    {
        $json = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $json ) ? $json : [] ;
    }

    /**
     * The objects of the shares of a response.
     *
     * @return list<mixed>
     */
    private static function objects( Response $response ) :array
    {
        $json   = json_decode( (string) $response->getBody() , true ) ;
        $result = is_array( $json ) && is_array( $json[ 'result' ] ?? null ) ? $json[ 'result' ] : [] ;

        return array_values( array_map( static fn( mixed $share ) :mixed => is_array( $share ) ? ( $share[ 'object' ][ '_key' ] ?? null ) : null , $result ) ) ;
    }

    public function testAUserReadsHisSharesAndThoseOfHisRolesTheMostRecentFirst() :void
    {
        $response = $this->ask() ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( [ '100042' , '200' ] , self::objects( $response ) ) ;
    }

    public function testTheSharesAreFilteredByTypeAndCatalogue() :void
    {
        $this->assertSame( [ '200' ]    , self::objects( $this->ask( [ 'additionalType' => 'folder' ] ) ) ) ;
        $this->assertSame( [ '100042' ] , self::objects( $this->ask( [ 'additionalType' => 'media' ] ) ) ) ;
        $this->assertSame( []           , self::objects( $this->ask( [ 'catalogue' => 'invoices' ] ) ) ) ;
        $this->assertSame( 422 , $this->ask( [ 'additionalType' => 'shop' ] )->getStatusCode() ) ;
        $this->assertSame( [ '100042' , '200' ] , self::objects( $this->ask( [ 'type' => 'folder' ] ) ) , 'no filter has that name' ) ;
    }

    public function testAServiceReceivesNoShare() :void
    {
        $this->assertSame( 401 , $this->ask( m2m : true )->getStatusCode() ) ;
    }

    public function testAUserReadsAShareMadeToHimOrToHisRole() :void
    {
        $mine = $this->askOne( '9000' ) ;
        $role = $this->askOne( '9001' ) ;

        $this->assertSame( 200 , $mine->getStatusCode() ) ;
        $this->assertSame( [ 'additionalType' => 'folder' , '_key' => '200' , 'name' => 'Decks' , 'color' => null ] , self::json( $mine )[ 'result' ][ 'object' ] ?? null ) ;
        $this->assertSame( 'active' , self::json( $mine )[ 'result' ][ 'status' ] ?? null ) ;
        $this->assertSame( 200 , $role->getStatusCode() ) ;
        $this->assertSame( [ 'additionalType' => 'role' , '_key' => 'sellers' , 'name' => 'Sellers' , 'alternateName' => null , 'color' => null ] , self::json( $role )[ 'result' ][ 'recipient' ] ?? null ) ;
    }

    public function testAnEndedShareStillKeptIsReadAsEnded() :void
    {
        $this->edges->edges[ '9000' ][ 'expires' ] = '2027-01-10T08:00:00.000Z' ;

        $response = $this->askOne( '9000' ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( 'expired' , self::json( $response )[ 'result' ][ 'status' ] ?? null ) ;
    }

    public function testTheShareOfAnotherSaysNothingOfIt() :void
    {
        $response = $this->askOne( '9002' ) ;
        $json     = self::json( $response ) ;

        $this->assertSame( 403 , $response->getStatusCode() ) ;
        $this->assertSame( 'notRecipient' , $json[ 'reason' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'result' , $json ) ;
        $this->assertStringNotContainsString( 'Paid' , (string) $response->getBody() ) ;
    }

    public function testAShareGoneIsNotFoundAndAServiceReadsNone() :void
    {
        $this->assertSame( 404 , $this->askOne( '404' )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->askOne( '' )->getStatusCode() ) ;
        $this->assertSame( 401 , $this->askOne( '9000' , m2m : true )->getStatusCode() ) ;
    }

    public function testASharePausedByAClosedFolderIsNotTold() :void
    {
        $keys = array_keys( $this->edges->edges ) ;

        $this->folders->documents[ '200' ][ 'closedIn' ] = '200' ;
        $this->medias->documents[ '100042' ][ 'closedIn' ] = '200' ;

        $this->assertSame( [ '200' ] , self::objects( $this->ask() ) , 'the folder shared with him stays, the media shared with his role goes' ) ;
        $this->assertSame( 200 , $this->askOne( (string) $keys[ 0 ] )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->askOne( (string) $keys[ 1 ] )->getStatusCode() ) ;
    }
}
