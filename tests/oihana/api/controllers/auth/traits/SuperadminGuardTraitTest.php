<?php

namespace tests\oihana\api\controllers\auth\traits;

use oihana\api\controllers\auth\traits\SuperadminGuardTrait;
use oihana\api\enums\ApiReason;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ServerRequestInterface as Request;

use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

use RuntimeException;
use Throwable;

/**
 * Stub double of {@see Documents} that skips the parent constructor so the
 * trait can read `$rolesModel->get(...)` without spinning up an Arango
 * container. The PHPUnit `createStub()` path cannot be used here because
 * generating a double of {@see Documents} hits a vendor signature mismatch.
 */
class SuperadminGuardDocumentsStub extends Documents
{
    public ?object $getResult = null ;

    /**
     * What the read raises instead of answering, when set.
     */
    public ?Throwable $getFailure = null ;

    public function __construct() { /* skip parent */ }

    public function get( array $init = [] ) :?object
    {
        if ( $this->getFailure !== null )
        {
            throw $this->getFailure ;
        }

        return $this->getResult ;
    }
}

/**
 * Stub double of {@see Edges} that skips the parent constructor so the
 * trait can read `$userHasRoles->count(...)` without an Arango container.
 *
 * Its two ends carry the collections of the real `user_has_roles` edges, and
 * the last `count()` call is captured to read the ids the trait bound.
 */
class SuperadminGuardEdgesStub extends Edges
{
    public int $countResult = 0 ;

    /**
     * What the count raises instead of answering, when set.
     */
    public ?Throwable $countFailure = null ;

    /**
     * @var array<string, mixed>
     */
    public array $countInit = [] ;

    public function __construct()
    {
        $this->from = new SuperadminGuardDocumentsStub() ;
        $this->to   = new SuperadminGuardDocumentsStub() ;

        $this->from->collection = 'users' ;
        $this->to->collection   = 'roles' ;
    }

    public function __destruct() { /* skip parent : its vertices never connected their signals */ }

    public function count( array $init = [] ) :int
    {
        $this->countInit = $init ;

        if ( $this->countFailure !== null )
        {
            throw $this->countFailure ;
        }

        return $this->countResult ;
    }
}

/**
 * Named fixture exposing {@see SuperadminGuardTrait::ensureNotSuperadmin()}
 * outside the test class so the trait members are reachable via a regular
 * class reference (PHP 8.2+ forbids `TraitName::method`).
 *
 * The fixture provides a minimal {@see self::fail()} stub that captures the
 * arguments passed by the trait and returns a status-bearing Response,
 * matching the signature consumed by `$this->fail(...)` inside the trait.
 */
class SuperadminGuardFixture
{
    use SuperadminGuardTrait
    {
        countSuperadminUsers as public ;
        ensureNotSuperadmin  as public ;
    }

    public ?int    $capturedFailCode    = null ;
    public ?string $capturedFailDetails = null ;
    public array   $capturedFailOptions = []   ;

    public function __construct( ?Documents $rolesModel , ?Edges $userHasRoles )
    {
        $this->rolesModel   = $rolesModel   ;
        $this->userHasRoles = $userHasRoles ;
    }

    public function fail
    (
        ?Request  $request          ,
        ?Response $response         ,
        ?int      $code     = null  ,
        ?string   $details  = null  ,
        array     $options  = []
    )
    :?Response
    {
        $this->capturedFailCode    = $code    ;
        $this->capturedFailDetails = $details ;
        $this->capturedFailOptions = $options ;

        return $response?->withStatus( $code ?? 500 ) ;
    }
}

#[CoversTrait( SuperadminGuardTrait::class )]
class SuperadminGuardTraitTest extends TestCase
{
    public function testCountsTheSuperadminsByTheRoleKey() :void
    {
        $userHasRoles              = new SuperadminGuardEdgesStub() ;
        $userHasRoles->countResult = 2 ;

        $fixture = new SuperadminGuardFixture( new SuperadminGuardDocumentsStub() , $userHasRoles ) ;

        $this->assertSame( 2 , $fixture->countSuperadminUsers( $this->superadminRole() ) ) ;
        $this->assertSame( [ 'roleId' => 'roles/1234' ] , $userHasRoles->countInit[ Arango::BINDS ] ?? null ) ;
    }

