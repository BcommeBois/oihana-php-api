<?php

namespace tests\oihana\api\controllers\auth\traits;

use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\UsersRoleAssignmentTrait;
use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\api\http\Refusal;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\enums\http\RequestAttribute;
use oihana\exceptions\http\Error409;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

use Slim\Psr7\Factory\ServerRequestFactory;

use tests\oihana\api\middlewares\RecordingLogger;
use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\auth\Role;

/**
 * Named fixture composing {@see UsersRoleAssignmentTrait} with the
 * {@see CurrentUserTrait} it relies on, the roles model, the
 * `user_has_roles` edges and the logger, and exposing its helpers.
 */
class UsersRoleAssignmentFixture
{
    use CurrentUserTrait ,
        UsersRoleAssignmentTrait
    {
        assignDefaultRole        as public ;
        initializeRoleAssignment as public ;
        validateRoleAssignment   as public ;
    }

    /**
     * Wires the models and the logger the trait reads.
     */
    public function __construct
    (
        public ?Documents       $rolesModel   = null ,
        public ?Edges           $userHasRoles = null ,
        public ?LoggerInterface $logger       = null ,
        ?Documents              $usersModel   = null ,
    )
    {
        $this->usersModel = $usersModel ;
    }

    /**
     * The default role the trait resolved.
     */
    public function defaultRoleName() :string
    {
        return $this->defaultRole ;
    }
}

/**
 * Essays the role helpers of the `POST /users` flow : the default role read
 * from the init, the default role assigned to a user created without roles,
 * and the check that every requested role exists and stays within the
 * caller's maximum level.
 */
#[CoversTrait( UsersRoleAssignmentTrait::class )]
class UsersRoleAssignmentTraitTest extends TestCase
{
    // =========================================================================
    // initializeRoleAssignment
    // =========================================================================

    public function testTheDefaultRoleIsReadFromTheInit() :void
    {
        $fixture = new UsersRoleAssignmentFixture() ;

        $this->assertSame( $fixture , $fixture->initializeRoleAssignment( [ UsersRoleAssignmentFixture::DEFAULT_ROLE => 'member' ] ) ) ;
        $this->assertSame( 'member' , $fixture->defaultRoleName() ) ;
    }

    public function testTheDefaultRoleFallsBackToGuest() :void
    {
        $fixture = new UsersRoleAssignmentFixture() ;

        $fixture->initializeRoleAssignment( [] ) ;

        $this->assertSame( 'guest' , $fixture->defaultRoleName() ) ;
    }

    // =========================================================================
    // assignDefaultRole
    // =========================================================================

    public function testTheDefaultRoleIsBoundByItsKey() :void
    {
        $rolesModel = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;

        $rolesModel->expects( $this->once() )
                   ->method( 'get' )
                   ->with([ Arango::KEY => Schema::NAME , Arango::VALUE => 'guest' ])
                   ->willReturn( (object) [ Schema::_KEY => 'role-guest' ] ) ;

        $edges = $this->userHasRolesMock() ;

        $edges->expects( $this->once() )->method( 'insertEdge' )->with( 'alice-key' , 'role-guest' ) ;

        new UsersRoleAssignmentFixture( $rolesModel , $edges )->assignDefaultRole( 'alice-key' ) ;
    }

    public function testAnExistingBondIsIgnored() :void
    {
        $edges = $this->userHasRolesMock() ;

        $edges->expects( $this->once() )->method( 'insertEdge' )->willThrowException( new Error409( 'Conflict' ) ) ;

        $logger = new RecordingLogger() ;

        new UsersRoleAssignmentFixture( $this->modelServing( (object) [ Schema::_KEY => 'role-guest' ] ) , $edges , $logger )->assignDefaultRole( 'alice-key' ) ;

        $this->assertSame( [] , $logger->lines ) ;
    }

    public function testAMissingDefaultRoleIsWarnedAndBindsNothing() :void
    {
        $edges = $this->userHasRolesMock() ;

        $edges->expects( $this->never() )->method( 'insertEdge' ) ;

        $logger = new RecordingLogger() ;

        new UsersRoleAssignmentFixture( $this->modelServing( null ) , $edges , $logger )->assignDefaultRole( 'alice-key' ) ;

        $this->assertCount( 1 , $logger->lines ) ;
        $this->assertSame( LogLevel::WARNING , $logger->lines[ 0 ][ 'level' ] ) ;
        $this->assertSame( 'Default role "guest" not found for auto-assignment' , $logger->lines[ 0 ][ 'message' ] ) ;
    }

