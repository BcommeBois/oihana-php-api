<?php

namespace tests\oihana\api\controllers\auth\traits;

use Casbin\Enforcer;

use oihana\api\controllers\auth\traits\CurrentUserTrait;
use oihana\api\controllers\auth\traits\LevelHierarchyGuardTrait;
use oihana\api\enums\ApiReason;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\auth\casbin\CapabilityEnforcer;
use oihana\controllers\enums\Skin;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\User;
use xyz\oihana\schema\auth\Role;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

/**
 * Named fixture composing {@see LevelHierarchyGuardTrait} with the
 * {@see CurrentUserTrait} it relies on, and exposing the guarded members.
 *
 * It carries the two capability properties of a controller, which the guard must
 * not read, and a `fail()` stub that keeps what the trait asked for and answers a
 * status-bearing response.
 */
class LevelHierarchyGuardFixture
{
    use CurrentUserTrait ,
        LevelHierarchyGuardTrait
    {
        computeUserMaxLevel         as public ;
        ensureAccountHierarchy      as public ;
        ensureLevelHierarchy        as public ;
        resolveLevelHierarchyTarget as public ;
    }

    /**
     * The capability enforcer of the controller, when any.
     */
    public mixed $capabilityEnforcer = null ;

    /**
     * The capability object (route scope) of the controller.
     */
    public string $capabilityObject = '' ;

    /**
     * The status the trait failed with.
     */
    public ?int $failedCode = null ;

    /**
     * The options the trait failed with.
     *
     * @var array<string, mixed>
     */
    public array $failedOptions = [] ;

    /**
     * Sets the users model the current user and the target are read from.
     */
    public function withUsersModel( ?Documents $usersModel ) :static
    {
        $this->usersModel = $usersModel ;
        return $this ;
    }

    /**
     * Keeps what the trait failed with, and answers a response carrying the status.
     *
     * @param array<string, mixed> $options
     */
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
        $this->failedCode    = $code ;
        $this->failedOptions = $options ;

        return $response?->withStatus( $code ?? 500 ) ;
    }
}

/**
 * Essays the strict role-level hierarchy guard on its own : the level of a
 * hydrated user, the comparison between the caller and the target, and the read
 * of the target.
 *
 * The guard is an invariant : every path where it cannot or need not compare
 * answers `null` (let the caller go on), and an actor not strictly above the
 * target is refused with a 403 carrying both levels, whatever their permissions.
 */
#[CoversTrait( LevelHierarchyGuardTrait::class )]
class LevelHierarchyGuardTraitTest extends TestCase
{
    // =========================================================================
    // computeUserMaxLevel
    // =========================================================================

    public function testNoUserHasLevelZero() :void
    {
        $this->assertSame( 0 , new LevelHierarchyGuardFixture()->computeUserMaxLevel( null ) ) ;
    }

    public function testTheMaterializedMaxLevelIsReadFirst() :void
    {
        $user = (object) [ User::MAX_LEVEL => '70' , 'roles' => [ (object) [ Role::LEVEL => 10 ] ] ] ;

        $this->assertSame( 70 , new LevelHierarchyGuardFixture()->computeUserMaxLevel( $user ) ) ;
    }

    public function testARolelessUserHasLevelZero() :void
    {
        $fixture = new LevelHierarchyGuardFixture() ;

        $this->assertSame( 0 , $fixture->computeUserMaxLevel( (object) [] ) ) ;
        $this->assertSame( 0 , $fixture->computeUserMaxLevel( (object) [ User::ROLES => 'admin' ] ) ) ;
        $this->assertSame( 0 , $fixture->computeUserMaxLevel( (object) [ User::MAX_LEVEL => 'high' ] ) ) ;
    }

    public function testTheLevelIsTheHighestOfTheRoles() :void
    {
        $user = (object) [ User::ROLES => [ (object) [ Role::LEVEL => 10 ] , (object) [ Role::LEVEL => 50 ] , (object) [] ] ] ;

        $this->assertSame( 50 , new LevelHierarchyGuardFixture()->computeUserMaxLevel( $user ) ) ;
    }

    // =========================================================================
    // ensureLevelHierarchy
    // =========================================================================

