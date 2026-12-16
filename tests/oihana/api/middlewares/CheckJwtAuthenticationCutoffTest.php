<?php

namespace tests\oihana\api\middlewares;

use oihana\api\middlewares\CheckJwtAuthentication;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use ReflectionClass;
use ReflectionException;
use ReflectionMethod;
use RuntimeException;

use stdClass;

/**
 * Tests for the `tokensInvalidBefore` cutoff check in
 * CheckJwtAuthentication.
 *
 * Phase 2.5 of the bulk session revocation chantier : the middleware
 * rejects any access token whose JWT `iat` claim falls before the
 * user's `tokensInvalidBefore` field with a 401 / `tokens_revoked`
 * reason. The helper {@see CheckJwtAuthentication::isTokenInvalidatedByCutoff()}
 * is private so the tests reach it through reflection — same pattern
 * as {@see CheckJwtAuthenticationLazySessionTest}.
 *
 * Mocks are used as stubs (no call-count expectations) ; what's
 * verified is the helper's boolean return value across the documented
 * branches (missing claim, missing model, missing user, null cutoff,
 * comparison outcomes, vendor type coercion, fail-open on throw).
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass( CheckJwtAuthentication::class )]
class CheckJwtAuthenticationCutoffTest extends TestCase
{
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

    private function createUsersModel( mixed $getResult ) :Documents
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' ])
            ->getMock() ;

        $model->method( 'get' )->willReturn( $getResult ) ;

        return $model ;
    }

    private function createThrowingUsersModel( \Throwable $exception ) :Documents
    {
        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' ])
            ->getMock() ;

        $model->method( 'get' )->willThrowException( $exception ) ;

        return $model ;
    }

    private function userWithCutoff( int|string|null $cutoff ) :stdClass
    {
        $u                       = new stdClass() ;
        $u->_key                 = '42' ;
        $u->identifier           = 'zid-1' ;
        $u->tokensInvalidBefore  = $cutoff ;

        return $u ;
    }

    private function invokeCutoff( CheckJwtAuthentication $middleware , ?int $iat , ?string $sub ) :bool
    {
        $method = new ReflectionMethod( CheckJwtAuthentication::class , 'isTokenInvalidatedByCutoff' ) ;

        return (bool) $method->invoke( $middleware , $iat , $sub ) ;
    }

    public function testReturnsFalseWhenIatMissing() :void
    {
        $middleware = $this->createMiddleware( $this->createUsersModel( $this->userWithCutoff( 1_000_000 ) ) ) ;

        $this->assertFalse( $this->invokeCutoff( $middleware , null , 'zid-1' ) ) ;
    }

    public function testReturnsFalseWhenSubMissing() :void
    {
        $middleware = $this->createMiddleware( $this->createUsersModel( $this->userWithCutoff( 1_000_000 ) ) ) ;

        $this->assertFalse( $this->invokeCutoff( $middleware , 999_999 , null ) ) ;
        $this->assertFalse( $this->invokeCutoff( $middleware , 999_999 , ''   ) ) ;
    }

    public function testReturnsFalseWhenUsersModelMissing() :void
    {
        $middleware = $this->createMiddleware() ; // no usersModel wired

        $this->assertFalse( $this->invokeCutoff( $middleware , 999_999 , 'zid-1' ) ) ;
    }

    public function testReturnsFalseWhenUserNotFound() :void
    {
        $middleware = $this->createMiddleware( $this->createUsersModel( null ) ) ;

        $this->assertFalse( $this->invokeCutoff( $middleware , 999_999 , 'zid-1' ) ) ;
    }

    public function testReturnsFalseWhenCutoffIsNull() :void
    {
        $middleware = $this->createMiddleware( $this->createUsersModel( $this->userWithCutoff( null ) ) ) ;

        $this->assertFalse( $this->invokeCutoff( $middleware , 999_999 , 'zid-1' ) ) ;
    }

    public function testReturnsTrueWhenIatBeforeCutoff() :void
    {
        // The user's tokens were invalidated at T=1000 ; a token issued
        // at T=999 must be rejected because it was minted before the
        // revocation gesture.
        $middleware = $this->createMiddleware( $this->createUsersModel( $this->userWithCutoff( 1_000 ) ) ) ;

        $this->assertTrue( $this->invokeCutoff( $middleware , 999 , 'zid-1' ) ) ;
    }

    public function testReturnsFalseWhenIatEqualsCutoff() :void
    {
        // Strict less-than comparison : a token minted exactly at the
        // cutoff second is accepted (benefit-of-the-doubt to fresh
        // tokens). A re-login happening within the same second of the
        // revocation will succeed.
        $middleware = $this->createMiddleware( $this->createUsersModel( $this->userWithCutoff( 1_000 ) ) ) ;

        $this->assertFalse( $this->invokeCutoff( $middleware , 1_000 , 'zid-1' ) ) ;
    }

    public function testReturnsFalseWhenIatAfterCutoff() :void
    {
        // Token minted after the revocation gesture — the user has
        // re-logged in, the new token is legitimate.
        $middleware = $this->createMiddleware( $this->createUsersModel( $this->userWithCutoff( 1_000 ) ) ) ;

        $this->assertFalse( $this->invokeCutoff( $middleware , 1_500 , 'zid-1' ) ) ;
    }

    public function testReturnsFalseWhenUsersModelThrows() :void
    {
        // Fail-open : an Arango hiccup must NOT globally block
        // authenticated traffic. The middleware proceeds and the next
        // request retries the lookup.
        $middleware = $this->createMiddleware
        (
            $this->createThrowingUsersModel( new RuntimeException( 'arango down' ) )
        ) ;

        $this->assertFalse( $this->invokeCutoff( $middleware , 999 , 'zid-1' ) ) ;
    }

    public function testAcceptsStringTypedCutoff() :void
    {
        // The vendor declares tokensInvalidBefore as int|null|string to
        // allow a future migration to ISO 8601. Until then the trait
        // stamps an int, but Arango may surface integer-shaped strings
        // ("1000") in some hydration paths. The `(int)` cast in the
        // helper must coerce them transparently.
        $middleware = $this->createMiddleware( $this->createUsersModel( $this->userWithCutoff( '1000' ) ) ) ;

        $this->assertTrue ( $this->invokeCutoff( $middleware , 999 , 'zid-1' ) ) ;
        $this->assertFalse( $this->invokeCutoff( $middleware , 1001 , 'zid-1' ) ) ;
    }

    public function testQueriesUsersModelByIdentifierClaim() :void
    {
        // The user must be loaded keyed by Schema::IDENTIFIER on the
        // JWT sub — not by _key. This invariant is shared with
        // isAccountDisabled() and matches Phase 2.3's
        // UserTokensRevokerTrait::resolveUserIdentifier flow.
        $captured = [] ;

        $model = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' ])
            ->getMock() ;

        $model->method( 'get' )->willReturnCallback
        (
            function( array $args ) use ( &$captured )
            {
                $captured = $args ;
                return null ;
            }
        ) ;

        $middleware = $this->createMiddleware( $model ) ;

        $this->invokeCutoff( $middleware , 999 , 'zitadel-sub-42' ) ;

        $this->assertSame( Schema::IDENTIFIER , $captured[ Arango::KEY   ] ?? null ) ;
        $this->assertSame( 'zitadel-sub-42'   , $captured[ Arango::VALUE ] ?? null ) ;
    }
}
