<?php

namespace tests\oihana\api\init;

use Closure;

use oihana\api\middlewares\AuditLog;
use oihana\api\middlewares\Authorized;
use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\api\middlewares\ClientIp;
use oihana\api\middlewares\ConditionalRequest;
use oihana\api\middlewares\Cors;
use oihana\api\middlewares\Idempotency;
use oihana\api\middlewares\MaxBodySize;
use oihana\api\middlewares\MultipartBodyParsing;
use oihana\api\middlewares\RateLimit;
use oihana\api\middlewares\ResponseTime;
use oihana\api\middlewares\SecurityHeaders;
use oihana\api\middlewares\ServiceAccessLog;
use oihana\api\middlewares\ServicePagination;
use oihana\api\middlewares\ServiceRateLimit;
use oihana\api\middlewares\TrustedHosts;

use PHPUnit\Framework\TestCase;

use Slim\App;
use Slim\HttpCache\Cache;
use Slim\Middleware\BodyParsingMiddleware;
use Slim\Middleware\ErrorMiddleware;
use Slim\Middleware\RoutingMiddleware;

use function oihana\api\init\applicationMiddlewares;

/**
 * Pins the ordering invariants of {@see \oihana\api\init\applicationMiddlewares()}.
 *
 * The stack is read outermost first. Every invariant below was broken in production until
 * 2026-09-17 by `add()` calls written in reading order, which Slim stacks the other way round.
 * The test reads the declared names only : no middleware is built, no closure is called.
 */
class ApplicationMiddlewaresTest extends TestCase
{
    /**
     * The declared middleware classes, outermost first.
     *
     * @var list<string>
     */
    private array $names = [] ;

    public function testAuditLogSeesTheIdentityTheBodyAndTheCasbinRefusals() :void
    {
        $this->assertOutside( CheckJwtAuthentication::class , AuditLog::class ) ;
        $this->assertOutside( BodyParsingMiddleware::class  , AuditLog::class ) ;
        $this->assertOutside( AuditLog::class               , Authorized::class ) ;
    }

    public function testAuthorizedReadsTheIdentityOfCheckJwtAuthentication() :void
    {
        $this->assertOutside( CheckJwtAuthentication::class , Authorized::class ) ;
    }

    public function testClientIpWrapsEveryReaderOfTheClientAddress() :void
    {
        $this->assertOutside( ClientIp::class , RateLimit::class ) ;
        $this->assertOutside( ClientIp::class , CheckJwtAuthentication::class ) ;
        $this->assertOutside( ClientIp::class , AuditLog::class ) ;
    }

    public function testConditionalRequestStaysInsideCache() :void
    {
        $this->assertOutside( Cache::class , ConditionalRequest::class ) ;
    }

    public function testCorsWrapsEveryLayerThatAnswersOnItsOwn() :void
    {
        $this->assertOutside( Cors::class , ErrorMiddleware::class ) ;
        $this->assertOutside( Cors::class , TrustedHosts::class    ) ;
        $this->assertOutside( Cors::class , MaxBodySize::class     ) ;
    }

    public function testCorsWrapsRouting() :void
    {
        $this->assertOutside( Cors::class , RoutingMiddleware::class ) ;
    }

    public function testEveryEntryIsAMiddlewareOrTheClosureThatRegistersIt() :void
    {
        $stack = applicationMiddlewares( $this->createStub( App::class ) ) ;

        foreach( $stack as $name => $middleware )
        {
            $this->assertTrue( class_exists( $name ) , "$name is not a class" ) ;
            $this->assertTrue( $middleware === $name || $middleware instanceof Closure , "$name is declared under another value" ) ;
        }
    }

    public function testIdempotencyRunsInsideAuthorizedWithTheIdentityAndTheBody() :void
    {
        $this->assertOutside( Authorized::class             , Idempotency::class ) ;
        $this->assertOutside( CheckJwtAuthentication::class , Idempotency::class ) ;
        $this->assertOutside( BodyParsingMiddleware::class  , Idempotency::class ) ;
    }

