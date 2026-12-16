<?php

namespace tests\oihana\api\middlewares ;

use DI\Container ;

use Memcached ;

use oihana\api\auth\m2m\ServiceCall ;
use oihana\api\enums\ApiReason ;
use oihana\api\middlewares\CheckJwtAuthentication ;
use oihana\api\middlewares\RateLimit ;
use oihana\api\middlewares\ServiceRateLimit ;
use oihana\enums\http\HttpHeader ;
use oihana\enums\Output ;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations ;
use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ServerRequestInterface ;
use Psr\Http\Server\RequestHandlerInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

/**
 * Tests for the ServiceRateLimit middleware : the quota of a service account,
 * counted once its token is verified (ANOMALIES A-053).
 */
#[CoversClass( ServiceRateLimit::class )]
#[AllowMockObjectsWithoutExpectations]
class ServiceRateLimitTest extends TestCase
{
    /**
     * In-memory counter storage simulating Memcached.
     *
     * @var array<string,int>
     */
    private array $store = [] ;

    /**
     * How many requests reached the next handler.
     */
    private int $handled = 0 ;

    /**
     * Creates a ServiceRateLimit over an in-memory Memcached.
     *
     * @param array<string,mixed> $init Overrides the default `$init`.
     */
    private function createMiddleware( array $init = [] , ?Container $container = null ) :ServiceRateLimit
    {
        return new ServiceRateLimit( $container ?? new Container() , $init +
        [
            ServiceRateLimit::ENABLED   => true ,
            ServiceRateLimit::MEMCACHED => $this->createMemcached() ,
            ServiceRateLimit::RULE      => [ RateLimit::LIMIT => 3 , RateLimit::WINDOW => 60 ] ,
        ]) ;
    }

    /**
     * Creates a Memcached double : `add()` creates a counter once, `increment()` answers `false` on an absent one.
     */
    private function createMemcached() :Memcached
    {
        $memcached = $this->createMock( Memcached::class ) ;

        $memcached->method( 'add' )->willReturnCallback
        (
            function( string $key , mixed $value ) :bool
            {
                if( isset( $this->store[ $key ] ) )
                {
                    return false ;
                }

                $this->store[ $key ] = is_int( $value ) ? $value : 1 ;
                return true ;
            }
        ) ;

        $memcached->method( 'increment' )->willReturnCallback
        (
            fn( string $key ) :int|false => isset( $this->store[ $key ] ) ? ++$this->store[ $key ] : false
        ) ;

        return $memcached ;
    }

    /**
     * Creates a handler answering `200`, counting the requests it receives.
     */
    private function createHandler() :RequestHandlerInterface
    {
        $handler = $this->createMock( RequestHandlerInterface::class ) ;

        $handler->method( 'handle' )->willReturnCallback
        (
            function() :Response
            {
                $this->handled++ ;
                return new Response( 200 ) ;
            }
        ) ;

        return $handler ;
    }

    /**
     * Creates a request with the authentication type written by CheckJwtAuthentication.
     */
    private function createRequest( ?string $authType = CheckJwtAuthentication::AUTH_TYPE_M2M ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/products' )
                                         ->withAttribute( CheckJwtAuthentication::ATTR_AUTH_TYPE , $authType ) ;
    }

    /**
     * Creates the record of a service whose token was verified.
     */
    private function verified( string $key ) :ServiceCall
    {
        return new ServiceCall()->identify( $key , 'service-example' ) ;
    }

    /**
     * The keys of the counters written in Memcached.
     *
     * @return list<string>
     */
    private function counterKeys() :array
    {
        return array_keys( $this->store ) ;
    }

