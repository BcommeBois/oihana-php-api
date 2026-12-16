<?php

namespace tests\oihana\api\middlewares ;

use oihana\api\enums\ApiReason ;
use oihana\api\middlewares\CheckJwtAuthentication ;
use oihana\api\middlewares\ServicePagination ;

use oihana\enums\http\HttpStatusCode ;
use oihana\enums\Output ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;
use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use ReflectionClass ;
use ReflectionException ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;

/**
 * Tests for the ServicePagination middleware.
 *
 * Uses reflection to bypass the DI-heavy parent constructor and set the
 * bounds directly : a page from 1 to 500, an offset from 0 to 100 000.
 */
#[CoversClass( ServicePagination::class )]
#[AllowMockObjectsWithoutExpectations]
class ServicePaginationTest extends TestCase
{
    public function testTheConstructorReadsItsBounds() :void
    {
        $middleware = new ServicePagination( ControllerContainer::create() , [ ServicePagination::MIN_LIMIT => 5 , ServicePagination::MAX_LIMIT => 50 , ServicePagination::MAX_OFFSET => 100 ] ) ;
        $read = fn( string $property ) :mixed => new ReflectionClass( $middleware )->getProperty( $property )->getValue( $middleware ) ;

        $this->assertSame( 5   , $read( 'minLimit'  ) ) ;
        $this->assertSame( 50  , $read( 'maxLimit'  ) ) ;
        $this->assertSame( 100 , $read( 'maxOffset' ) ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function acceptedServiceQueries() :array
    {
        return
        [
            'no pagination'          => [ [] ] ,
            'smallest page'          => [ [ 'limit' => '1'      ] ] ,
            'page of the harvesters' => [ [ 'limit' => '200'    ] ] ,
            'largest page'           => [ [ 'limit' => '500'    ] ] ,
            'first offset'           => [ [ 'offset' => '0'     ] ] ,
            'deep offset'            => [ [ 'limit' => '200' , 'offset' => '14000' ] ] ,
            'largest offset'         => [ [ 'offset' => '100000' ] ] ,
        ] ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusedServiceQueries() :array
    {
        return
        [
            'whole collection'        => [ [ 'limit' => '0'       ] , ApiReason::LIMIT_OUT_OF_RANGE  ] ,
            'negative page'           => [ [ 'limit' => '-1'      ] , ApiReason::LIMIT_OUT_OF_RANGE  ] ,
            'page above the ceiling'  => [ [ 'limit' => '501'     ] , ApiReason::LIMIT_OUT_OF_RANGE  ] ,
            'page not an integer'     => [ [ 'limit' => 'abc'     ] , ApiReason::LIMIT_OUT_OF_RANGE  ] ,
            'empty page'              => [ [ 'limit' => ''        ] , ApiReason::LIMIT_OUT_OF_RANGE  ] ,
            'page as an array'        => [ [ 'limit' => [ '10' ]  ] , ApiReason::LIMIT_OUT_OF_RANGE  ] ,
            'negative offset'         => [ [ 'offset' => '-1'     ] , ApiReason::OFFSET_OUT_OF_RANGE ] ,
            'offset not an integer'   => [ [ 'offset' => 'x'      ] , ApiReason::OFFSET_OUT_OF_RANGE ] ,
            'offset above the ceiling'=> [ [ 'offset' => '100001' ] , ApiReason::OFFSET_OUT_OF_RANGE ] ,
        ] ;
    }

    #[DataProvider( 'acceptedServiceQueries' )]
    public function testServiceQueryWithinTheBoundsPassesThrough( array $query ) :void
    {
        $response = $this->createMiddleware()->process( $this->createRequest( $query , CheckJwtAuthentication::AUTH_TYPE_M2M ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    #[DataProvider( 'refusedServiceQueries' )]
    public function testServiceQueryOutOfTheBoundsIsRefusedWithItsReason( array $query , string $reason ) :void
    {
        $response = $this->createMiddleware()->process( $this->createRequest( $query , CheckJwtAuthentication::AUTH_TYPE_M2M ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;
        $this->assertSame( $reason , $this->reasonOf( $response ) ) ;
    }

    public function testRefusalGivesTheBoundsOfThePage() :void
    {
        $response = $this->createMiddleware()->process( $this->createRequest( [ 'limit' => '0' ] , CheckJwtAuthentication::AUTH_TYPE_M2M ) , $this->createHandler() ) ;

        $this->assertStringContainsString( 'from 1 to 500' , (string) $response->getBody() ) ;
    }

    public function testLimitIsCheckedBeforeTheOffset() :void
    {
        $response = $this->createMiddleware()->process( $this->createRequest( [ 'limit' => '0' , 'offset' => '-1' ] , CheckJwtAuthentication::AUTH_TYPE_M2M ) , $this->createHandler() ) ;

        $this->assertSame( ApiReason::LIMIT_OUT_OF_RANGE , $this->reasonOf( $response ) ) ;
    }

    public function testUserSessionKeepsTheWholeCollection() :void
    {
        $response = $this->createMiddleware()->process( $this->createRequest( [ 'limit' => '0' , 'offset' => '-1' ] , CheckJwtAuthentication::AUTH_TYPE_PKCE ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    public function testAnonymousRequestPassesThrough() :void
    {
        $response = $this->createMiddleware()->process( $this->createRequest( [ 'limit' => '0' ] , null ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testInitializeBoundsNeverLetsTheSmallestPageBelowOne() :void
    {
        $middleware = $this->createMiddleware()->initializeBounds( [ ServicePagination::MIN_LIMIT => 0 , ServicePagination::MAX_LIMIT => 500 ] ) ;

        $response = $middleware->process( $this->createRequest( [ 'limit' => '0' ] , CheckJwtAuthentication::AUTH_TYPE_M2M ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testInitializeBoundsKeepsTheDefaultsOfAnInvalidConfiguration() :void
    {
        $middleware = $this->createMiddleware()->initializeBounds( [ ServicePagination::MAX_LIMIT => '500' , ServicePagination::MAX_OFFSET => -1 ] ) ;

        $page   = $middleware->process( $this->createRequest( [ 'limit'  => '500'    ] , CheckJwtAuthentication::AUTH_TYPE_M2M ) , $this->createHandler() ) ;
        $offset = $middleware->process( $this->createRequest( [ 'offset' => '100000' ] , CheckJwtAuthentication::AUTH_TYPE_M2M ) , $this->createHandler() ) ;

        $this->assertSame( HttpStatusCode::OK , $page  ->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::OK , $offset->getStatusCode() ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testInitializeBoundsReadsTheBoundsOfTheConfiguration() :void
    {
        $middleware = $this->createMiddleware()->initializeBounds( [ ServicePagination::MAX_LIMIT => 50 , ServicePagination::MAX_OFFSET => 1000 ] ) ;

        $page   = $middleware->process( $this->createRequest( [ 'limit'  => '51'   ] , CheckJwtAuthentication::AUTH_TYPE_M2M ) , $this->createHandler() ) ;
        $offset = $middleware->process( $this->createRequest( [ 'offset' => '1001' ] , CheckJwtAuthentication::AUTH_TYPE_M2M ) , $this->createHandler() ) ;

        $this->assertSame( ApiReason::LIMIT_OUT_OF_RANGE  , $this->reasonOf( $page   ) ) ;
        $this->assertSame( ApiReason::OFFSET_OUT_OF_RANGE , $this->reasonOf( $offset ) ) ;
    }

    /**
     * Creates a handler that always answers 200. Used to confirm the
     * request was forwarded (vs refused with 400).
     */
    private function createHandler() :RequestHandlerInterface
    {
        $handler = $this->createMock( RequestHandlerInterface::class ) ;
        $handler->method( 'handle' )->willReturn( new Response( HttpStatusCode::OK ) ) ;

        return $handler ;
    }

    /**
     * Creates a ServicePagination middleware with the given bounds,
     * bypassing the parent constructor.
     *
     * @throws ReflectionException
     */
    private function createMiddleware( int $minLimit = 1 , int $maxLimit = 500 , int $maxOffset = 100000 ) :ServicePagination
    {
        $ref        = new ReflectionClass( ServicePagination::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'minLimit'  )->setValue( $middleware , $minLimit  ) ;
        $ref->getProperty( 'maxLimit'  )->setValue( $middleware , $maxLimit  ) ;
        $ref->getProperty( 'maxOffset' )->setValue( $middleware , $maxOffset ) ;

        return $middleware ;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function createRequest( array $query , ?string $authType ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://example.test/products' )->withQueryParams( $query ) ;

        return $authType === null ? $request : $request->withAttribute( CheckJwtAuthentication::ATTR_AUTH_TYPE , $authType ) ;
    }

    private function reasonOf( ResponseInterface $response ) :?string
    {
        $body = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $body ) ? ( $body[ Output::REASON ] ?? null ) : null ;
    }
}