    /**
     * 🚨 A count that fails is not « plenty remain » : the caller refuses the
     * deletion of the last superadmin on `<= 1`, and a number made up for the
     * occasion would let it through.
     */
    public function testACountThatFailsTravels() :void
    {
        $userHasRoles               = new SuperadminGuardEdgesStub() ;
        $userHasRoles->countFailure = new RuntimeException( 'the base is down' ) ;

        $fixture = new SuperadminGuardFixture( new SuperadminGuardDocumentsStub() , $userHasRoles ) ;

        $this->expectException( RuntimeException::class ) ;
        $this->expectExceptionMessage( 'the base is down' ) ;

        $fixture->countSuperadminUsers( $this->superadminRole() ) ;
    }

    /**
     * What stays an answer : an installation that is not wired to count has
     * nothing to count.
     */
    public function testWithoutTheEdgesModelNothingCanBeCounted() :void
    {
        $fixture = new SuperadminGuardFixture( new SuperadminGuardDocumentsStub() , null ) ;

        $this->assertSame( PHP_INT_MAX , $fixture->countSuperadminUsers( $this->superadminRole() ) ) ;
    }

    /**
     * 🚨 The guard never answers « allowed » for a check it could not make : a
     * role that cannot be read is not a role that does not exist.
     */
    public function testARoleThatCannotBeReadIsNotAllowedThrough() :void
    {
        $rolesModel             = new SuperadminGuardDocumentsStub() ;
        $rolesModel->getFailure = new RuntimeException( 'the base is down' ) ;

        $fixture = new SuperadminGuardFixture( $rolesModel , new SuperadminGuardEdgesStub() ) ;

        $this->expectException( RuntimeException::class ) ;
        $this->expectExceptionMessage( 'the base is down' ) ;

        $fixture->ensureNotSuperadmin( $this->makeRequest() , $this->makeResponse() , id : 'target-key' , details : 'should not matter' ) ;
    }

    /**
     * 🚨 The same one read later : a bond that cannot be read is not « this user
     * is not a superadmin ».
     */
    public function testABondThatCannotBeReadIsNotAllowedThrough() :void
    {
        $rolesModel            = new SuperadminGuardDocumentsStub() ;
        $rolesModel->getResult = $this->superadminRole() ;

        $userHasRoles               = new SuperadminGuardEdgesStub() ;
        $userHasRoles->countFailure = new RuntimeException( 'the base is down' ) ;

        $fixture = new SuperadminGuardFixture( $rolesModel , $userHasRoles ) ;

        $this->expectException( RuntimeException::class ) ;
        $this->expectExceptionMessage( 'the base is down' ) ;

        $fixture->ensureNotSuperadmin( $this->makeRequest() , $this->makeResponse() , id : 'target-key' , details : 'should not matter' ) ;
    }

    public function testReadsTheUserAndTheRoleByTheirKeys() :void
    {
        $rolesModel            = new SuperadminGuardDocumentsStub() ;
        $rolesModel->getResult = $this->superadminRole() ;

        $userHasRoles              = new SuperadminGuardEdgesStub() ;
        $userHasRoles->countResult = 1 ;

        $fixture = new SuperadminGuardFixture( $rolesModel , $userHasRoles ) ;

        $fixture->ensureNotSuperadmin( $this->makeRequest() , $this->makeResponse() , id : 'target-key' , details : 'should not matter' ) ;

        $this->assertSame
        (
            [ 'userId' => 'users/target-key' , 'roleId' => 'roles/1234' ] ,
            $userHasRoles->countInit[ Arango::BINDS ] ?? null
        ) ;
    }

