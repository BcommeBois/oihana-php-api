<?php

namespace tests\oihana\api\controllers\privacy ;

use InvalidArgumentException ;

use oihana\api\controllers\privacy\PrivacyController ;
use oihana\api\middlewares\Idempotency ;
use oihana\api\privacy\PrivacyKind ;
use oihana\api\privacy\PrivacyPlace ;
use oihana\api\privacy\PrivacyReader ;
use oihana\api\privacy\PrivacyRegistry ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\http\RequestAttribute ;
use oihana\middleware\idempotency\IdempotencyRecord ;
use oihana\middleware\idempotency\IdempotencyStore ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\privacy\PrivacyModel ;

/**
 * The routes by which somebody answers a person who asks what is kept about them. Nadia has an account, `42`, and one session.
 *
 * @package tests\oihana\api\controllers\privacy
 * @author  Marc Alcaraz
 */
#[CoversClass( PrivacyController::class )]
final class PrivacyControllerTest extends TestCase
{
    /**
     * The accounts.
     */
    private PrivacyModel $users ;

    protected function setUp() :void
    {
        $this->users = new PrivacyModel( 'users' , static fn() :array => [ (object) [ '_key' => '42' , 'name' => 'Nadia Exemple' ] ] ) ;
    }

    public function testASearchProposesTheRecordsThatHaveTheAddress() :void
    {
        [ $code , $body ] = $this->call( 'postSearch' , [ 'email' => 'Nadia@example.com' ] ) ;

        $this->assertSame( 200 , $code ) ;
        $this->assertSame( [ 'users' => [ 'rows' => [ [ '_key' => '42' , 'name' => 'Nadia Exemple' ] ] , 'more' => false ] ] , $body[ 'result' ] ) ;
        $this->assertSame( [ '(LOWER(doc.email) == "nadia@example.com")' ] , $this->users->conditions() ) ;
    }

    public function testASearchProposesTheRecordsThatHaveTheName() :void
    {
        $this->assertSame( 200 , $this->call( 'postSearch' , [ 'name' => 'Nadia' ] )[ 0 ] ) ;
        $this->assertSame( [ '%Nadia%' ] , array_values( $this->users->listed[ 0 ][ Arango::BINDS ] ) ) ;
    }

    public function testTheReportCountsAndTheExportShows() :void
    {
        $before = gmdate( 'Y-m-d' ) ;
        $chosen = [ 'users' => [ '42' ] , 'email' => 'nadia@example.com' ] ;

        [ $reported , $report ] = $this->call( 'postReport' , $chosen ) ;
        [ $exported , $export ] = $this->call( 'postExport' , $chosen ) ;

        $this->assertSame( [ 200 , 200 ] , [ $reported , $exported ] ) ;

        foreach( [ $report , $export ] as $body )
        {
            $this->assertSame( [ 'created' , 'places' , 'excluded' ] , array_keys( $body[ 'result' ] ) ) ;
            $this->assertStringStartsWith( $before , $body[ 'result' ][ 'created' ] ) ;
            $this->assertSame( [ [ 'en' => 'The backups.' ] ] , $body[ 'result' ][ 'excluded' ] ) ;
            $this->assertSame( [ 'sessions' ] , array_column( $body[ 'result' ][ 'places' ] , 'name' ) ) ;
            $this->assertSame( [ 1 ] , array_column( $body[ 'result' ][ 'places' ] , 'total' ) ) ;
        }

        $this->assertArrayNotHasKey( 'rows' , $report[ 'result' ][ 'places' ][ 0 ] ) ;
        $this->assertSame( [ [ 'ip' => '192.0.2.1' ] ] , $export[ 'result' ][ 'places' ][ 0 ][ 'rows' ] ) ;
    }

    /**
     * @param array<array-key, mixed>|null $body
     */
    #[DataProvider( 'refusals' )]
    public function testARefusalTellsWhatIsWrongByField( string $method , ?array $body , string $field ) :void
    {
        [ $code , $answer ] = $this->call( $method , $body ) ;

        $this->assertSame( [ 422 , [ $field ] ] , [ $code , array_keys( $answer[ 'errors' ] ) ] ) ;
        $this->assertArrayNotHasKey( 'result' , $answer ) ;
    }

    /**
     * @return array<string, array{ string , array<array-key, mixed>|null , string }>
     */
    public static function refusals() :array
    {
        return
        [
            'a search without a body'   => [ 'postSearch' , null                     , 'email'     ] ,
            'a report about nobody'     => [ 'postReport' , []                       , 'email'     ] ,
            'an export about nobody'    => [ 'postExport' , []                       , 'email'     ] ,
            'a report about a stranger' => [ 'postReport' , [ 'users' => [ '999' ] ] , 'users.999' ] ,
            'an export of a stranger'   => [ 'postExport' , [ 'users' => [ '999' ] ] , 'users.999' ] ,
            'a kind nobody declared'    => [ 'postExport' , [ 'robots' => [ '1' ] ]  , 'robots'    ] ,
        ] ;
    }

