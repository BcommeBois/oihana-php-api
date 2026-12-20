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
 * Tests of {@see MeMediaSharesController} : the shares the caller receives, himself or through his roles.
 *
 * The caller is the user {@see self::USER}, of the role `sellers`. The folder « Decks » (200) is shared with him, the
 * media `deck.jpg` (100042) with his role, the folder « Paid » (201, of `invoices`) with another user.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MeMediaSharesController::class )]
final class MeMediaSharesControllerTest extends TestCase
{
    use MediaAccountsStubTrait ;

    private MediaShares $shares ;

    protected function setUp() :void
    {
        $folders = new MediaShareEndsModel
        ([
            '200' => [ 'name' => 'Decks' , 'catalogue' => 'posters'  ] ,
            '201' => [ 'name' => 'Paid'  , 'catalogue' => 'invoices' ] ,
        ]) ;

        $medias = new MediaShareEndsModel( [ '100042' => [ 'name' => 'deck.jpg' , 'catalogue' => 'posters' , 'owner' => '1203' , 'trashed' => null ] ] ) ;

        $users = new MediaShareEndsModel
        ([
            self::USER       => [ 'givenName' => 'Paul' , 'familyName' => 'Martin' , 'status' => 'active' ] ,
            self::OTHER_USER => [ 'givenName' => 'Zoe'  , 'familyName' => 'Roux'   , 'status' => 'active' ] ,
        ]) ;

        $this->shares = new MediaShares
        (
            new MediaSharesModel() ,
            [ 'folder' => $folders , 'media' => $medias , 'user' => $users , 'role' => new MediaShareEndsModel( [ 'sellers' => [ 'name' => 'Sellers' ] ] ) ] ,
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

        $reflection = new ReflectionClass( MeMediaSharesController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $reflection->getProperty( 'baseUrl' )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'shares'  )->setValue( $controller , $this->shares ) ;

        $response = $this->withAccounts( $controller , $m2m )->list( $request , new SlimResponse() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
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
        $this->assertSame( [ '200' ]    , self::objects( $this->ask( [ 'type' => 'folder' ] ) ) ) ;
        $this->assertSame( [ '100042' ] , self::objects( $this->ask( [ 'type' => 'media' ] ) ) ) ;
        $this->assertSame( []           , self::objects( $this->ask( [ 'catalogue' => 'invoices' ] ) ) ) ;
        $this->assertSame( 422 , $this->ask( [ 'type' => 'shop' ] )->getStatusCode() ) ;
    }

    public function testAServiceReceivesNoShare() :void
    {
        $this->assertSame( 401 , $this->ask( m2m : true )->getStatusCode() ) ;
    }
}
