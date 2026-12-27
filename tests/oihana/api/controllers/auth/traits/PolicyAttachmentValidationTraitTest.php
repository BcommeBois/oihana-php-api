<?php

namespace tests\oihana\api\controllers\auth\traits;

use Casbin\Enforcer;

use oihana\api\controllers\auth\traits\PolicyAttachmentValidationTrait;
use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\api\http\Refusal;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\controllers\enums\Skin;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\Permission;
use xyz\oihana\schema\auth\Policy;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use tests\oihana\api\controllers\ControllerContainer;

/**
 * Named fixture composing {@see PolicyAttachmentValidationTrait} with the
 * policies model it reads, and exposing its members.
 */
class PolicyAttachmentValidationFixture
{
    use PolicyAttachmentValidationTrait
    {
        initializePolicyAttachmentValidation as public ;
        validatePolicyAttachmentPermissions  as public ;
    }

    /**
     * The policies model the trait reads the policies from.
     */
    protected ?Documents $policiesModel = null ;

    /**
     * Sets the policies model.
     */
    public function withPoliciesModel( ?Documents $policiesModel ) :static
    {
        $this->policiesModel = $policiesModel ;
        return $this ;
    }

    /**
     * The domain the trait asks Casbin about.
     */
    public function domain() :string
    {
        return $this->domain ;
    }

    /**
     * The enforcer the trait resolved, when any.
     */
    public function enforcer() :?Enforcer
    {
        return $this->enforcer ;
    }
}

/**
 * Essays the anti-escalation guard of an inline policy attachment : the caller
 * must hold every `(object, action)` pair of every policy, a missing policy is
 * refused, and a guard that is not wired lets the call go on.
 */
#[CoversTrait( PolicyAttachmentValidationTrait::class )]
final class PolicyAttachmentValidationTraitTest extends TestCase
{
    private const string CALLER_ID = '600001' ;
    private const string DOMAIN    = 'example-api' ;

    // =========================================================================
    // initializePolicyAttachmentValidation
    // =========================================================================

    public function testTheEnforcerAndTheDomainAreReadFromTheInit() :void
    {
        $enforcer = $this->createStub( Enforcer::class ) ;
        $fixture  = new PolicyAttachmentValidationFixture() ;

        $fixture->initializePolicyAttachmentValidation
        (
            [
                PolicyAttachmentValidationFixture::ENFORCER => Enforcer::class ,
                PolicyAttachmentValidationFixture::DOMAIN   => self::DOMAIN ,
            ] ,
            ControllerContainer::create([ Enforcer::class => $enforcer ])
        ) ;

        $this->assertSame( $enforcer , $fixture->enforcer() ) ;
        $this->assertSame( self::DOMAIN , $fixture->domain() ) ;
    }

    public function testWithoutInitNothingIsWired() :void
    {
        $fixture = new PolicyAttachmentValidationFixture() ;

        $fixture->initializePolicyAttachmentValidation( [] , null ) ;

        $this->assertNull( $fixture->enforcer() ) ;
        $this->assertSame( '' , $fixture->domain() ) ;
    }

    // =========================================================================
    // validatePolicyAttachmentPermissions
    // =========================================================================

    /**
     * A guard that is not wired lets the call go on : the route is still gated
     * by the authorization middleware.
     */
    public function testAGuardThatIsNotWiredLetsTheCallGoOn() :void
    {
        $withoutEnforcer = new PolicyAttachmentValidationFixture()->withPoliciesModel( $this->policiesModel( [] ) ) ;
        $withoutModel    = $this->fixture( [] , [] )->withPoliciesModel( null ) ;

        $this->assertNull( $withoutEnforcer->validatePolicyAttachmentPermissions( self::CALLER_ID , [ '700001' ] ) ) ;
        $this->assertNull( $withoutModel->validatePolicyAttachmentPermissions( self::CALLER_ID , [ '700001' ] ) ) ;
    }

    public function testAMissingPolicyIsRefused() :void
    {
        $this->assertEquals
        (
            new Refusal( ApiReason::POLICY_UNKNOWN , 'Policy 700001 not found' , [ ApiRefusalField::POLICY => '700001' ] ) ,
            $this->fixture( [] , [] )->validatePolicyAttachmentPermissions( self::CALLER_ID , [ '700001' ] )
        ) ;
    }