    public function testNothingIsBoundWithoutTheModels() :void
    {
        $rolesModel = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;

        $rolesModel->expects( $this->never() )->method( 'get' ) ;

        new UsersRoleAssignmentFixture( $rolesModel , null )->assignDefaultRole( 'alice-key' ) ;
        new UsersRoleAssignmentFixture( null , null )->assignDefaultRole( 'alice-key' ) ;
    }

    public function testAnEmptyDefaultRoleBindsNothing() :void
    {
        $edges = $this->userHasRolesMock() ;

        $edges->expects( $this->never() )->method( 'insertEdge' ) ;

        $fixture = new UsersRoleAssignmentFixture( $this->modelServing( (object) [ Schema::_KEY => 'role-guest' ] ) , $edges ) ;

        $fixture->initializeRoleAssignment( [ UsersRoleAssignmentFixture::DEFAULT_ROLE => '' ] ) ;
        $fixture->assignDefaultRole( 'alice-key' ) ;
    }

    // =========================================================================
    // validateRoleAssignment
    // =========================================================================

    public function testWithoutTheRolesModelNothingIsChecked() :void
    {
        $this->assertNull( new UsersRoleAssignmentFixture()->validateRoleAssignment( [ 'any' ] , $this->callerRequest() ) ) ;
    }

    public function testAnUnknownRoleIsRefused() :void
    {
        $fixture = new UsersRoleAssignmentFixture( $this->modelServing( null ) , usersModel: $this->usersModelWithCallerLevel( 100 ) ) ;

        $this->assertEquals( new Refusal( ApiReason::ROLE_UNKNOWN , 'Role "ghost" not found' , [ ApiRefusalField::ROLE => 'ghost' ] ) , $fixture->validateRoleAssignment( [ 'ghost' ] , $this->callerRequest() ) ) ;
    }

    public function testARoleAboveTheCallerIsRefused() :void
    {
        $role    = (object) [ Schema::_KEY => 'role-admin' , Schema::NAME => 'admin' , Role::LEVEL => 100 ] ;
        $fixture = new UsersRoleAssignmentFixture( $this->modelServing( $role ) , usersModel: $this->usersModelWithCallerLevel( 50 ) ) ;

        $this->assertEquals
        (
            new Refusal( ApiReason::ROLE_LEVEL_TOO_HIGH , 'Cannot assign role "admin" (level 100 exceeds your maximum 50)' , [ ApiRefusalField::ACTOR_LEVEL => 50 , ApiRefusalField::ROLE => 'admin' , ApiRefusalField::ROLE_LEVEL => 100 ] ) ,
            $fixture->validateRoleAssignment( [ 'role-admin' ] , $this->callerRequest() )
        ) ;
    }

    public function testRolesUpToTheCallerLevelAreAccepted() :void
    {
        $role    = (object) [ Schema::_KEY => 'role-editor' , Schema::NAME => 'editor' , Role::LEVEL => 50 ] ;
        $fixture = new UsersRoleAssignmentFixture( $this->modelServing( $role ) , usersModel: $this->usersModelWithCallerLevel( 50 ) ) ;

        $this->assertNull( $fixture->validateRoleAssignment( [ 'role-editor' , 'role-editor' ] , $this->callerRequest() ) ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * A request authenticated as `caller-sub`.
     */
    private function callerRequest() :Request
    {
        return new ServerRequestFactory()->createServerRequest( 'POST' , '/users' )->withAttribute( RequestAttribute::USER_ID , 'caller-sub' ) ;
    }

    /**
     * A `user_has_roles` edges mock on which the test sets its own expectation.
     */
    private function userHasRolesMock() :Edges
    {
        return $this->getMockBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'insertEdge' ])->getMock() ;
    }

    /**
     * A model serving the given document, whatever is asked.
     */
    private function modelServing( ?object $document ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturn( $document ) ;

        return $model ;
    }

    /**
     * A users model serving the caller with a single role of the given level.
     */
    private function usersModelWithCallerLevel( int $level ) :Documents
    {
        return $this->modelServing( (object) [ User::ROLES => [ (object) [ Role::LEVEL => $level ] ] ] ) ;
    }
}
