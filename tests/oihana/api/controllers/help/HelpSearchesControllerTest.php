<?php

namespace tests\oihana\api\controllers\help ;

use DateTimeImmutable ;
use InvalidArgumentException ;

use oihana\api\controllers\help\HelpSearchesController ;
use oihana\api\help\HelpInput ;
use oihana\api\help\HelpReader ;
use oihana\api\help\HelpRegister ;
use oihana\api\help\HelpSearch ;
use oihana\api\help\HelpUnansweredSearches ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\help\HelpModel ;
use tests\oihana\api\help\HelpSearchesModel ;
use tests\oihana\api\help\HelpSearchTest ;

use xyz\oihana\schema\enumerations\HelpGuideStatus ;

/**
 * The routes of the searches that no guide answers : the readers tell one, and are never told whether it counts.
 *
 * @package tests\oihana\api\controllers\help
 * @author  Marc Alcaraz
 */
#[CoversClass( HelpSearchesController::class )]
final class HelpSearchesControllerTest extends TestCase
{
    protected function setUp() :void
    {
        $guides = new HelpModel() ;

        $this->online  = new HelpModel( [ 'basket' => [ '_key' => 'basket' , 'status' => HelpGuideStatus::PUBLISHED ] ] ) ;
        $this->store   = new HelpSearchesModel() ;
        $this->options =
        [
            HelpSearchesController::INPUT    => new HelpInput( [ 'fr' , 'en' ] ) ,
            HelpSearchesController::READER   => $reader = new HelpReader( $guides , $guides , 'users.model' , 'fr' , search : new HelpSearch( HelpSearchTest::ANALYZERS , 'parts' ) , online : $this->online ) ,
            HelpSearchesController::REGISTER => new HelpRegister( $guides , $guides , $guides , [ 'fr' , 'en' ] ) ,
            HelpSearchesController::SEARCHES => new HelpUnansweredSearches( $this->store , $reader , clock : static fn() :DateTimeImmutable => new DateTimeImmutable( '2030-01-14T09:41:07Z' ) ) ,
            'languages'                      => [ 'fr' , 'en' ] ,
        ] ;
    }

    /**
     * The guides online.
     */
    private HelpModel $online ;

    /**
     * The options of the controller.
     *
     * @var array<string, mixed>
     */
    private array $options ;

    /**
     * The searches kept, in memory.
     */
    private HelpSearchesModel $store ;

    /**
     * The same answer whether the search counts, a guide answers it, or it is not kept.
     */
    public function testTheAnswerNeverTellsWhetherASearchCounts() :void
    {
        $post = fn( string $search , string $query = 'lang=fr' ) :array => $this->answer( 'post' , body : [ 'search' => $search ] , query : $query ) ;

        $this->assertSame( [ 204 , null ] , $post( 'Comment refaire une facture ?' ) ) ;
        $this->assertSame( [ 204 , null ] , $post( 'paul@exemple.fr' ) ) ;
        $this->assertSame( [ 'refaire facture' ] , array_column( $this->store->rows , 'search' ) ) ;

        $this->assertSame( [ 204 , null ] , $post( 'how do I redo an invoice ?' , 'lang=en' ) ) ;
        $this->assertSame( [ 'en' , 'redo invoice' ] , [ $this->online->asked[ 'lang' ] , array_column( $this->store->rows , 'search' )[ 1 ] ] ) ;

        $this->online->found = [ 'basket' ] ;

        $this->assertSame( [ 204 , null ] , $post( 'panier' ) ) ;
        $this->assertCount( 2 , $this->store->rows ) ;
    }

    public function testWhatIsNotASearchIsRefused() :void
    {
        foreach( [ [] , [ 'search' => '' ] , [ 'search' => str_repeat( 'a' , 101 ) ] ] as $body )
        {
            $refused = $this->answer( 'post' , body : $body ) ;

            $this->assertSame( [ 422 , [ 'search' ] ] , [ $refused[ 0 ] , array_keys( $refused[ 1 ][ 'errors' ] ) ] ) ;
        }

        $this->assertSame( [] , $this->store->rows ) ;
    }

    public function testTheSearchesAreReadByPagesThenRemoved() :void
    {
        foreach( [ 'a' => 2 , 'b' => 3 , 'c' => 12 , 'd' => 5 ] as $key => $count )
        {
            $this->store->rows[ $key ] = [ '_key' => $key , 'count' => $count , 'expiresAt' => '2030-04-15T00:00:00Z' , 'lastSearched' => '2030-01-14' , 'search' => $key ] ;
        }

        $list = $this->answer( 'list' ) ;

        $this->assertSame( [ 200 , 3 , 3 ] , [ $list[ 0 ] , $list[ 1 ][ 'count' ] , $list[ 1 ][ 'total' ] ] ) ;
        $this->assertSame( [ 'c' , 'd' , 'b' ] , array_column( $list[ 1 ][ 'result' ] , '_key' ) ) ;
        $this->assertSame( [ 'count' => 12 , 'lastSearched' => '2030-01-14' , 'search' => 'c' ] , array_intersect_key( $list[ 1 ][ 'result' ][ 0 ] , [ 'count' => 0 , 'expiresAt' => 0 , 'lastSearched' => 0 , 'search' => 0 ] ) ) ;

        $page = $this->answer( 'list' , query : 'limit=1&offset=1' ) ;

        $this->assertSame( [ 1 , 3 , [ 'd' ] ] , [ $page[ 1 ][ 'count' ] , $page[ 1 ][ 'total' ] , array_column( $page[ 1 ][ 'result' ] , '_key' ) ] ) ;

        $this->assertSame( [ 204 , null ] , $this->answer( 'delete' , [ 'id' => 'c' ] ) ) ;
        $this->assertSame( 404 , $this->answer( 'delete' , [ 'id' => 'c' ] )[ 0 ] ) ;
        $this->assertSame( [ 'a' , 'b' , 'd' ] , array_keys( $this->store->rows ) ) ;
    }

    public function testTheMemoryOfTheSearchesIsNeeded() :void
    {
        unset( $this->options[ HelpSearchesController::SEARCHES ] ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $this->answer( 'list' ) ;
    }

    /**
     * Calls a route.
     *
     * @param array<string, string>     $args
     * @param array<string, mixed>|null $body
     *
     * @return array{int, array<string, mixed>|null} The status, and the whole answer.
     */
    private function answer( string $method , array $args = [] , ?array $body = null , string $query = '' ) :array
    {
        parse_str( $query , $params ) ;

        $request    = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://api.example.com/help/searches' )->withQueryParams( $params )->withParsedBody( $body ) ;
        $controller = new HelpSearchesController( ControllerContainer::create( [] ) , $this->options ) ;
        $response   = $controller->{ $method }( $request , new Response() , $args ) ;

        return [ $response->getStatusCode() , json_decode( (string) $response->getBody() , true ) ] ;
    }
}