    /**
     * 🔑 The data of a person stay nowhere on the way : no cache keeps an answer, a refusal included.
     */
    public function testNoAnswerIsKeptOnTheWay() :void
    {
        foreach( [ 'postSearch' , 'postReport' , 'postExport' ] as $method )
        {
            foreach( [ $method === 'postSearch' ? [ 'name' => 'Nadia' ] : [ 'users' => [ '42' ] ] , [] ] as $body )
            {
                $this->assertSame( 'no-store' , $this->answer( $method , $body )->getHeaderLine( HttpHeader::CACHE_CONTROL ) , $method ) ;
            }
        }
    }

    /**
     * 🔑 A client may send an `Idempotency-Key` with every write : the base must not keep an export for seven days.
     */
    public function testAnExportWithAKeyIsNotKeptInTheBase() :void
    {
        $store = $this->createMock( IdempotencyStore::class ) ;
        $store->expects( $this->never() )->method( 'begin' ) ;
        $store->expects( $this->never() )->method( 'complete' ) ;

        $middleware = new Idempotency( ControllerContainer::create() ,
        [
            Idempotency::ENABLED        => true ,
            Idempotency::EXCLUDED_PATHS => [ '/privacy/*' ] ,
            Idempotency::STORE          => $store ,
        ]) ;

        $handler = new class( fn( ServerRequestInterface $request ) :ResponseInterface => $this->controller()->postExport( $request , new Response() ) ) implements RequestHandlerInterface
        {
            public function __construct( private readonly mixed $action ) {}

            public function handle( ServerRequestInterface $request ) :ResponseInterface
            {
                return ( $this->action )( $request ) ;
            }
        } ;

        $request = $this->request( 'postExport' , [ 'users' => [ '42' ] ] )
                        ->withHeader( HttpHeader::IDEMPOTENCY_KEY , 'key-1' )
                        ->withAttribute( RequestAttribute::USER_ID , 'marie' ) ;

        $this->assertSame( 200 , $middleware->process( $request , $handler )->getStatusCode() ) ;
    }

    public function testWithoutAResponseTheDataAreReturned() :void
    {
        $data = $this->controller()->postReport( $this->request( 'postReport' , [ 'users' => [ '42' ] ] ) ) ;

        $this->assertIsArray( $data ) ;
        $this->assertSame( 1 , $data[ 'places' ][ 0 ][ 'total' ] ) ;
    }

    public function testTheReaderIsNeeded() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new PrivacyController( ControllerContainer::create() ) ;
    }

    /**
     * @param array<array-key, mixed>|null $body
     */
    private function answer( string $method , ?array $body ) :ResponseInterface
    {
        return $this->controller()->{ $method }( $this->request( $method , $body ) , new Response() ) ;
    }

    /**
     * @param array<array-key, mixed>|null $body
     *
     * @return array{ int , array<string, mixed> }
     */
    private function call( string $method , ?array $body ) :array
    {
        $response = $this->answer( $method , $body ) ;

        return [ $response->getStatusCode() , json_decode( (string) $response->getBody() , true ) ] ;
    }

    private function controller() :PrivacyController
    {
        $sessions = new PrivacyModel( 'sessions' , static fn( array $init ) :array => isset( $init[ Arango::COLLECT ] ) ? [ (object) [ 'total' => 1 ] ] : [ (object) [ 'ip' => '192.0.2.1' ] ] ) ;

        $registry = new PrivacyRegistry
        (
            kinds    : [ 'users' => new PrivacyKind( $this->users , emails : [ 'email' ] , searchable : [ 'name' ] ) ] ,
            places   : [ new PrivacyPlace( 'sessions' , $sessions , [ 'userId' => 'users' ] , [ 'ip' => Filter::DEFAULT ] ) ] ,
            excluded : [ [ 'en' => 'The backups.' ] ]
        ) ;

        return new PrivacyController( ControllerContainer::create() , [ PrivacyController::READER => new PrivacyReader( $registry ) ] ) ;
    }

    /**
     * @param array<array-key, mixed>|null $body
     */
    private function request( string $method , ?array $body ) :ServerRequestInterface
    {
        $path = strtolower( substr( $method , 4 ) ) ;

        return new ServerRequestFactory()->createServerRequest( 'POST' , 'https://api.example.com/privacy/' . $path )->withParsedBody( $body ) ;
    }
}
