<?php

namespace tests\oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionObject ;

use oihana\api\medias\controllers\MediaShareLinksAdminController ;
use oihana\api\medias\MediaShareLinks ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\RequestAttribute ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;
use tests\oihana\api\medias\MediaShareLinksFixtureTrait ;

/**
 * Tests of {@see MediaShareLinksAdminController} : who reads all the share links, and what is told of them.
 *
 * The caller is Lea ({@see self::USER}) ; {@see MediaShareLinksFixtureTrait} says what there is.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareLinksAdminController::class )]
final class MediaShareLinksAdminControllerTest extends TestCase
{
    use MediaAccountsStubTrait ,
        MediaShareLinksFixtureTrait ;

    /**
     * What each reading of the links was asked.
     *
     * @var list<array<mixed>>
     */
    private array $reads = [] ;

    protected function setUp() :void
    {
        $this->openLinks() ;
    }

    /**
     * Lists the links, and returns the status and the body of the answer.
     *
     * @param list<string>          $granted The capabilities of the caller.
     * @param array<string, string> $query   The parameters of the address.
     *
     * @return array{0: int, 1: array<mixed>}
     */
    private function ask( array $granted , array $query = [] , bool $m2m = false ) :array
    {
        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/shares/links' )->withAttribute( RequestAttribute::USER_ID , 'u42' )->withQueryParams( $query ) ;
        $response = $this->controller( $granted , $m2m )->list( $request , new SlimResponse() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;

        return [ $response->getStatusCode() , is_array( $json ) ? $json : [] ] ;
    }

    /**
     * @param list<string> $granted
     */
    private function controller( array $granted , bool $m2m = false ) :MediaShareLinksAdminController
    {
        $model = $this->createStub( Documents::class ) ;

        $model->mock = false ;
        $model->method( 'foundRows'   )->willReturn( 140 ) ;
        $model->method( 'facetCounts' )->willReturn( [ 'status' => [ (object) [ 'value' => 'active' , 'count' => 140 ] ] , 'author' => [ (object) [ 'value' => '73006' , 'count' => 140 ] ] ] ) ;
        $model->method( 'list' )->willReturnCallback( function( array $init = [] ) :array
        {
            $this->reads[] = $init ;

            return $this->records->list() ;
        }) ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $object === '/medias' && $prefix === CapabilityAction::PARAM && in_array( $capability , $granted , true )
        ) ;

        $controller = new MediaShareLinksAdminController( ControllerContainer::create( [ MediaShareLinks::class => $this->links ] ) , [ MediaShareLinksAdminController::LINKS => MediaShareLinks::class ] ) ;
        $reflection = new ReflectionObject( $controller ) ;

        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'model'              )->setValue( $controller , $model ) ;

        return $this->withAccounts( $controller , $m2m ) ;
    }

    /**
     * The links of an answer.
     *
     * @param array{0: int, 1: array<mixed>} $answer
     *
     * @return list<array<mixed>>
     */
    private static function linksIn( array $answer ) :array
    {
        return array_values( array_filter( (array) ( $answer[ 1 ][ 'result' ] ?? [] ) , is_array( ... ) ) ) ;
    }

    /**
     * The names of the objects of the links of an answer.
     *
     * @param array{0: int, 1: array<mixed>} $answer
     *
     * @return list<mixed>
     */
    private static function namesIn( array $answer ) :array
    {
        return array_map( static fn( array $link ) :mixed => ( (array) ( $link[ 'object' ] ?? [] ) )[ 'name' ] ?? null , self::linksIn( $answer ) ) ;
    }

    /**
     * @return array<string, array{0: array<string, string>, 1: int}>
     */
    public static function limits() :array
    {
        return
        [
            'none asked'    => [ [] , 25 ] ,
            'one'           => [ [ 'limit' => '1' ] , 1 ] ,
            'the most'      => [ [ 'limit' => '100' ] , 100 ] ,
            'more'          => [ [ 'limit' => '101' ] , 25 ] ,
            'all at once'   => [ [ 'limit' => '0' ] , 25 ] ,
            'not a number'  => [ [ 'limit' => 'all' ] , 25 ] ,
        ] ;
    }

    public function testTheControllerNeedsTheLinks() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaShareLinksAdminController( ControllerContainer::create() ) ;
    }

    public function testOnlyAUserWhoAdministersTheLinksReadsThem() :void
    {
        $this->link() ;

        $this->assertSame( 403 , $this->ask( [] )[ 0 ] ) ;
        $this->assertSame( 403 , $this->ask( [ 'closed.admin' , 'manage.posters' , 'catalogue.posters' ] )[ 0 ] , 'nothing else opens it' ) ;
        $this->assertSame( 403 , $this->ask( [ 'links.admin' ] , m2m : true )[ 0 ] , 'a service' ) ;
        $this->assertSame( [] , $this->reads , 'nothing is read' ) ;
        $this->assertSame( 200 , $this->ask( [ 'links.admin' ] )[ 0 ] ) ;
    }

    public function testALinkIsServedWithItsStateAndWithoutItsAddress() :void
    {
        $this->link( fields : [ 'password' => 'oak-and-pine' ] , author : '73006' ) ;
        $this->link() ;

        $answer = $this->ask( [ 'links.admin' ] ) ;
        $links  = self::linksIn( $answer ) ;
        $stored = $this->records->links[ '9001' ] ?? [] ;
        $body   = (string) json_encode( $answer[ 1 ] , JSON_UNESCAPED_SLASHES ) ;

        $this->assertSame( [ '9001' , '9002' ] , array_column( $links , '_key' ) ) ;
        $this->assertSame( [ 'active' , 'active' ] , array_column( $links , 'status' ) ) ;
        $this->assertNull( $links[ 0 ][ 'url' ] ?? null ) ;
        $this->assertIsString( $links[ 1 ][ 'url' ] ?? null , 'his own' ) ;
        $this->assertTrue( $links[ 0 ][ 'hasPassword' ] ?? null ) ;
        $this->assertIsString( $stored[ 'password' ] ?? null ) ;
        $this->assertIsString( $stored[ 'salt'     ] ?? null ) ;
        $this->assertStringNotContainsString( $stored[ 'password' ] , $body ) ;
        $this->assertStringNotContainsString( $stored[ 'salt'     ] , $body ) ;
        $this->assertSame( 140 , $answer[ 1 ][ 'total' ] ?? null ) ;
    }

    public function testALinkWhoseObjectIsGoneIsStillListed() :void
    {
        $this->link() ;

        unset( $this->ends[ 'folder' ]->documents[ '200' ] ) ;

        $links = self::linksIn( $this->ask( [ 'links.admin' ] ) ) ;

        $this->assertSame( [ [ 'additionalType' => 'folder' , '_key' => '200' , 'name' => null ] , 'paused' , null ] , [ $links[ 0 ][ 'object' ] ?? null , $links[ 0 ][ 'status' ] ?? null , $links[ 0 ][ 'pauseReason' ] ?? null ] ) ;
    }

    public function testWhatLiesInAClosedFolderIsNotNamed() :void
    {
        $this->linkToPrices( '73006' ) ;
        $this->link( 'media' , '100042' , author : '73006' ) ;

        $this->ends[ 'media' ]->documents[ '100042' ][ 'closedIn' ] = '220' ;

        $this->assertSame( [ null , null ] , self::namesIn( $this->ask( [ 'links.admin' ] ) ) ) ;
        $this->assertSame( [ 'Prices' , null ] , self::namesIn( $this->ask( [ 'links.admin' , 'closed.admin' ] ) ) , 'the folder itself, never what it holds' ) ;

        $this->enter( '73005' ) ;

        $this->assertSame( [ 'Prices' , 'deck.jpg' ] , self::namesIn( $this->ask( [ 'links.admin' ] ) ) , 'to who manages the folder' ) ;
    }

    /**
     * @param array<string, string> $query
     */
    #[DataProvider( 'limits' )]
    public function testAPageIsNeverTheWholeLibrary( array $query , int $expected ) :void
    {
        $this->ask( [ 'links.admin' ] , $query ) ;

        $this->assertSame( $expected , $this->reads[ 0 ][ Arango::LIMIT ] ?? null ) ;
    }

    public function testTheMostRecentComeFirst() :void
    {
        $this->ask( [ 'links.admin' ] ) ;
        $this->ask( [ 'links.admin' ] , [ 'sort' => 'expires' ] ) ;

        $this->assertSame( [ '-created' , 'expires' ] , array_column( $this->reads , Arango::SORT ) ) ;
        $this->assertSame( MediaShareLinks::FIELDS , $this->reads[ 0 ][ Arango::QUERY_FIELDS ] ?? null ) ;
    }

    public function testTheAuthorsCountedAreNamed() :void
    {
        $facets = (array) ( $this->ask( [ 'links.admin' ] , [ 'facetCounts' => 'status,author' ] )[ 1 ][ 'facets' ] ?? [] ) ;

        $this->assertSame( [ [ 'value' => 'active' , 'count' => 140 ] ] , $facets[ 'status' ] ?? null ) ;
        $this->assertSame( [ [ 'value' => '73006' , 'count' => 140 , 'givenName' => null , 'familyName' => null ] ] , $facets[ 'author' ] ?? null ) ;
    }
}