    public function testReturns403WhenUserIsSuperadmin() :void
    {
        $rolesModel             = new SuperadminGuardDocumentsStub() ;
        $rolesModel->getResult  = $this->superadminRole() ;

        $userHasRoles              = new SuperadminGuardEdgesStub() ;
        $userHasRoles->countResult = 1 ;

        $fixture = new SuperadminGuardFixture( $rolesModel , $userHasRoles ) ;

        $details = 'Superadmin users cannot be modified via the API.' ;

        $result = $fixture->ensureNotSuperadmin
        (
            $this->makeRequest()  ,
            $this->makeResponse() ,
            id      : 'target-key' ,
            details : $details
        ) ;

        $this->assertNotNull( $result ) ;
        $this->assertSame( HttpStatusCode::FORBIDDEN , $fixture->capturedFailCode    ) ;
        $this->assertSame( $details                  , $fixture->capturedFailDetails ) ;
        $this->assertSame
        (
            [ Output::REASON => ApiReason::SUPERADMIN_IMMUTABLE_VIA_API ] ,
            $fixture->capturedFailOptions
        ) ;
    }

    public function testReturnsNullWhenIdIsEmpty() :void
    {
        $fixture = new SuperadminGuardFixture( null , null ) ;

        $result = $fixture->ensureNotSuperadmin
        (
            $this->makeRequest()  ,
            $this->makeResponse() ,
            id      : '' ,
            details : 'should not matter'
        ) ;

        $this->assertNull( $result ) ;
    }

    public function testReturnsNullWhenIdIsNotAString() :void
    {
        $fixture = new SuperadminGuardFixture( null , null ) ;

        $result = $fixture->ensureNotSuperadmin
        (
            $this->makeRequest()  ,
            $this->makeResponse() ,
            id      : 42 ,
            details : 'should not matter'
        ) ;

        $this->assertNull( $result ) ;
    }

    public function testReturnsNullWhenRolesModelIsAbsent() :void
    {
        $fixture = new SuperadminGuardFixture( null , null ) ;

        $result = $fixture->ensureNotSuperadmin
        (
            $this->makeRequest()  ,
            $this->makeResponse() ,
            id      : 'target-key' ,
            details : 'should not matter'
        ) ;

        $this->assertNull( $result ) ;
    }

    public function testReturnsNullWhenSuperadminRoleNotFound() :void
    {
        $rolesModel = new SuperadminGuardDocumentsStub() ;
        // getResult stays null → findSuperadminRole returns null.

        $fixture = new SuperadminGuardFixture( $rolesModel , null ) ;

        $result = $fixture->ensureNotSuperadmin
        (
            $this->makeRequest()  ,
            $this->makeResponse() ,
            id      : 'target-key' ,
            details : 'should not matter'
        ) ;

        $this->assertNull( $result ) ;
    }

    public function testReturnsNullWhenUserIsNotSuperadmin() :void
    {
        $rolesModel            = new SuperadminGuardDocumentsStub() ;
        $rolesModel->getResult = $this->superadminRole() ;

        $userHasRoles              = new SuperadminGuardEdgesStub() ;
        $userHasRoles->countResult = 0 ;

        $fixture = new SuperadminGuardFixture( $rolesModel , $userHasRoles ) ;

        $result = $fixture->ensureNotSuperadmin
        (
            $this->makeRequest()  ,
            $this->makeResponse() ,
            id      : 'target-key' ,
            details : 'should not matter'
        ) ;

        $this->assertNull( $result ) ;
    }

    private function makeRequest() :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'PATCH' , '/users/target-key' ) ;
    }

    private function makeResponse() :ResponseInterface
    {
        return new ResponseFactory()->createResponse() ;
    }

    /**
     * The role document as the roles model serves it : a `_key` and a `name`, no `_id` — the model
     * does not project it.
     */
    private function superadminRole() :object
    {
        return (object) [ '_key' => '1234' , 'name' => 'superadmin' ] ;
    }
}