    public function testNoTargetIsLeftToTheNotFoundPath() :void
    {
        $fixture = new LevelHierarchyGuardFixture() ;

        $this->assertNull( $fixture->ensureLevelHierarchy( $this->callerRequest() , $this->makeResponse() , null ) ) ;
        $this->assertNull( $fixture->failedCode ) ;
    }

    public function testARequestWithoutCallerIsNotGuarded() :void
    {
        $request = new ServerRequestFactory()->createServerRequest( 'DELETE' , '/users/target' ) ;

        $this->assertNull( new LevelHierarchyGuardFixture()->ensureLevelHierarchy( $request , $this->makeResponse() , $this->targetOfLevel( 1000 ) ) ) ;
    }

    public function testAnActorStrictlyAboveTheTargetMayAct() :void
    {
        $fixture = new LevelHierarchyGuardFixture()->withUsersModel( $this->usersModelWithCallerLevel( 100 ) ) ;

        $this->assertNull( $fixture->ensureLevelHierarchy( $this->callerRequest() , $this->makeResponse() , $this->targetOfLevel( 50 ) ) ) ;
    }

    public function testAPeerIsRefusedWithBothLevels() :void
    {
        $fixture = new LevelHierarchyGuardFixture()->withUsersModel( $this->usersModelWithCallerLevel( 50 ) ) ;

        $denied = $fixture->ensureLevelHierarchy( $this->callerRequest() , $this->makeResponse() , $this->targetOfLevel( 50 ) ) ;

        $this->assertInstanceOf( Response::class , $denied ) ;
        $this->assertSame( HttpStatusCode::FORBIDDEN , $denied->getStatusCode() ) ;
        $this->assertSame
        (
            [
                Output::REASON                         => ApiReason::LEVEL_HIERARCHY_VIOLATION ,
                LevelHierarchyGuardFixture::ACTOR_LEVEL  => 50 ,
                LevelHierarchyGuardFixture::TARGET_LEVEL => 50 ,
            ] ,
            $fixture->failedOptions
        ) ;
    }

    /**
     * The users model passed in replaces the trait's own when the caller level is read.
     */
    public function testTheCallerLevelIsReadFromTheGivenModel() :void
    {
        $fixture = new LevelHierarchyGuardFixture()->withUsersModel( $this->usersModelWithCallerLevel( 10 ) ) ;

        $this->assertNull
        (
            $fixture->ensureLevelHierarchy( $this->callerRequest() , $this->makeResponse() , $this->targetOfLevel( 50 ) , $this->usersModelWithCallerLevel( 100 ) )
        ) ;
    }

    /**
     * Even an enforcer that grants everything is not asked.
     */
    public function testNoPermissionLiftsTheRule() :void
    {
        $casbin = $this->createMock( Enforcer::class ) ;

        $casbin->expects( $this->never() )->method( 'enforce' ) ;

        $fixture = new LevelHierarchyGuardFixture()->withUsersModel( $this->usersModelWithCallerLevel( 50 ) ) ;

        $fixture->capabilityEnforcer = new CapabilityEnforcer( $casbin , 'example' ) ;
        $fixture->capabilityObject   = '/users' ;

        $denied = $fixture->ensureLevelHierarchy( $this->callerRequest() , $this->makeResponse() , $this->targetOfLevel( 50 ) ) ;

        $this->assertSame( HttpStatusCode::FORBIDDEN , $denied?->getStatusCode() ) ;
    }

    /**
     * What belongs to an account follows the rule of the account.
     */
    public function testWhatBelongsToAnAccountAsksToBeAboveIt() :void
    {
        $fixture = new LevelHierarchyGuardFixture()->withUsersModel( $this->usersModelWithAccount( 50 , $this->targetOfLevel( 50 ) ) ) ;

        $this->assertSame( HttpStatusCode::FORBIDDEN , $fixture->ensureAccountHierarchy( $this->callerRequest() , $this->makeResponse() , 'target' )?->getStatusCode() ) ;

        $fixture = new LevelHierarchyGuardFixture()->withUsersModel( $this->usersModelWithAccount( 51 , $this->targetOfLevel( 50 ) ) ) ;

        $this->assertNull( $fixture->ensureAccountHierarchy( $this->callerRequest() , $this->makeResponse() , 'target' ) ) ;
    }

