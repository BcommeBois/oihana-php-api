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
 * It carries the two capability properties the bypass reads, and a `fail()`
 * stub that keeps what the trait asked for and answers a status-bearing
 * response.
 */
class LevelHierarchyGuardFixture
{
    use CurrentUserTrait ,
        LevelHierarchyGuardTrait
    {
        computeUserMaxLevel         as public ;
        ensureLevelHierarchy        as public ;
        extractBypassDiscriminator  as public ;
        hasLevelHierarchyBypass     as public ;
        initializeLevelHierarchy    as public ;
        resolveLevelHierarchyTarget as public ;
    }

    /**
     * The capability enforcer the bypass consults, when any.
     */
    public mixed $capabilityEnforcer = null ;

    /**
     * The capability object (route scope) the bypass checks against.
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
     * The bypass subject the trait resolved.
     */
    public function bypassSubject() :?string
    {
        return $this->levelHierarchyBypassSubject ;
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
 * hydrated user, the comparison between the caller and the target, the bypass
 * capability that opts a request out of it, and the read of the target.
 *
 * The guard is an invariant : every path where it cannot or need not compare
 * answers `null` (let the caller go on), and only an actor not strictly above
 * the target, without the bypass, is refused with a 403 carrying both levels.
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

    public function testTheBypassCapabilityLetsAPeerThrough() :void
    {
        $casbin = $this->createMock( Enforcer::class ) ;

        $casbin->expects( $this->once() )
               ->method( 'enforce' )
               ->with( 'caller-sub' , 'example' , '/users' , 'PARAM:bypass.level.hierarchy' )
               ->willReturn( true ) ;

        $fixture = $this->fixtureWithBypass( new CapabilityEnforcer( $casbin , 'example' ) ) ;

        $this->assertNull( $fixture->ensureLevelHierarchy( $this->callerRequest() , $this->makeResponse() , $this->targetOfLevel( 50 ) ) ) ;
    }

    public function testAnUngrantedBypassStillRefuses() :void
    {
        $casbin = $this->createMock( Enforcer::class ) ;

        $casbin->expects( $this->once() )->method( 'enforce' )->willReturn( false ) ;

        $fixture = $this->fixtureWithBypass( new CapabilityEnforcer( $casbin , 'example' ) ) ;
        $denied  = $fixture->ensureLevelHierarchy( $this->callerRequest() , $this->makeResponse() , $this->targetOfLevel( 50 ) ) ;

        $this->assertSame( HttpStatusCode::FORBIDDEN , $denied?->getStatusCode() ) ;
    }

    // =========================================================================
    // hasLevelHierarchyBypass
    // =========================================================================

    public function testNoBypassWithoutASubject() :void
    {
        $this->assertFalse( new LevelHierarchyGuardFixture()->hasLevelHierarchyBypass( $this->callerRequest() ) ) ;
    }

    public function testNoBypassWithoutARequest() :void
    {
        $this->assertFalse( $this->fixtureWithBypass( null )->hasLevelHierarchyBypass( null ) ) ;
    }

    public function testNoBypassWithoutACapabilityEnforcer() :void
    {
        $this->assertFalse( $this->fixtureWithBypass( null )->hasLevelHierarchyBypass( $this->callerRequest() ) ) ;
    }

    public function testNoBypassForAnEmptyCaller() :void
    {
        $casbin = $this->createMock( Enforcer::class ) ;

        $casbin->expects( $this->never() )->method( 'enforce' ) ;

        $fixture = $this->fixtureWithBypass( new CapabilityEnforcer( $casbin , 'example' ) ) ;
        $request = new ServerRequestFactory()->createServerRequest( 'DELETE' , '/users/target' )->withAttribute( RequestAttribute::USER_ID , '' ) ;

        $this->assertFalse( $fixture->hasLevelHierarchyBypass( $request ) ) ;
    }

    public function testTheDiscriminatorIsWhatFollowsTheResource() :void
    {
        $fixture = new LevelHierarchyGuardFixture() ;

        $this->assertSame( 'bypass.level.hierarchy' , $fixture->extractBypassDiscriminator( 'users:bypass.level.hierarchy' ) ) ;
        $this->assertSame( 'bypass.level.hierarchy' , $fixture->extractBypassDiscriminator( 'bypass.level.hierarchy' ) ) ;
    }

    // =========================================================================
    // initializeLevelHierarchy
    // =========================================================================

    public function testTheBypassSubjectIsReadFromTheInit() :void
    {
        $fixture = new LevelHierarchyGuardFixture() ;

        $this->assertSame( $fixture , $fixture->initializeLevelHierarchy( [ LevelHierarchyGuardFixture::LEVEL_HIERARCHY_BYPASS_SUBJECT => 'users:bypass.level.hierarchy' ] ) ) ;
        $this->assertSame( 'users:bypass.level.hierarchy' , $fixture->bypassSubject() ) ;
    }

    public function testAnEmptyOrMissingBypassSubjectMeansNone() :void
    {
        $fixture = new LevelHierarchyGuardFixture() ;

        $fixture->initializeLevelHierarchy( [ LevelHierarchyGuardFixture::LEVEL_HIERARCHY_BYPASS_SUBJECT => '' ] ) ;
        $this->assertNull( $fixture->bypassSubject() ) ;

        $fixture->initializeLevelHierarchy( [ LevelHierarchyGuardFixture::LEVEL_HIERARCHY_BYPASS_SUBJECT => 42 ] ) ;
        $this->assertNull( $fixture->bypassSubject() ) ;

        $fixture->initializeLevelHierarchy( [] ) ;
        $this->assertNull( $fixture->bypassSubject() ) ;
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

    /**
     * A fixture configured with the bypass subject, the `/users` scope and the given enforcer,
     * whose caller sits at the same level as the targets.
     */
    private function fixtureWithBypass( ?CapabilityEnforcer $enforcer ) :LevelHierarchyGuardFixture
    {
        $fixture = new LevelHierarchyGuardFixture()->withUsersModel( $this->usersModelWithCallerLevel( 50 ) ) ;

        $fixture->initializeLevelHierarchy( [ LevelHierarchyGuardFixture::LEVEL_HIERARCHY_BYPASS_SUBJECT => 'users:bypass.level.hierarchy' ] ) ;

        $fixture->capabilityEnforcer = $enforcer ;
        $fixture->capabilityObject   = '/users' ;

        return $fixture ;
    }

    private function makeResponse() :Response
    {
        return new ResponseFactory()->createResponse() ;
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