    /**
     * The caller (made safe for Casbin) is asked about in the domain of the init,
     * and holding every pair of every policy lets the call go on.
     */
    public function testACallerHoldingEveryPermissionMayAttach() :void
    {
        $enforcer = $this->createMock( Enforcer::class ) ;

        $enforcer->expects( $this->once() )
                 ->method( 'getImplicitPermissionsForUser' )
                 ->with( 'n_' . self::CALLER_ID , self::DOMAIN )
                 ->willReturn
                 ([
                     [ 'role_1' , self::DOMAIN , 'users' , 'GET'  , 'allow' ] ,
                     [ 'role_1' , self::DOMAIN , 'users' , 'POST' , 'allow' ] ,
                     [] ,
                 ]) ;

        $fixture = $this->fixture
        (
            [
                '700001' => (object) [ Schema::NAME => 'users-read'  , Policy::PERMISSIONS => [ $this->permission( 'users' , 'GET' ) ] ] ,
                '700002' => (object) [ Schema::NAME => 'users-write' , Policy::PERMISSIONS => [ $this->permission( 'users' , 'POST' ) ] ] ,
                '700003' => (object) [ Schema::NAME => 'empty' ] ,
            ] ,
            enforcer : $enforcer
        ) ;

        $this->assertNull( $fixture->validatePolicyAttachmentPermissions( self::CALLER_ID , [ '700001' , '700002' , '700003' ] ) ) ;
    }

    public function testAMissingPermissionIsNamedWithItsPolicy() :void
    {
        $fixture = $this->fixture
        (
            [ '700001' => (object) [ Schema::NAME => 'users-admin' , Policy::PERMISSIONS => [ $this->permission( 'users' , 'GET' ) , $this->permission( 'users' , 'DELETE' , 'users:delete' ) ] ] ] ,
            [ [ 'role_1' , self::DOMAIN , 'users' , 'GET' , 'allow' ] ]
        ) ;

        $this->assertEquals
        (
            new Refusal( ApiReason::PERMISSION_NOT_HELD , 'You do not have permission "users:delete" required by policy "users-admin"' , [ ApiRefusalField::PERMISSION => 'users:delete' , ApiRefusalField::POLICY => 'users-admin' ] ) ,
            $fixture->validatePolicyAttachmentPermissions( self::CALLER_ID , [ '700001' ] )
        ) ;
    }

    /**
     * Without subject, the permission is named by its pair ; without name, the
     * policy is named by its key.
     */
    public function testAnUnnamedPermissionAndPolicyAreNamedByTheirPairAndKey() :void
    {
        $fixture = $this->fixture( [ '700001' => (object) [ Policy::PERMISSIONS => [ (object) [] ] ] ] , [] ) ;

        $this->assertEquals
        (
            new Refusal( ApiReason::PERMISSION_NOT_HELD , 'You do not have permission ":" required by policy "700001"' , [ ApiRefusalField::PERMISSION => ':' , ApiRefusalField::POLICY => '700001' ] ) ,
            $fixture->validatePolicyAttachmentPermissions( self::CALLER_ID , [ '700001' ] )
        ) ;
    }

    /**
     * The policy is read by its key, hydrated with the full skin.
     */
    public function testThePolicyIsReadWithTheFullSkin() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;

        $model->expects( $this->once() )
              ->method( 'get' )
              ->with([ Arango::VALUE => '700001' , Arango::SKIN => Skin::FULL ])
              ->willReturn( (object) [ Schema::NAME => 'empty' ] ) ;

        $this->assertNull( $this->fixture( [] , [] )->withPoliciesModel( $model )->validatePolicyAttachmentPermissions( self::CALLER_ID , [ '700001' ] ) ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * A fixture wired on the given policies and caller permissions.
     *
     * @param array<string, object> $policies        The policies, by key.
     * @param array<int, array>     $userPermissions The Casbin tuples of the caller.
     * @param Enforcer|null         $enforcer        An enforcer replacing the one built from the tuples.
     */
    private function fixture( array $policies , array $userPermissions = [] , ?Enforcer $enforcer = null ) :PolicyAttachmentValidationFixture
    {
        if( $enforcer === null )
        {
            $enforcer = $this->createStub( Enforcer::class ) ;
            $enforcer->method( 'getImplicitPermissionsForUser' )->willReturn( $userPermissions ) ;
        }

        $fixture = new PolicyAttachmentValidationFixture()->withPoliciesModel( $this->policiesModel( $policies ) ) ;

        $fixture->initializePolicyAttachmentValidation
        (
            [
                PolicyAttachmentValidationFixture::ENFORCER => Enforcer::class ,
                PolicyAttachmentValidationFixture::DOMAIN   => self::DOMAIN ,
            ] ,
            ControllerContainer::create([ Enforcer::class => $enforcer ])
        ) ;

        return $fixture ;
    }

    /**
     * A permission document with its pair, and its subject when given.
     */
    private function permission( string $object , string $action , ?string $subject = null ) :object
    {
        $permission = (object) [ Permission::OBJECT => $object , Permission::ACTION => $action ] ;

        if( $subject !== null )
        {
            $permission->{ Permission::SUBJECT } = $subject ;
        }

        return $permission ;
    }

    /**
     * A policies model answering the policies of the given map, by key.
     *
     * @param array<string, object> $policies The policies, by key.
     */
    private function policiesModel( array $policies ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => $policies[ $init[ Arango::VALUE ] ?? '' ] ?? null
        ) ;

        return $model ;
    }
}