    /**
     * Nobody is above their own level : what belongs to the caller is not refused to them.
     */
    public function testWhatBelongsToTheCallerIsNotRefused() :void
    {
        $account = $this->targetOfLevel( 50 ) ;
        $account->{ Schema::IDENTIFIER } = 'caller-sub' ;

        $fixture = new LevelHierarchyGuardFixture()->withUsersModel( $this->usersModelWithAccount( 50 , $account ) ) ;

        $this->assertNull( $fixture->ensureAccountHierarchy( $this->callerRequest() , $this->makeResponse() , 'target' ) ) ;
    }

    public function testAnAccountThatDoesNotExistIsNotJudged() :void
    {
        $fixture = new LevelHierarchyGuardFixture()->withUsersModel( $this->usersModelWithAccount( 0 , null ) ) ;

        $this->assertNull( $fixture->ensureAccountHierarchy( $this->callerRequest() , $this->makeResponse() , 'target' ) ) ;
    }

    // =========================================================================
    // resolveLevelHierarchyTarget
    // =========================================================================

    public function testTheTargetIsReadInFullSkinByItsKey() :void
    {
        $target = (object) [ Schema::_KEY => 'target' ] ;
        $model  = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;

        $model->expects( $this->once() )
              ->method( 'get' )
              ->with([ Arango::KEY => Schema::_KEY , Arango::VALUE => 'target' , Arango::SKIN => Skin::FULL ])
              ->willReturn( $target ) ;

        $this->assertSame( $target , new LevelHierarchyGuardFixture()->withUsersModel( $model )->resolveLevelHierarchyTarget( 'target' ) ) ;
    }

    public function testTheTargetIsReadFromTheGivenModelByTheGivenField() :void
    {
        $target = (object) [ Schema::IDENTIFIER => 'target-sub' ] ;
        $model  = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;

        $model->expects( $this->once() )
              ->method( 'get' )
              ->with([ Arango::KEY => Schema::IDENTIFIER , Arango::VALUE => 'target-sub' , Arango::SKIN => Skin::FULL ])
              ->willReturn( $target ) ;

        $this->assertSame( $target , new LevelHierarchyGuardFixture()->resolveLevelHierarchyTarget( 'target-sub' , Schema::IDENTIFIER , $model ) ) ;
    }

    public function testNoModelResolvesNoTarget() :void
    {
        $this->assertNull( new LevelHierarchyGuardFixture()->resolveLevelHierarchyTarget( 'target' ) ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * A request authenticated as `caller-sub`.
     */
    private function callerRequest() :Request
    {
        return new ServerRequestFactory()->createServerRequest( 'DELETE' , '/users/target' )->withAttribute( RequestAttribute::USER_ID , 'caller-sub' ) ;
    }

    private function makeResponse() :Response
    {
        return new ResponseFactory()->createResponse() ;
    }

    /**
     * A users model serving the caller, by their identifier, and one account, by its key.
     *
     * @param int         $callerLevel The level of the caller.
     * @param object|null $account     The account, null when it does not exist.
     */
    private function usersModelWithAccount( int $callerLevel , ?object $account ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturnCallback( static fn( array $init ) :?object => $init[ Arango::KEY ] === Schema::IDENTIFIER
            ? (object) [ Schema::IDENTIFIER => 'caller-sub' , User::ROLES => [ (object) [ Role::LEVEL => $callerLevel ] ] ]
            : $account ) ;

        return $model ;
    }

    /**
     * A target user whose materialized maximum level is the given one.
     */
    private function targetOfLevel( int $level ) :object
    {
        return (object) [ Schema::_KEY => 'target' , User::MAX_LEVEL => $level ] ;
    }

    /**
     * A users model serving the caller with a single role of the given level.
     */
    private function usersModelWithCallerLevel( int $level ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturn( (object) [ User::ROLES => [ (object) [ Role::LEVEL => $level ] ] ] ) ;

        return $model ;
    }
}