    public function testAnAdmittedServiceIsCountedUnderItsKey() :void
    {
        $middleware = $this->createMiddleware([ ServiceRateLimit::SERVICE_CALL => $this->verified( 'svc-42' ) ]) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertCount( 1 , $this->counterKeys() ) ;
        $this->assertMatchesRegularExpression( '/^ratelimit:m2m:svc-42:\d+$/' , $this->counterKeys()[ 0 ] ) ;
        $this->assertSame( '3' , $response->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT     ) ) ;
        $this->assertSame( '2' , $response->getHeaderLine( HttpHeader::X_RATELIMIT_REMAINING ) ) ;
    }

    public function testTheResetHeaderIsTheEndOfTheWindow() :void
    {
        $middleware = $this->createMiddleware([ ServiceRateLimit::SERVICE_CALL => $this->verified( 'svc-42' ) ]) ;

        $before   = time() ;
        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;
        $reset    = (int) $response->getHeaderLine( HttpHeader::X_RATELIMIT_RESET ) ;

        $this->assertSame( 0 , $reset % 60 , 'a window starts on a multiple of its length' ) ;
        $this->assertGreaterThan( $before , $reset ) ;
        $this->assertLessThanOrEqual( time() + 60 , $reset ) ;
        $this->assertSame( 'ratelimit:m2m:svc-42:' . ( $reset - 60 ) , $this->counterKeys()[ 0 ] ) ;
    }

    public function testAServiceOverItsQuotaIsAnswered429() :void
    {
        $middleware = $this->createMiddleware([ ServiceRateLimit::SERVICE_CALL => $this->verified( 'svc-42' ) ]) ;
        $handler    = $this->createHandler() ;

        for( $i = 0 ; $i < 3 ; $i++ )
        {
            $this->assertSame( 200 , $middleware->process( $this->createRequest() , $handler )->getStatusCode() ) ;
        }

        $refused = $middleware->process( $this->createRequest() , $handler ) ;
        $body    = json_decode( (string) $refused->getBody() , true ) ;

        $this->assertSame( 429 , $refused->getStatusCode() ) ;
        $this->assertSame( 3 , $this->handled , 'the call over the quota never reaches the handler' ) ;
        $this->assertIsArray( $body ) ;
        $this->assertSame( ApiReason::RATE_LIMITED , $body[ Output::REASON ] ?? null ) ;
        $this->assertSame( '0' , $refused->getHeaderLine( HttpHeader::X_RATELIMIT_REMAINING ) ) ;
        $this->assertGreaterThanOrEqual( 1 , (int) $refused->getHeaderLine( HttpHeader::RETRY_AFTER ) ) ;
    }

    public function testTwoServicesHaveTwoCounters() :void
    {
        $first  = $this->createMiddleware([ ServiceRateLimit::SERVICE_CALL => $this->verified( 'svc-A' ) ]) ;
        $second = $this->createMiddleware([ ServiceRateLimit::SERVICE_CALL => $this->verified( 'svc-B' ) ]) ;
        $handler = $this->createHandler() ;

        for( $i = 0 ; $i < 4 ; $i++ )
        {
            $first->process( $this->createRequest() , $handler ) ;
        }

        $this->assertSame( 200 , $second->process( $this->createRequest() , $handler )->getStatusCode() ) ;
        $this->assertCount( 2 , $this->counterKeys() ) ;
    }

    public function testAUserIsNeverCounted() :void
    {
        $middleware = $this->createMiddleware([ ServiceRateLimit::SERVICE_CALL => $this->verified( 'svc-42' ) ]) ;

        $response = $middleware->process( $this->createRequest( CheckJwtAuthentication::AUTH_TYPE_PKCE ) , $this->createHandler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( [] , $this->counterKeys() ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
    }

    public function testAnAnonymousCallIsNeverCounted() :void
    {
        $middleware = $this->createMiddleware([ ServiceRateLimit::SERVICE_CALL => new ServiceCall() ]) ;

        $middleware->process( $this->createRequest( null ) , $this->createHandler() ) ;

        $this->assertSame( [] , $this->counterKeys() ) ;
        $this->assertSame( 1 , $this->handled ) ;
    }

    public function testAServiceReadFromAnUnverifiedTokenIsNeverCounted() :void
    {
        $middleware = $this->createMiddleware([ ServiceRateLimit::SERVICE_CALL => new ServiceCall()->suspect( 'svc-42' ) ]) ;

        $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( [] , $this->counterKeys() ) ;
        $this->assertSame( 1 , $this->handled ) ;
    }

    public function testAServiceWithAnEmptyKeyIsNeverCounted() :void
    {
        $middleware = $this->createMiddleware([ ServiceRateLimit::SERVICE_CALL => $this->verified( '' ) ]) ;

        $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( [] , $this->counterKeys() , 'never one counter shared by every service without a key' ) ;
        $this->assertSame( 1 , $this->handled ) ;
    }

    public function testWithoutAServiceCallNothingIsCounted() :void
    {
        $middleware = $this->createMiddleware() ;

        $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( [] , $this->counterKeys() ) ;
        $this->assertSame( 1 , $this->handled ) ;
    }

    public function testDisabledCountsNothing() :void
    {
        $middleware = $this->createMiddleware
        ([
            ServiceRateLimit::ENABLED      => false ,
            ServiceRateLimit::SERVICE_CALL => $this->verified( 'svc-42' ) ,
        ]) ;

        $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( [] , $this->counterKeys() ) ;
        $this->assertSame( 1 , $this->handled ) ;
    }

    public function testEnabledMustBeTrueItself() :void
    {
        $middleware = $this->createMiddleware
        ([
            ServiceRateLimit::ENABLED      => 1 ,
            ServiceRateLimit::SERVICE_CALL => $this->verified( 'svc-42' ) ,
        ]) ;

        $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( [] , $this->counterKeys() ) ;
    }

    public function testWithoutMemcachedEveryCallPasses() :void
    {
        $middleware = $this->createMiddleware
        ([
            ServiceRateLimit::MEMCACHED    => null ,
            ServiceRateLimit::SERVICE_CALL => $this->verified( 'svc-42' ) ,
        ]) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertFalse( $response->hasHeader( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
    }

    public function testAMissingRuleKeepsTheDefaults() :void
    {
        $middleware = $this->createMiddleware
        ([
            ServiceRateLimit::RULE         => [] ,
            ServiceRateLimit::SERVICE_CALL => $this->verified( 'svc-42' ) ,
        ]) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( (string) ServiceRateLimit::DEFAULT_LIMIT , $response->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
        $this->assertSame( 0 , (int) $response->getHeaderLine( HttpHeader::X_RATELIMIT_RESET ) % ServiceRateLimit::DEFAULT_WINDOW ) ;
    }

    public function testAnInvalidRuleKeepsTheDefaults() :void
    {
        $middleware = $this->createMiddleware
        ([
            ServiceRateLimit::RULE         => [ RateLimit::LIMIT => 0 , RateLimit::WINDOW => '30' ] ,
            ServiceRateLimit::SERVICE_CALL => $this->verified( 'svc-42' ) ,
        ]) ;

        $response = $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertSame( (string) ServiceRateLimit::DEFAULT_LIMIT , $response->getHeaderLine( HttpHeader::X_RATELIMIT_LIMIT ) ) ;
        $this->assertMatchesRegularExpression( '/:\d+$/' , $this->counterKeys()[ 0 ] ) ;
        $this->assertSame( 0 , (int) $response->getHeaderLine( HttpHeader::X_RATELIMIT_RESET ) % ServiceRateLimit::DEFAULT_WINDOW ) ;
    }

    public function testTheDependenciesComeFromTheContainer() :void
    {
        $call      = $this->verified( 'svc-42' ) ;
        $container = new Container() ;

        $container->set( 'memcached:test' , $this->createMemcached() ) ;
        $container->set( ServiceCall::class , $call ) ;

        $middleware = $this->createMiddleware
        (
            [
                ServiceRateLimit::MEMCACHED    => 'memcached:test' ,
                ServiceRateLimit::SERVICE_CALL => ServiceCall::class ,
            ] ,
            $container
        ) ;

        $middleware->process( $this->createRequest() , $this->createHandler() ) ;

        $this->assertCount( 1 , $this->counterKeys() ) ;
    }
}