    public function testMaxBodySizeWrapsEveryReaderOfTheBody() :void
    {
        $this->assertOutside( MaxBodySize::class , RateLimit::class ) ;
        $this->assertOutside( MaxBodySize::class , BodyParsingMiddleware::class ) ;
    }

    /**
     * 🚨 request_parse_body() returns no field and no file, without any error, once anything
     * has read the body : the multipart body of a PUT or a PATCH is read before every other
     * reader, and after MaxBodySize refused an oversized one.
     */
    public function testMultipartBodyParsingReadsTheBodyBeforeEveryOtherReader() :void
    {
        $this->assertOutside( Cors::class                 , MultipartBodyParsing::class  ) ;
        $this->assertOutside( MaxBodySize::class          , MultipartBodyParsing::class  ) ;
        $this->assertOutside( MultipartBodyParsing::class , RateLimit::class             ) ;
        $this->assertOutside( MultipartBodyParsing::class , BodyParsingMiddleware::class ) ;
        $this->assertOutside( MultipartBodyParsing::class , AuditLog::class              ) ;
        $this->assertOutside( MultipartBodyParsing::class , Idempotency::class           ) ;
    }

    public function testSecurityHeadersResponseTimeAndCorsWrapTheErrorMiddleware() :void
    {
        $this->assertSame
        (
            [ SecurityHeaders::class , ResponseTime::class , Cors::class , ErrorMiddleware::class ] ,
            array_slice( $this->names , 0 , 4 )
        ) ;
    }

    public function testServiceAccessLogWrapsEveryLayerThatRefusesAService() :void
    {
        $this->assertOutside( ServiceAccessLog::class , RateLimit::class              ) ;
        $this->assertOutside( ServiceAccessLog::class , CheckJwtAuthentication::class ) ;
        $this->assertOutside( ServiceAccessLog::class , ServicePagination::class      ) ;
        $this->assertOutside( ServiceAccessLog::class , ServiceRateLimit::class       ) ;
        $this->assertOutside( ServiceAccessLog::class , Authorized::class             ) ;
    }

    public function testServiceAccessLogReadsTheRouteAndTheClientAddress() :void
    {
        $this->assertOutside( RoutingMiddleware::class , ServiceAccessLog::class ) ;
        $this->assertOutside( ClientIp::class          , ServiceAccessLog::class ) ;
    }

    public function testServicePaginationReadsTheAuthTypeBeforeTheBodyIsParsed() :void
    {
        $this->assertOutside( CheckJwtAuthentication::class , ServicePagination::class     ) ;
        $this->assertOutside( ServicePagination::class      , BodyParsingMiddleware::class ) ;
    }

    /**
     * ANOMALIES A-053 : the quota of a service is counted once its token is
     * verified, and before its page is read.
     */
    public function testServiceRateLimitCountsAVerifiedServiceBeforeItsPageIsRead() :void
    {
        $this->assertOutside( RateLimit::class              , ServiceRateLimit::class  ) ;
        $this->assertOutside( CheckJwtAuthentication::class , ServiceRateLimit::class  ) ;
        $this->assertOutside( ServiceRateLimit::class       , ServicePagination::class ) ;
    }

    public function testTrustedHostsWrapsRouting() :void
    {
        $this->assertOutside( TrustedHosts::class , RoutingMiddleware::class ) ;
    }

    protected function setUp() :void
    {
        $this->names = array_keys( applicationMiddlewares( $this->createStub( App::class ) ) ) ;
    }

    /**
     * Asserts that `$outer` is declared before `$inner`, i.e. wraps it.
     */
    private function assertOutside( string $outer , string $inner ) :void
    {
        $outerPosition = array_search( $outer , $this->names , true ) ;
        $innerPosition = array_search( $inner , $this->names , true ) ;

        $this->assertIsInt( $outerPosition , "$outer is not in the stack" ) ;
        $this->assertIsInt( $innerPosition , "$inner is not in the stack" ) ;
        $this->assertLessThan( $innerPosition , $outerPosition , "$outer must wrap $inner" ) ;
    }
}
