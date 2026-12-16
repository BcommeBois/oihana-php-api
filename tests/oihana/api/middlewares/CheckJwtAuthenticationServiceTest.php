<?php

namespace tests\oihana\api\middlewares;

use oihana\api\auth\m2m\ServiceCall;
use oihana\api\enums\ApiReason;
use oihana\api\exceptions\AuthenticationUnavailableException;
use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\api\middlewares\ClientIp;
use oihana\arango\models\Documents;

use oihana\enums\http\HttpStatusCode;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface;

use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use RuntimeException;

use Slim\Psr7\Factory\ServerRequestFactory;

use stdClass;

use xyz\oihana\schema\constants\UserStatus;

/**
 * Tests for the M2M branch of {@see CheckJwtAuthentication} : the checks of a
 * service account (`validateM2MService`, `isClientIpAllowed`) and of its owner
 * (`isOwnerAccountDisabled`).
 *
 * 🚨 Every check refuses what it cannot verify : an unknown client address, an
 * `allowedIPs` that is not a list, an unreadable expiration date, an owner that
 * cannot be read. The middleware is built without its constructor, the private
 * methods are reached by reflection.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass( CheckJwtAuthentication::class )]
class CheckJwtAuthenticationServiceTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: ?string}>
     */
    public static function refusedAddresses() :array
    {
        return
        [
            'address out of the list'   => [ [ '192.0.2.8' ]            , '203.0.113.7' ] ,
            'unknown address'           => [ [ '192.0.2.8' ]            , null          ] ,
            'allowedIPs not a list'     => [ '192.0.2.8'                , '192.0.2.8' ] ,
            'only non-string entries'   => [ [ [ '192.0.2.8' ] , 42 ]   , '192.0.2.8' ] ,
            'empty pattern'             => [ [ '' ]                       , '192.0.2.8' ] ,
        ] ;
    }

    public function testActiveServiceWithoutRestrictionPasses() :void
    {
        $this->assertNull( $this->validate( $this->service() ) ) ;
    }

    public function testInactiveServiceIsRefusedWith401() :void
    {
        $refusal = $this->validate( $this->service( active : false ) ) ;

        $this->assertSame( [ HttpStatusCode::UNAUTHORIZED , ApiReason::SERVICE_INACTIVE , 'Service "partner" is inactive' ] , $refusal ) ;
    }

    public function testInactiveServiceNamedWithIpStill401() :void
    {
        $refusal = $this->validate( $this->service( name : 'IP Tools' , active : false ) ) ;

        $this->assertSame( HttpStatusCode::UNAUTHORIZED , $refusal[ 0 ] ?? null ) ;
    }

    public function testExpiredServiceIsRefused() :void
    {
        $refusal = $this->validate( $this->service( expiresAt : '2020-01-01T00:00:00Z' ) ) ;

        $this->assertSame( [ HttpStatusCode::UNAUTHORIZED , ApiReason::SERVICE_EXPIRED , 'Service "partner" has expired' ] , $refusal ) ;
    }

    public function testUnreadableExpirationDateIsRefused() :void
    {
        $refusal = $this->validate( $this->service( expiresAt : 'not a date' ) ) ;

        $this->assertSame( HttpStatusCode::UNAUTHORIZED , $refusal[ 0 ] ?? null ) ;
        $this->assertSame( ApiReason::SERVICE_EXPIRED , $refusal[ 1 ] ?? null ) ;
        $this->assertStringContainsString( 'unreadable expiration date' , $refusal[ 2 ] ?? '' ) ;
    }

    public function testExpirationDateThatIsNotAStringIsRefused() :void
    {
        $refusal = $this->validate( $this->service( expiresAt : [ '2099-01-01' ] ) ) ;

        $this->assertSame( ApiReason::SERVICE_EXPIRED , $refusal[ 1 ] ?? null ) ;
    }

    public function testFutureExpirationDatePasses() :void
    {
        $this->assertNull( $this->validate( $this->service( expiresAt : '2099-01-01T00:00:00Z' ) ) ) ;
    }

    public function testAllowedAddressPasses() :void
    {
        $this->assertNull( $this->validate( $this->service( allowedIPs : [ '192.0.2.8' ] ) , '192.0.2.8' ) ) ;
    }

    public function testAddressMatchingAPatternPasses() :void
    {
        $this->assertNull( $this->validate( $this->service( allowedIPs : [ '198.51.100.1' , '192.0.2.*' ] ) , '192.0.2.8' ) ) ;
    }

    public function testEmptyAllowedIPsMeansNoRestriction() :void
    {
        $this->assertNull( $this->validate( $this->service( allowedIPs : [] ) , null ) ) ;
    }

    #[DataProvider( 'refusedAddresses' )]
    public function testAddressThatCannotBeAllowedIsRefusedWith403( mixed $allowedIPs , ?string $clientIp ) :void
    {
        $refusal = $this->validate( $this->service( allowedIPs : $allowedIPs ) , $clientIp ) ;

        $this->assertSame( HttpStatusCode::FORBIDDEN , $refusal[ 0 ] ?? null ) ;
        $this->assertSame( ApiReason::SERVICE_IP_NOT_ALLOWED , $refusal[ 1 ] ?? null ) ;
    }

    public function testRefusalOfAnUnknownAddressSaysSo() :void
    {
        $refusal = $this->validate( $this->service( allowedIPs : [ '192.0.2.8' ] ) , null ) ;

        $this->assertStringContainsString( 'could not be resolved' , $refusal[ 2 ] ?? '' ) ;
    }

    public function testRefusalOfAnAddressKeepsItsMessage() :void
    {
        $refusal = $this->validate( $this->service( allowedIPs : [ '192.0.2.8' ] ) , '203.0.113.7' ) ;

        $this->assertSame( 'IP address 203.0.113.7 is not allowed for this service' , $refusal[ 2 ] ?? null ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testActiveOwnerIsNotDisabled() :void
    {
        $this->assertFalse( $this->ownerDisabled( $this->usersModel( $this->user( UserStatus::ACTIVE ) ) ) ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testDisabledOwnerIsDisabled() :void
    {
        $this->assertTrue( $this->ownerDisabled( $this->usersModel( $this->user( 'disabled' ) ) ) ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testMissingOwnerIsDisabled() :void
    {
        $this->assertTrue( $this->ownerDisabled( $this->usersModel( null ) ) ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testOwnerThatCannotBeReadIsUnavailable() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;
        $model->method( 'get' )->willThrowException( new RuntimeException( 'ArangoDB is down' ) ) ;

        $this->expectException( AuthenticationUnavailableException::class ) ;

        $this->ownerDisabled( $model ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testOwnerWithoutUsersModelIsUnavailable() :void
    {
        $this->expectException( AuthenticationUnavailableException::class ) ;

        $this->ownerDisabled( null ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testTheServiceFoundIsRecordedForTheAccessLog() :void
    {
        $call = $this->recordedCall( $this->service( name: 'fournisseur-exemple' ) ) ;

        $this->assertSame( '1001' , $call->key ) ;
        $this->assertSame( 'fournisseur-exemple' , $call->name ) ;
        $this->assertTrue( $call->verified ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testTheVerifiedServiceReplacesTheOneTheRateLimitSuspected() :void
    {
        $call = $this->recordedCall( $this->service() , new ServiceCall()->suspect( '9999' ) ) ;

        $this->assertSame( '1001' , $call->key ) ;
        $this->assertTrue( $call->verified ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testAServiceWithoutAKeyIsNotRecorded() :void
    {
        $service       = $this->service() ;
        $service->_key = '' ;

        $this->assertFalse( $this->recordedCall( $service )->isKnown() ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testAServiceWithoutANameIsRecordedWithoutOne() :void
    {
        $service       = $this->service() ;
        $service->name = null ;

        $call = $this->recordedCall( $service ) ;

        $this->assertSame( '1001' , $call->key ) ;
        $this->assertNull( $call->name ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testWithoutARecordNothingBreaks() :void
    {
        $method = new ReflectionMethod( CheckJwtAuthentication::class , 'recordServiceCall' ) ;
        $method->invoke( $this->createMiddleware() , $this->service() ) ;

        $this->addToAssertionCount( 1 ) ;
    }

    /**
     * @throws ReflectionException
     */
    private function createMiddleware( ?Documents $usersModel = null ) :CheckJwtAuthentication
    {
        $ref        = new ReflectionClass( CheckJwtAuthentication::class ) ;
        $middleware = $ref->newInstanceWithoutConstructor() ;

        if( $usersModel )
        {
            $ref->getProperty( 'usersModel' )->setValue( $middleware , $usersModel ) ;
        }

        return $middleware ;
    }

    /**
     * @throws ReflectionException
     */
    private function ownerDisabled( ?Documents $usersModel ) :bool
    {
        $method = new ReflectionMethod( CheckJwtAuthentication::class , 'isOwnerAccountDisabled' ) ;

        return (bool) $method->invoke( $this->createMiddleware( $usersModel ) , '42' ) ;
    }

    /**
     * Records a service through the middleware, and gives the record back.
     *
     * @throws ReflectionException
     */
    private function recordedCall( stdClass $service , ?ServiceCall $call = null ) :ServiceCall
    {
        $call       ??= new ServiceCall() ;
        $middleware   = $this->createMiddleware() ;

        new ReflectionClass( CheckJwtAuthentication::class )->getProperty( 'serviceCall' )->setValue( $middleware , $call ) ;
        new ReflectionMethod( CheckJwtAuthentication::class , 'recordServiceCall' )->invoke( $middleware , $service ) ;

        return $call ;
    }

    private function request( ?string $clientIp ) :ServerRequestInterface
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , 'https://example.test/products' ) ;

        return $clientIp === null ? $request : $request->withAttribute( ClientIp::ATTRIBUTE , $clientIp ) ;
    }

    private function service
    (
        string $name       = 'partner' ,
        bool   $active     = true ,
        mixed  $expiresAt  = null ,
        mixed  $allowedIPs = null
    )
    :stdClass
    {
        $service             = new stdClass() ;
        $service->_key       = '1001' ;
        $service->name       = $name ;
        $service->active     = $active ;
        $service->expiresAt  = $expiresAt ;
        $service->allowedIPs = $allowedIPs ;

        return $service ;
    }

    private function user( string $status ) :stdClass
    {
        $user         = new stdClass() ;
        $user->_key   = '42' ;
        $user->status = $status ;

        return $user ;
    }

    private function usersModel( ?stdClass $user ) :Documents
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;
        $model->method( 'get' )->willReturn( $user ) ;

        return $model ;
    }

    /**
     * @return array{0: int, 1: string, 2: string}|null
     *
     * @throws ReflectionException
     */
    private function validate( stdClass $service , ?string $clientIp = '192.0.2.8' ) :?array
    {
        $method = new ReflectionMethod( CheckJwtAuthentication::class , 'validateM2MService' ) ;

        /** @var array{0: int, 1: string, 2: string}|null */
        return $method->invoke( $this->createMiddleware() , $service , $this->request( $clientIp ) ) ;
    }
}
