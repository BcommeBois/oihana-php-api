<?php

namespace tests\oihana\api\controllers\auth;

use Casbin\Enforcer;

use InvalidArgumentException;

use oihana\api\auth\ServiceAlerter;
use oihana\api\controllers\auth\AuthEdgesController;
use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\api\http\Refusal;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\enums\Output;
use oihana\exceptions\http\Error409;

use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use org\schema\constants\Schema;

use xyz\oihana\schema\auth\Permission;
use xyz\oihana\schema\auth\Role;
use xyz\oihana\schema\auth\User;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use ReflectionClass;

use ReflectionException;
use ReflectionMethod;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\http\RefusalAssertionTrait;

/**
 * Tests for AuthEdgesController policy and template assignment validation.
 *
 * These tests guard against privilege escalation via indirect channels:
 * a caller with permission to attach a policy to a template, or a template
 * to a role, must still possess every underlying permission being granted.
 */
#[CoversClass( AuthEdgesController::class )]
#[AllowMockObjectsWithoutExpectations]
class AuthEdgesControllerTest extends TestCase
{
    use RefusalAssertionTrait ;

    private const string USER_ID = 'test-user-id' ;
    private const string DOMAIN  = 'api' ;

    /**
     * The `_key` of the source vertex of the route.
     */
    private const string ROLE_KEY = '300001' ;

    /**
     * The `_key` of the owner of a service.
     */
    private const string OWNER_KEY = '500001' ;

    /**
     * The `_key` of the target vertex of the route.
     */
    private const string TARGET_KEY = '400001' ;

    /**
     * A caller id made of digits, that Casbin reads behind a prefix.
     */
    private const string NUMERIC_CALLER = '600001' ;

    // =========================================================================
    // The alerts about the services
    // =========================================================================

    public function testARightGivenToAServiceIsToldByItsKind() :void
    {
        foreach( [ AuthEdgesController::MODE_PERMISSION => 'onPermissionGiven' , AuthEdgesController::MODE_POLICY => 'onPolicyGiven' ] as $mode => $told )
        {
            $alerter = $this->createMock( ServiceAlerter::class ) ;
            $alerter->expects( $this->once() )->method( $told )->with( self::ROLE_KEY , self::TARGET_KEY ) ;
            $alerter->expects( $this->never() )->method( $told === 'onPolicyGiven' ? 'onPermissionGiven' : 'onPolicyGiven' ) ;

            $response = $this->serviceRightGiven( $alerter , $mode ) ;

            $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;
        }
    }

    public function testARightThatAServiceAlreadyHoldsIsNotTold() :void
    {
        $edges = $this->edgesModel() ;
        $edges->method( 'insertEdge' )->willThrowException( new Error409( 'the edge exists' ) ) ;

        $response = $this->serviceRightGiven( $this->untoldAlerter() , edges : $edges ) ;

        $this->assertSame( HttpStatusCode::CONFLICT , $response->getStatusCode() ) ;
    }

    public function testARightGivenToARoleOrAnAccountIsNotToldAsAService() :void
    {
        foreach( [ null , AuthEdgesController::SOURCE_ACCOUNT , AuthEdgesController::SOURCE_ROLE ] as $source )
        {
            $response = $this->serviceRightGiven( $this->untoldAlerter() , source : $source , from : $this->roleOfLevel( 1 ) ) ;

            $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;
        }
    }

    public function testARightTakenFromAServiceIsNotTold() :void
    {
        $response = $this->serviceRightGiven( $this->untoldAlerter() , edges : $this->edgesModelWritten( 'delete' , true ) , write : 'delete' ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    /**
     * Build an AuthEdgesController with the given mode and collaborators, bypassing the DI constructor.
     *
     * @param string $mode
     * @param array $userPermissions Array of [role, domain, object, action, effect] tuples.
     * @param array|null $policyPermissions Permissions returned for policy traversals (keyed by policyKey → list).
     * @return AuthEdgesController
     * @throws Exception
     * @throws ReflectionException
     */
    private function createController
    (
        string $mode             = AuthEdgesController::MODE_POLICY ,
        array  $userPermissions  = [] ,
        ?array $policyPermissions = null
    )
    :AuthEdgesController
    {
        $enforcer = $this->createMock( Enforcer::class ) ;
        $enforcer->method( 'getImplicitPermissionsForUser' )->willReturn( $userPermissions ) ;

        $policyPermissionsEdges = $this->getMockBuilder( Edges::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'getOutboundVertices' ])
            ->getMock() ;

        if( $policyPermissions !== null )
        {
            $policyPermissionsEdges->method( 'getOutboundVertices' )->willReturnCallback
            (
                fn( ?string $policyKey = null , array $init = [] ) => $policyPermissions[ $policyKey ] ?? []
            ) ;
        }

        $ref        = new ReflectionClass( AuthEdgesController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $this->setProperty( $ref , $controller , 'enforcer'               , $enforcer               ) ;
        $this->setProperty( $ref , $controller , 'policyPermissionsEdges' , $policyPermissionsEdges ) ;
        $this->setProperty( $ref , $controller , 'domain'                 , self::DOMAIN      ) ;
        $this->setProperty( $ref , $controller , 'validationMode'         , $mode                   ) ;

        // $this->to is consumed only by MODE_PERMISSION — a Documents stub is enough
        // for the other modes, but we still wire it to avoid unexpected null dereferences.
        $to = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' ])
            ->getMock() ;

        $parentRef = $ref->getParentClass() ; // EdgesController
        $this->setProperty( $parentRef , $controller , 'to' , $to ) ;

        return $controller ;
    }

    /**
     * @param ReflectionClass $ref
     * @param object $instance
     * @param string $name
     * @param mixed $value
     * @return void
     * @throws ReflectionException
     */
    private function setProperty( ReflectionClass $ref , object $instance , string $name , mixed $value ) :void
    {
        $property = $ref->getProperty( $name ) ;
        $property->setValue( $instance , $value ) ;
    }

    /**
     * Call the private validateAssignment() method via reflection.
     * @param AuthEdgesController $controller
     * @param string|null $targetKey
     * @param bool $authenticated
     * @return Refusal|null
     * @throws ReflectionException
     */
    private function invokeValidate( AuthEdgesController $controller , ?string $targetKey , bool $authenticated = true ) :?Refusal
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/' ) ;

        if( $authenticated )
        {
            $request = $request->withAttribute( RequestAttribute::USER_ID , self::USER_ID ) ;
        }

        $method = new ReflectionMethod( AuthEdgesController::class , 'validateAssignment' ) ;

        return $method->invoke( $controller , $request , $targetKey ) ;
    }

    private function permission( string $object , string $action ) :object
    {
        return (object) [ '_key' => "$object:$action" , 'object' => $object , 'action' => $action ] ;
    }

    // =========================================================================
    // MODE_POLICY
    // =========================================================================

    /**
     * @return void
     * @throws Exception
     * @throws ReflectionException
     */
    public function testPolicyAssignmentPassesWhenCallerOwnsAllPermissions() :void
    {
        $controller = $this->createController
        (
            userPermissions  :
            [
                [ 'editor' , self::DOMAIN , 'users' , 'GET'  , 'allow' ] ,
                [ 'editor' , self::DOMAIN , 'users' , 'POST' , 'allow' ] ,
            ] ,
            policyPermissions :
            [
                'user-read-write' =>
                [
                    $this->permission( 'users' , 'GET'  ) ,
                    $this->permission( 'users' , 'POST' ) ,
                ] ,
            ] ,
        ) ;

        $this->assertNull( $this->invokeValidate( $controller , 'user-read-write' ) ) ;
    }

    /**
     * @return void
     * @throws Exception
     * @throws ReflectionException
     */
    public function testPolicyAssignmentFailsWhenCallerMissesOnePermission() :void
    {
        $controller = $this->createController
        (
            userPermissions  :
            [
                [ 'editor' , self::DOMAIN , 'users' , 'GET' , 'allow' ] ,
            ] ,
            policyPermissions :
            [
                'user-read-delete' =>
                [
                    $this->permission( 'users' , 'GET'    ) ,
                    $this->permission( 'users' , 'DELETE' ) ,
                ] ,
            ] ,
        ) ;

        $refusal = $this->invokeValidate( $controller , 'user-read-delete' ) ;

        $this->assertNotNull( $refusal ) ;
        $this->assertSame( ApiReason::PERMISSION_NOT_HELD , $refusal->reason ) ;
        $this->assertStringContainsString( 'user-read-delete' , $refusal->details ) ;
        $this->assertStringContainsString( 'users:DELETE' , $refusal->details ) ;
    }

    /**
     * @return void
     * @throws Exception
     * @throws ReflectionException
     */
    public function testPolicyAssignmentRequiresAuthentication() :void
    {
        $controller = $this->createController
        (
            policyPermissions : [ 'any' => [ $this->permission( 'users' , 'GET' ) ] ] ,
        ) ;

        $this->assertEquals( new Refusal( ApiReason::PERMISSION_DENIED , 'Authentication required' ) , $this->invokeValidate( $controller , 'any' , authenticated: false ) ) ;
    }

    /**
     * @return void
     * @throws Exception
     * @throws ReflectionException
     */
    public function testPolicyAssignmentPassesOnEmptyPolicy() :void
    {
        $controller = $this->createController
        (
            policyPermissions : [ 'empty-policy' => [] ] ,
        ) ;

        $this->assertNull( $this->invokeValidate( $controller , 'empty-policy' ) ) ;
    }

    /**
     * @return void
     * @throws Exception
     * @throws ReflectionException
     */
    public function testPolicyAssignmentAcceptsArrayDocumentShape() :void
    {
        $controller = $this->createController
        (
            userPermissions  :
            [
                [ 'editor' , self::DOMAIN , 'users' , 'GET' , 'allow' ] ,
            ] ,
            policyPermissions :
            [
                'user-read' =>
                [
                    [ '_key' => 'users:GET' , 'object' => 'users' , 'action' => 'GET' ] ,
                ] ,
            ] ,
        ) ;

        $this->assertNull( $this->invokeValidate( $controller , 'user-read' ) ) ;
    }

    // =========================================================================
    // MODE_ROLE_LEVEL — superadmin role removal guard
    // =========================================================================

    /**
     * Wires the `to` model so its `get()` resolves to the bootstrap
     * `superadmin` role for the matching `_key` and to a regular role
     * otherwise. The DELETE guard reads `name` to decide whether to
     * refuse the role-removal.
     *
     * @throws Exception
     * @throws ReflectionException
     */
    private function createRoleLevelControllerWithRoles( array $rolesByKey ) :AuthEdgesController
    {
        $controller = $this->createController( mode: AuthEdgesController::MODE_ROLE_LEVEL ) ;

        $to = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' ])
            ->getMock() ;

        $to->method( 'get' )->willReturnCallback
        (
            fn( array $init ) => $rolesByKey[ $init[ \oihana\arango\enums\Arango::VALUE ] ?? null ] ?? null
        ) ;

        $ref       = new ReflectionClass( AuthEdgesController::class ) ;
        $parentRef = $ref->getParentClass() ;
        $this->setProperty( $parentRef , $controller , 'to' , $to ) ;

        return $controller ;
    }

    /**
     * @throws Exception
     * @throws ReflectionException
     */
    public function testDeleteRefusesSuperadminRoleRemoval() :void
    {
        $controller = $this->createRoleLevelControllerWithRoles
        ([
            'sa-key' => (object) [ '_key' => 'sa-key' , 'name' => 'superadmin' , 'level' => 1000 ] ,
        ]) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'DELETE' , '/users/1/roles/sa-key' )
            ->withAttribute( RequestAttribute::USER_ID , self::USER_ID ) ;

        $result = $controller->delete
        (
            $request ,
            new \Slim\Psr7\Response() ,
            [ \oihana\arango\enums\Arango::ID => '1' , AuthEdgesController::TARGET_ID => 'sa-key' ]
        ) ;

        $this->assertEquals( 403 , $result->getStatusCode() ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;
        $this->assertEquals( 'superadmin_immutable_via_api' , $body[ 'reason' ] ?? null ) ;
    }

    /**
     * Confirms the guard does not regress non-superadmin role removal :
     * the role lookup resolves to a regular role, so the guard returns
     * false and the rest of the pipeline kicks in (the parent
     * `validateAssignment` will then evaluate the level hierarchy).
     *
     * @throws Exception
     * @throws ReflectionException
     */
    public function testDeleteAllowsNonSuperadminRoleRemoval() :void
    {
        $controller = $this->createRoleLevelControllerWithRoles
        ([
            'editor-key' => (object) [ '_key' => 'editor-key' , 'name' => 'editor' , 'level' => 50 ] ,
        ]) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'DELETE' , '/users/1/roles/editor-key' )
            ->withAttribute( RequestAttribute::USER_ID , self::USER_ID ) ;

        $result = $controller->delete
        (
            $request ,
            new \Slim\Psr7\Response() ,
            [ \oihana\arango\enums\Arango::ID => '1' , AuthEdgesController::TARGET_ID => 'editor-key' ]
        ) ;

        // The SA-immutable guard must NOT have fired. Whatever the
        // downstream pipeline returns (200 / 403 hierarchy / 500 from
        // an incomplete model), the body must not carry the SA reason.
        $body = json_decode( (string) $result->getBody() , true ) ;
        $this->assertNotEquals( 'superadmin_immutable_via_api' , $body[ 'reason' ] ?? null ) ;
    }

    /**
     * 🚨 A role that cannot be read is not a role that is not `superadmin`. The
     * read fails once, then answers : a guard that swallowed the failure would go
     * on to the rest of the pipeline, and the removal of the `superadmin` role
     * would be judged like that of any other.
     *
     * @throws Exception
     * @throws ReflectionException
     */
    public function testDeleteDoesNotGoOnWhenTheRoleCannotBeRead() :void
    {
        $controller = $this->createController( mode: AuthEdgesController::MODE_ROLE_LEVEL ) ;

        $to = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' ])
            ->getMock() ;

        $reads = 0 ;

        $to->method( 'get' )->willReturnCallback
        (
            function() use ( &$reads ) :object
            {
                if ( $reads++ === 0 )
                {
                    throw new \RuntimeException( 'the base is down' ) ;
                }

                return (object) [ '_key' => 'sa-key' , 'name' => 'superadmin' , 'level' => 1000 ] ;
            }
        ) ;

        $this->setProperty( new ReflectionClass( AuthEdgesController::class )->getParentClass() , $controller , 'to' , $to ) ;

        $request = ( new ServerRequestFactory() )->createServerRequest( 'DELETE' , '/users/1/roles/sa-key' )
            ->withAttribute( RequestAttribute::USER_ID , self::USER_ID ) ;

        $result = $controller->delete
        (
            $request ,
            new \Slim\Psr7\Response() ,
            [ \oihana\arango\enums\Arango::ID => '1' , AuthEdgesController::TARGET_ID => 'sa-key' ]
        ) ;

        $this->assertEquals( 500 , $result->getStatusCode() ) ;
        $this->assertSame( 1 , $reads , 'nothing is read after the read that failed' ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;

        $this->assertSame( 'the base is down' , $body[ 'details' ] ?? null ) ;
    }

    // =========================================================================
    // PROTECT_SUPERADMIN_ROLE — the permissions of the superadmin role
    // =========================================================================

    /**
     * Wires the `from` model — the roles, source of the edges — so its `get()`
     * resolves each `_key` to the given role, and sets the protection.
     *
     * @throws Exception
     * @throws ReflectionException
     */
    private function createRolePermissionsController( array $rolesByKey , bool $protect = true ) :AuthEdgesController
    {
        $controller = $this->createController( mode: AuthEdgesController::MODE_PERMISSION ) ;

        $from = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' ])
            ->getMock() ;

        $from->method( 'get' )->willReturnCallback
        (
            fn( array $init ) => $rolesByKey[ $init[ \oihana\arango\enums\Arango::VALUE ] ?? null ] ?? null
        ) ;

        $ref = new ReflectionClass( AuthEdgesController::class ) ;

        $this->setProperty( $ref->getParentClass() , $controller , 'from' , $from ) ;
        $this->setProperty( $ref , $controller , 'protectSuperadminRole' , $protect ) ;

        return $controller ;
    }

    /**
     * Removes the permission `perm-key` from the role `$roleKey`.
     */
    private function removePermissionFromRole( AuthEdgesController $controller , string $roleKey ) :mixed
    {
        $request = ( new ServerRequestFactory() )->createServerRequest( 'DELETE' , '/roles/' . $roleKey . '/permissions/perm-key' )
            ->withAttribute( RequestAttribute::USER_ID , self::USER_ID ) ;

        return $controller->delete
        (
            $request ,
            new \Slim\Psr7\Response() ,
            [ \oihana\arango\enums\Arango::ID => $roleKey , AuthEdgesController::TARGET_ID => 'perm-key' ]
        ) ;
    }

    /**
     * @throws Exception
     * @throws ReflectionException
     */
    public function testDeleteRefusesToRemoveAPermissionFromTheSuperadminRole() :void
    {
        $controller = $this->createRolePermissionsController
        ([
            'sa-key' => (object) [ '_key' => 'sa-key' , 'name' => 'superadmin' , 'level' => 1000 ] ,
        ]) ;

        $result = $this->removePermissionFromRole( $controller , 'sa-key' ) ;

        $this->assertEquals( 403 , $result->getStatusCode() ) ;

        $body = json_decode( (string) $result->getBody() , true ) ;

        $this->assertEquals( 'superadmin_immutable_via_api' , $body[ 'reason' ] ?? null ) ;
        $this->assertSame( 'The permissions of the superadmin role cannot be removed via the API.' , $body[ 'details' ] ?? null ) ;
    }

    /**
     * @throws Exception
     * @throws ReflectionException
     */
    public function testDeleteLetsAPermissionBeRemovedFromAnotherRole() :void
    {
        $controller = $this->createRolePermissionsController
        ([
            'admin-key' => (object) [ '_key' => 'admin-key' , 'name' => 'admin' , 'level' => 900 ] ,
        ]) ;

        $body = json_decode( (string) $this->removePermissionFromRole( $controller , 'admin-key' )->getBody() , true ) ;

        $this->assertNotEquals( 'superadmin_immutable_via_api' , $body[ 'reason' ] ?? null ) ;
    }

    /**
     * Off by default : the same class serves the edges of the policies, the users and the services.
     *
     * @throws Exception
     * @throws ReflectionException
     */
    public function testDeleteDoesNotProtectTheSuperadminRoleWhenTheOptionIsOff() :void
    {
        $controller = $this->createRolePermissionsController
        (
            [ 'sa-key' => (object) [ '_key' => 'sa-key' , 'name' => 'superadmin' , 'level' => 1000 ] ] ,
            false
        ) ;

        $body = json_decode( (string) $this->removePermissionFromRole( $controller , 'sa-key' )->getBody() , true ) ;

        $this->assertNotEquals( 'superadmin_immutable_via_api' , $body[ 'reason' ] ?? null ) ;
    }

    /**
     * A source that does not resolve to a role is left to the rest of the pipeline.
     *
     * @throws Exception
     * @throws ReflectionException
     */
    public function testDeleteLeavesAnUnknownSourceToTheRestOfThePipeline() :void
    {
        $controller = $this->createRolePermissionsController( [] ) ;

        $body = json_decode( (string) $this->removePermissionFromRole( $controller , 'unknown-key' )->getBody() , true ) ;

        $this->assertNotEquals( 'superadmin_immutable_via_api' , $body[ 'reason' ] ?? null ) ;
    }

    /**
     * 🚨 A source that cannot be read is not a source that is not `superadmin` : the removal answers an error.
     *
     * @throws Exception
     * @throws ReflectionException
     */
    public function testDeleteDoesNotGoOnWhenTheSourceRoleCannotBeRead() :void
    {
        $controller = $this->createRolePermissionsController( [] ) ;

        $from = $this->getMockBuilder( Documents::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'get' , 'exist' ])
            ->getMock() ;

        $from->method( 'get' )->willThrowException( new \RuntimeException( 'the base is down' ) ) ;

        $this->setProperty( new ReflectionClass( AuthEdgesController::class )->getParentClass() , $controller , 'from' , $from ) ;

        $result = $this->removePermissionFromRole( $controller , 'sa-key' ) ;

        $this->assertEquals( 500 , $result->getStatusCode() ) ;
        $this->assertSame( 'the base is down' , json_decode( (string) $result->getBody() , true )[ 'details' ] ?? null ) ;
    }

    // =========================================================================
    // Constructor
    // =========================================================================

    /**
     * Every dependency is read from the container by the id its init key names.
     */
    public function testTheConstructorWiresTheDependenciesFromTheInit() :void
    {
        $enforcer               = $this->createStub( Enforcer::class ) ;
        $usersModel             = $this->usersModelOfLevel( 10 ) ;
        $policyPermissionsEdges = $this->getMockBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'getOutboundVertices' ])->getMock() ;

        $controller = new AuthEdgesController
        (
            ControllerContainer::create
            ([
                Enforcer::class => $enforcer ,
                'users'         => $usersModel ,
                'policyEdges'   => $policyPermissionsEdges ,
            ]) ,
            [
                AuthEdgesController::DOMAIN                   => self::DOMAIN ,
                AuthEdgesController::VALIDATION_MODE          => AuthEdgesController::MODE_POLICY ,
                AuthEdgesController::ENFORCER                 => Enforcer::class ,
                AuthEdgesController::USERS_MODEL              => 'users' ,
                AuthEdgesController::POLICY_PERMISSIONS_EDGES => 'policyEdges' ,
                AuthEdgesController::PROTECT_SUPERADMIN_ROLE  => true ,
            ]
        ) ;

        $properties = new ReflectionClass( $controller ) ;

        $this->assertSame( self::DOMAIN                       , $properties->getProperty( 'domain'                 )->getValue( $controller ) ) ;
        $this->assertSame( AuthEdgesController::MODE_POLICY   , $properties->getProperty( 'validationMode'         )->getValue( $controller ) ) ;
        $this->assertSame( $enforcer                          , $properties->getProperty( 'enforcer'               )->getValue( $controller ) ) ;
        $this->assertSame( $usersModel                        , $properties->getProperty( 'usersModel'             )->getValue( $controller ) ) ;
        $this->assertSame( $policyPermissionsEdges            , $properties->getProperty( 'policyPermissionsEdges' )->getValue( $controller ) ) ;
        $this->assertTrue( $properties->getProperty( 'protectSuperadminRole' )->getValue( $controller ) ) ;
    }

    public function testTheConstructorDefaultsToThePermissionMode() :void
    {
        $controller = new AuthEdgesController( ControllerContainer::create() ) ;
        $properties = new ReflectionClass( $controller ) ;

        $this->assertSame( AuthEdgesController::MODE_PERMISSION , $properties->getProperty( 'validationMode' )->getValue( $controller ) ) ;
        $this->assertSame( '' , $properties->getProperty( 'domain' )->getValue( $controller ) ) ;
        $this->assertNull( $properties->getProperty( 'policyPermissionsEdges' )->getValue( $controller ) ) ;
        $this->assertFalse( $properties->getProperty( 'protectSuperadminRole' )->getValue( $controller ) ) ;
    }

    // =========================================================================
    // POST : MODE_PERMISSION
    // =========================================================================

    /**
     * Without target, nothing is validated : the generic creation answers that
     * the target is missing.
     */
    public function testPostWithoutTargetIsLeftToTheGenericCreation() :void
    {
        $response = $this->edgesController()->post( $this->callerRequest( 'POST' ) , new Response() , [ Schema::ID => self::ROLE_KEY ] ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'Missing source ID or target ID' ) ;
    }

    public function testPostAPermissionAsAnAnonymousCallerIsRefused() :void
    {
        $request  = new ServerRequestFactory()->createServerRequest( 'POST' , '/roles/1/permissions/2' ) ;
        $response = $this->edgesController( enforcer : $this->enforcerHolding( [] ) )->post( $request , new Response() , $this->routeArgs() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Authentication required' ) ;
    }

    /**
     * An unknown permission is left to the generic creation, which answers 404.
     */
    public function testPostAnUnknownPermissionIsLeftToTheGenericCreation() :void
    {
        $response = $this->edgesController( enforcer : $this->enforcerHolding( [] ) )->post( $this->callerRequest( 'POST' ) , new Response() , $this->routeArgs() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Target document "' . self::TARGET_KEY . '" does not exist' ) ;
    }

    /**
     * 🚨 A caller cannot grant a permission they do not hold : the pair of the
     * permission is looked for among their own, made safe for Casbin.
     */
    public function testPostAPermissionTheCallerDoesNotHoldIsRefused() :void
    {
        $enforcer = $this->createMock( Enforcer::class ) ;

        $enforcer->expects( $this->once() )
                 ->method( 'getImplicitPermissionsForUser' )
                 ->with( 'n_' . self::NUMERIC_CALLER , self::DOMAIN )
                 ->willReturn
                 ([
                     [ 'role_1' , self::DOMAIN , 'users' , 'GET' , 'allow' ] ,
                     [ 'role_1' , self::DOMAIN , 'roles' ] ,
                 ]) ;

        $edges = $this->edgesModel() ;
        $edges->expects( $this->never() )->method( 'insertEdge' ) ;

        $request  = $this->callerRequest( 'POST' , self::NUMERIC_CALLER ) ;
        $response = $this->edgesController( edges : $edges , to : $this->targetModel( $this->permission( 'users' , 'DELETE' ) ) , enforcer : $enforcer )->post( $request , new Response() , $this->routeArgs() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot assign permission "' . self::TARGET_KEY . '" — you do not possess it' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::PERMISSION_NOT_HELD , [ ApiRefusalField::PERMISSION => self::TARGET_KEY ] ) ;
    }

    /**
     * Without a known caller, nothing tells what they hold : the permission is not granted.
     */
    public function testPostAPermissionWithoutAKnownCallerIsRefused() :void
    {
        $edges = $this->edgesModel() ;
        $edges->expects( $this->never() )->method( 'insertEdge' ) ;

        $request  = new ServerRequestFactory()->createServerRequest( 'POST' , '/' ) ;
        $response = $this->edgesController( edges : $edges , to : $this->targetModel( $this->permission( 'users' , 'DELETE' ) ) , enforcer : $this->createStub( Enforcer::class ) )->post( $request , new Response() , $this->routeArgs() ) ;

        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::PERMISSION_DENIED ) ;
    }

    public function testPostAPermissionTheCallerHoldsIsCreated() :void
    {
        $edges = $this->edgesModel() ;
        $edges->expects( $this->once() )->method( 'insertEdge' )->willReturn( (object) [ Schema::_KEY => 'edge-1' ] ) ;

        $enforcer = $this->enforcerHolding([ [ 'role_1' , self::DOMAIN , 'users' , 'GET' , 'allow' ] ]) ;
        $response = $this->edgesController( edges : $edges , to : $this->targetModel( $this->permission( 'users' , 'GET' ) ) , enforcer : $enforcer )->post( $this->callerRequest( 'POST' ) , new Response() , $this->routeArgs() ) ;

        $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;
    }

    /**
     * A permission without pair is matched against the empty pair : a caller
     * holding no such tuple cannot grant it.
     */
    public function testPostAPermissionWithoutPairIsRefusedToACallerWithoutEmptyTuple() :void
    {
        $enforcer = $this->enforcerHolding([ [ 'role_1' , self::DOMAIN , 'users' , 'GET' , 'allow' ] ]) ;
        $response = $this->edgesController( to : $this->targetModel( (object) [ Schema::_KEY => self::TARGET_KEY ] ) , enforcer : $enforcer )->post( $this->callerRequest( 'POST' ) , new Response() , $this->routeArgs() ) ;

        $this->assertSame( HttpStatusCode::FORBIDDEN , $response->getStatusCode() ) ;
    }

    /**
     * Without enforcer, the permission mode does not judge : the generic creation goes on.
     */
    public function testPostWithoutEnforcerIsNotJudged() :void
    {
        $edges = $this->edgesModel() ;
        $edges->expects( $this->once() )->method( 'insertEdge' )->willReturn( (object) [] ) ;

        $response = $this->edgesController( edges : $edges , to : $this->targetModel( $this->permission( 'users' , 'GET' ) ) )->post( $this->callerRequest( 'POST' ) , new Response() , $this->routeArgs() ) ;

        $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;
    }

    /**
     * 🚨 The permissions of the caller that cannot be read do not let the edge through.
     */
    public function testPostAnswers500WhenThePermissionsOfTheCallerCannotBeRead() :void
    {
        $enforcer = $this->createStub( Enforcer::class ) ;
        $enforcer->method( 'getImplicitPermissionsForUser' )->willThrowException( new RuntimeException( 'the policies are down' ) ) ;

        $edges = $this->edgesModel() ;
        $edges->expects( $this->never() )->method( 'insertEdge' ) ;

        $response = $this->edgesController( edges : $edges , to : $this->targetModel( $this->permission( 'users' , 'GET' ) ) , enforcer : $enforcer )->post( $this->callerRequest( 'POST' ) , new Response() , $this->routeArgs() ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'the policies are down' ) ;
    }

    /**
     * An unknown validation mode judges nothing.
     */
    public function testAnUnknownModeJudgesNothing() :void
    {
        $edges = $this->edgesModel() ;
        $edges->expects( $this->once() )->method( 'insertEdge' )->willReturn( (object) [] ) ;

        $response = $this->edgesController( mode : 'unknown' , edges : $edges , to : $this->targetModel( $this->permission( 'users' , 'GET' ) ) , enforcer : $this->enforcerHolding( [] ) )->post( $this->callerRequest( 'POST' ) , new Response() , $this->routeArgs() ) ;

        $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;
    }

    // =========================================================================
    // MODE_POLICY : the other paths
    // =========================================================================

    public function testPolicyModeWithoutEnforcerJudgesNothing() :void
    {
        $controller = $this->createController() ;

        $this->setProperty( new ReflectionClass( AuthEdgesController::class ) , $controller , 'enforcer' , null ) ;

        $this->assertNull( $this->invokeValidate( $controller , 'any' ) ) ;
    }

    /**
     * A traversal that answers no list judges nothing.
     */
    public function testPolicyModeWithUnreadablePermissionsJudgesNothing() :void
    {
        $policyPermissionsEdges = static::getStubBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'getOutboundVertices' ])->getStub() ;
        $policyPermissionsEdges->method( 'getOutboundVertices' )->willReturn( null ) ;

        $controller = $this->createController() ;

        $this->setProperty( new ReflectionClass( AuthEdgesController::class ) , $controller , 'policyPermissionsEdges' , $policyPermissionsEdges ) ;

        $this->assertNull( $this->invokeValidate( $controller , 'unreadable' ) ) ;
    }

    /**
     * A contained permission without pair, or that is not a document, is skipped.
     */
    public function testPolicyModeSkipsAPermissionWithoutPair() :void
    {
        $controller = $this->createController
        (
            policyPermissions :
            [
                'malformed' =>
                [
                    null ,
                    (object) [ Schema::_KEY => 'no-pair' ] ,
                    [ Permission::OBJECT => 'users' ] ,
                ] ,
            ] ,
        ) ;

        $this->assertNull( $this->invokeValidate( $controller , 'malformed' ) ) ;
    }

    /**
     * A missing permission without `_key` is named by its pair.
     */
    public function testPolicyModeNamesAMissingPermissionWithoutKeyByItsPair() :void
    {
        $controller = $this->createController
        (
            policyPermissions : [ 'admin' => [ [ Permission::OBJECT => 'users' , Permission::ACTION => 'DELETE' ] ] ] ,
        ) ;

        $this->assertEquals
        (
            new Refusal
            (
                ApiReason::PERMISSION_NOT_HELD ,
                'Cannot assign policy "admin" — you do not possess the contained permission "users:DELETE"' ,
                [ ApiRefusalField::PERMISSION => 'users:DELETE' , ApiRefusalField::POLICY => 'admin' ]
            ) ,
            $this->invokeValidate( $controller , 'admin' )
        ) ;
    }

    /**
     * The value given to the application is the subject of the permission, which a person can read ; the sentence keeps its key.
     */
    public function testPolicyModeGivesTheSubjectOfTheMissingPermission() :void
    {
        $permission = [ Schema::_KEY => '700009' , Permission::SUBJECT => 'users:delete' , Permission::OBJECT => 'users' , Permission::ACTION => 'DELETE' ] ;
        $controller = $this->createController( policyPermissions : [ 'admin' => [ $permission ] ] ) ;
        $refusal    = $this->invokeValidate( $controller , 'admin' ) ;

        $this->assertStringContainsString( '"700009"' , $refusal->details ?? '' ) ;
        $this->assertSame( [ ApiRefusalField::PERMISSION => 'users:delete' , ApiRefusalField::POLICY => 'admin' ] , $refusal->values ?? null ) ;
    }

    // =========================================================================
    // MODE_ROLE_LEVEL
    // =========================================================================

    /**
     * Without the roles model, neither the superadmin guard nor the level judge :
     * the generic deletion goes on and removes the edge.
     */
    public function testDeleteWithoutRolesModelIsNotJudged() :void
    {
        $edges = $this->edgesModel() ;
        $edges->method( 'existEdge' )->willReturn( true ) ;
        $edges->expects( $this->once() )->method( 'deleteEdge' )->willReturn( (object) [ Schema::_KEY => 'edge-1' ] ) ;

        $response = $this->edgesController( mode : AuthEdgesController::MODE_ROLE_LEVEL , edges : $edges , withTo : false )->delete( $this->callerRequest( 'DELETE' ) , new Response() , $this->routeArgs() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    /**
     * A role without readable name is not the superadmin role ; within the level
     * of the caller, its removal goes on.
     */
    public function testDeleteARoleWithoutNameWithinTheLevelOfTheCaller() :void
    {
        $edges = $this->edgesModel() ;
        $edges->method( 'existEdge' )->willReturn( true ) ;
        $edges->expects( $this->once() )->method( 'deleteEdge' )->willReturn( (object) [ Schema::_KEY => 'edge-1' ] ) ;

        $controller = $this->edgesController
        (
            mode       : AuthEdgesController::MODE_ROLE_LEVEL ,
            edges      : $edges ,
            to         : $this->targetModel( (object) [ Schema::_KEY => self::TARGET_KEY , Schema::NAME => 42 , Role::LEVEL => 50 ] ) ,
            usersModel : $this->usersModelOfLevel( 50 , accountLevel : 10 ) ,
        ) ;

        $response = $controller->delete( $this->callerRequest( 'DELETE' ) , new Response() , $this->routeArgs() ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    /**
     * 🚨 A caller cannot assign a role above their own level.
     */
    public function testPostARoleAboveTheLevelOfTheCallerIsRefused() :void
    {
        $edges = $this->edgesModel() ;
        $edges->expects( $this->never() )->method( 'insertEdge' ) ;

        $controller = $this->edgesController
        (
            mode       : AuthEdgesController::MODE_ROLE_LEVEL ,
            edges      : $edges ,
            to         : $this->targetModel( (object) [ Schema::_KEY => self::TARGET_KEY , Schema::NAME => 'director' , Role::LEVEL => 500 ] ) ,
            usersModel : $this->usersModelOfLevel( 100 ) ,
        ) ;

        $response = $controller->post( $this->callerRequest( 'POST' ) , new Response() , $this->routeArgs() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot assign role "director" (level 500 exceeds your maximum 100)' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::ROLE_LEVEL_TOO_HIGH , [ ApiRefusalField::ACTOR_LEVEL => 100 , ApiRefusalField::ROLE => 'director' , ApiRefusalField::ROLE_LEVEL => 500 ] ) ;
    }

    /**
     * An unknown role is left to the generic creation, which answers 404.
     */
    public function testPostAnUnknownRoleIsLeftToTheGenericCreation() :void
    {
        $response = $this->edgesController( mode : AuthEdgesController::MODE_ROLE_LEVEL )->post( $this->callerRequest( 'POST' ) , new Response() , $this->routeArgs() ) ;

        $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Target document "' . self::TARGET_KEY . '" does not exist' ) ;
    }

    public function testPostWithoutRolesModelIsNotJudged() :void
    {
        $edges = $this->edgesModel() ;
        $edges->expects( $this->once() )->method( 'insertEdge' )->willReturn( (object) [] ) ;

        $response = $this->edgesController( mode : AuthEdgesController::MODE_ROLE_LEVEL , edges : $edges , withTo : false )->post( $this->callerRequest( 'POST' ) , new Response() , $this->routeArgs() ) ;

        $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;
    }

    /**
     * The two writes of the role of an account.
     *
     * @return array<string, array{0:string}>
     */
    public static function roleWrites() :array
    {
        return [ 'given' => [ 'post' ] , 'taken back' => [ 'delete' ] ] ;
    }

    /**
     * The level of the role is not enough : the account it is given to, or taken from, is compared too.
     */
    #[DataProvider( 'roleWrites' )]
    public function testTheRoleOfAnAccountThatIsNotBelowTheCallerDoesNotChange( string $write ) :void
    {
        foreach( [ 100 , 1000 ] as $accountLevel )
        {
            $response = $this->roleWrittenBy( $write , $this->usersModelOfLevel( 100 , accountLevel : $accountLevel ) , written : false ) ;

            $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot act on a user whose role level is greater than or equal to yours' ) ;
            $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::LEVEL_HIERARCHY_VIOLATION , [ ApiRefusalField::ACTOR_LEVEL => 100 , ApiRefusalField::TARGET_LEVEL => $accountLevel ] ) ;
        }
    }

    #[DataProvider( 'roleWrites' )]
    public function testTheRoleOfAnAccountBelowTheCallerChanges( string $write ) :void
    {
        $response = $this->roleWrittenBy( $write , $this->usersModelOfLevel( 100 , accountLevel : 50 ) ) ;

        $this->assertSame( $write === 'post' ? HttpStatusCode::CREATED : HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    /**
     * Nobody is above their own level : a caller still changes their own roles, up to that level.
     */
    #[DataProvider( 'roleWrites' )]
    public function testTheCallerChangesTheirOwnRole( string $write ) :void
    {
        $response = $this->roleWrittenBy( $write , $this->usersModelOfLevel( 100 , accountLevel : 100 , account : self::USER_ID ) ) ;

        $this->assertSame( $write === 'post' ? HttpStatusCode::CREATED : HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    // =========================================================================
    // SOURCE : the level of what the edge starts from
    // =========================================================================

    /**
     * The two writes of an edge, for an account and for a service, whose owner is compared.
     *
     * @return array<string, array{0:string,1:string}>
     */
    public static function accountSourceWrites() :array
    {
        return
        [
            'given to an account'   => [ 'post'   , AuthEdgesController::SOURCE_ACCOUNT ] ,
            'taken from an account' => [ 'delete' , AuthEdgesController::SOURCE_ACCOUNT ] ,
            'given to a service'    => [ 'post'   , AuthEdgesController::SOURCE_SERVICE ] ,
            'taken from a service'  => [ 'delete' , AuthEdgesController::SOURCE_SERVICE ] ,
        ] ;
    }

    #[DataProvider( 'accountSourceWrites' )]
    public function testWhatAnAccountThatIsNotBelowTheCallerHoldsDoesNotChange( string $write , string $source ) :void
    {
        foreach( [ 100 , 1000 ] as $accountLevel )
        {
            $response = $this->edgeWrittenBy( $write , $source , $this->serviceOf( self::OWNER_KEY ) , $this->usersModelOfLevel( 100 , accountLevel : $accountLevel ) , written : false ) ;

            $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::LEVEL_HIERARCHY_VIOLATION , [ ApiRefusalField::ACTOR_LEVEL => 100 , ApiRefusalField::TARGET_LEVEL => $accountLevel ] ) ;
        }
    }

    #[DataProvider( 'accountSourceWrites' )]
    public function testWhatAnAccountBelowTheCallerHoldsChanges( string $write , string $source ) :void
    {
        $response = $this->edgeWrittenBy( $write , $source , $this->serviceOf( self::OWNER_KEY ) , $this->usersModelOfLevel( 100 , accountLevel : 50 ) ) ;

        $this->assertSame( $write === 'post' ? HttpStatusCode::CREATED : HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    /**
     * Nobody is above their own level : a caller still changes what their own account and their own services hold.
     */
    #[DataProvider( 'accountSourceWrites' )]
    public function testTheCallerChangesWhatIsTheirOwn( string $write , string $source ) :void
    {
        $response = $this->edgeWrittenBy( $write , $source , $this->serviceOf( self::OWNER_KEY ) , $this->usersModelOfLevel( 100 , accountLevel : 100 , account : self::USER_ID ) ) ;

        $this->assertSame( $write === 'post' ? HttpStatusCode::CREATED : HttpStatusCode::OK , $response->getStatusCode() ) ;
    }

    /**
     * The account that is compared is the owner of the service, never the service itself.
     */
    public function testTheOwnerOfTheServiceIsTheAccountThatIsRead() :void
    {
        $read  = [] ;
        $users = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getMock() ;

        $users->method( 'get' )->willReturnCallback( function( array $init ) use ( &$read ) :?object
        {
            $read[] = $init[ Arango::VALUE ] ;

            return null ;
        }) ;

        $this->edgeWrittenBy( 'post' , AuthEdgesController::SOURCE_SERVICE , $this->serviceOf( self::OWNER_KEY ) , $users ) ;

        $this->assertSame( [ self::OWNER_KEY ] , $read ) ;
    }

    /**
     * A service without an owner is compared to nobody : an administrator still puts it in order.
     */
    public function testAServiceWithoutAnOwnerIsNotJudged() :void
    {
        foreach( [ null , '' , 42 ] as $owner )
        {
            $response = $this->edgeWrittenBy( 'delete' , AuthEdgesController::SOURCE_SERVICE , $this->serviceOf( $owner ) , $this->usersModelOfLevel( 10 , accountLevel : 1000 ) ) ;

            $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        }
    }

    #[DataProvider( 'roleWrites' )]
    public function testWhatARoleAboveTheCallerHoldsDoesNotChange( string $write ) :void
    {
        $response = $this->edgeWrittenBy( $write , AuthEdgesController::SOURCE_ROLE , $this->roleOfLevel( 1000 ) , $this->usersModelOfLevel( 100 ) , written : false ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot change what is given to the role "director" (level 1000 exceeds your maximum 100)' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::ROLE_LEVEL_TOO_HIGH , [ ApiRefusalField::ACTOR_LEVEL => 100 , ApiRefusalField::ROLE => 'director' , ApiRefusalField::ROLE_LEVEL => 1000 ] ) ;
    }

    /**
     * The rule is the one of the role itself : up to the level of the caller, the same level included.
     */
    #[DataProvider( 'roleWrites' )]
    public function testWhatARoleUpToTheLevelOfTheCallerHoldsChanges( string $write ) :void
    {
        foreach( [ 100 , 10 ] as $roleLevel )
        {
            $response = $this->edgeWrittenBy( $write , AuthEdgesController::SOURCE_ROLE , $this->roleOfLevel( $roleLevel ) , $this->usersModelOfLevel( 100 ) ) ;

            $this->assertSame( $write === 'post' ? HttpStatusCode::CREATED : HttpStatusCode::OK , $response->getStatusCode() ) ;
        }
    }

    /**
     * A role or a service that does not exist is left to the generic write, which answers 404.
     */
    #[DataProvider( 'roleWrites' )]
    public function testAnUnknownSourceIsLeftToTheGenericWrite( string $write ) :void
    {
        foreach( [ AuthEdgesController::SOURCE_ROLE , AuthEdgesController::SOURCE_SERVICE ] as $source )
        {
            $response = $this->edgeWrittenBy( $write , $source , null , $this->usersModelOfLevel( 100 , accountLevel : 1000 ) , written : false ) ;

            $this->assertFailure( $response , HttpStatusCode::NOT_FOUND , 'Source document "' . self::ROLE_KEY . '" does not exist' ) ;
        }
    }

    /**
     * 🚨 A source that cannot be read is not a source within reach : nothing is written.
     */
    #[DataProvider( 'roleWrites' )]
    public function testASourceThatCannotBeReadChangesNothing( string $write ) :void
    {
        $from = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'exist' ])->getStub() ;
        $from->method( 'exist' )->willReturn( true ) ;
        $from->method( 'get'   )->willThrowException( new RuntimeException( 'the base is down' ) ) ;

        foreach( [ AuthEdgesController::SOURCE_ROLE , AuthEdgesController::SOURCE_SERVICE ] as $source )
        {
            $response = $this->edgeWrittenBy( $write , $source , $from , $this->usersModelOfLevel( 100 ) , written : false ) ;

            $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'the base is down' ) ;
        }
    }

    /**
     * Without the option, nothing is compared : a policy belongs to nobody.
     */
    public function testASourceThatIsNotToldIsNotCompared() :void
    {
        $response = $this->edgeWrittenBy( 'post' , null , $this->roleOfLevel( 1000 ) , $this->usersModelOfLevel( 10 , accountLevel : 1000 ) ) ;

        $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;
    }

    /**
     * 🚨 A definition that would compare nothing without a word is refused when the controller is built.
     *
     * @return array<string, array{0:mixed,1:bool,2:bool,3:string}>
     */
    public static function sourcesThatCompareNothing() :array
    {
        return
        [
            'an unknown source'            => [ 'accounts'                          , true  , true  , 'does not know this source' ] ,
            'a source that is not a word'  => [ true                                , true  , true  , 'does not know this source' ] ,
            'an account without the users' => [ AuthEdgesController::SOURCE_ACCOUNT , false , true  , 'the level of the account'  ] ,
            'a service without the users'  => [ AuthEdgesController::SOURCE_SERVICE , false , true  , 'the level of the service'  ] ,
            'a service without its model'  => [ AuthEdgesController::SOURCE_SERVICE , true  , false , 'the level of the service'  ] ,
            'a role without its model'     => [ AuthEdgesController::SOURCE_ROLE    , true  , false , 'the level of the role'     ] ,
        ] ;
    }

    #[DataProvider( 'sourcesThatCompareNothing' )]
    public function testASourceThatWouldCompareNothingIsRefused( mixed $source , bool $withUsers , bool $withFrom , string $message ) :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( $message ) ;

        new AuthEdgesController
        (
            ControllerContainer::create([ 'users' => $this->usersModelOfLevel( 100 ) , 'from' => $this->targetModel( null ) ]) ,
            [
                AuthEdgesController::FROM        => $withFrom  ? 'from'  : null ,
                AuthEdgesController::USERS_MODEL => $withUsers ? 'users' : null ,
                AuthEdgesController::SOURCE      => $source ,
            ]
        ) ;
    }

    /**
     * An account needs no model of its own : it is read in the one of the users.
     */
    public function testAnAccountIsComparedWithoutTheModelOfTheSource() :void
    {
        $controller = new AuthEdgesController
        (
            ControllerContainer::create([ 'users' => $this->usersModelOfLevel( 100 ) ]) ,
            [ AuthEdgesController::USERS_MODEL => 'users' , AuthEdgesController::SOURCE => AuthEdgesController::SOURCE_ACCOUNT ]
        ) ;

        $this->assertSame( AuthEdgesController::SOURCE_ACCOUNT , new ReflectionClass( $controller )->getProperty( 'source' )->getValue( $controller ) ) ;
    }

    // =========================================================================
    // Helpers of the paths above
    // =========================================================================

    /**
     * Asserts a failure response with its status and details.
     */
    private function assertFailure( ?ResponseInterface $response , int $code , string $details ) :void
    {
        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( $code , $response->getStatusCode() ) ;
        $this->assertSame( $details , json_decode( (string) $response->getBody() , true )[ Output::DETAILS ] ?? null ) ;
    }

    /**
     * A request carrying the authenticated caller.
     */
    private function callerRequest( string $method , string $callerId = self::USER_ID ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( $method , '/roles/' . self::ROLE_KEY . '/permissions/' . self::TARGET_KEY )
                                         ->withAttribute( RequestAttribute::USER_ID , $callerId ) ;
    }

    /**
     * Builds the controller through its constructor, the dependencies given by container ids.
     *
     * @param string              $mode       The validation mode.
     * @param Edges|null          $edges      The edges model ; one that writes nothing by default.
     * @param Documents|null      $to         The target vertices ; none known by default.
     * @param Enforcer|null       $enforcer   The Casbin enforcer.
     * @param Documents|null      $usersModel The users model.
     * @param bool                $withTo     Whether the target vertices are wired at all.
     * @param Documents|null      $from       The source vertices.
     * @param string|null         $source     What the edge starts from.
     * @param ServiceAlerter|null $alerter    What tells the team about the services.
     */
    private function edgesController
    (
        string          $mode       = AuthEdgesController::MODE_PERMISSION ,
        ?Edges          $edges      = null ,
        ?Documents      $to         = null ,
        ?Enforcer       $enforcer   = null ,
        ?Documents      $usersModel = null ,
        bool            $withTo     = true ,
        ?Documents      $from       = null ,
        ?string         $source     = null ,
        ?ServiceAlerter $alerter    = null ,
    )
    :AuthEdgesController
    {
        $entries =
        [
            Edges::class => $edges ?? $this->edgesModel() ,
            'from'       => $from ,
            'to'         => $to    ?? $this->targetModel( null ) ,
            'users'      => $usersModel ,
            'enforcer'   => $enforcer ,
        ] ;

        return new AuthEdgesController
        (
            ControllerContainer::create( array_filter( $entries ) ) ,
            [
                AuthEdgesController::EDGES           => Edges::class ,
                AuthEdgesController::FROM            => $from !== null ? 'from' : null ,
                AuthEdgesController::SERVICE_ALERTER => $alerter ,
                AuthEdgesController::SOURCE          => $source ,
                AuthEdgesController::TO              => $withTo ? 'to' : null ,
                AuthEdgesController::ENFORCER        => 'enforcer' ,
                AuthEdgesController::USERS_MODEL     => 'users' ,
                AuthEdgesController::DOMAIN          => self::DOMAIN ,
                AuthEdgesController::VALIDATION_MODE => $mode ,
            ]
        ) ;
    }

    /**
     * Gives a permission the caller holds, or takes it back, and holds the request to what must be written.
     *
     * @param string         $write      The method of the controller.
     * @param string|null    $source     What the edge starts from.
     * @param Documents|null $from       The source vertices ; none known by default.
     * @param Documents      $usersModel The users model.
     * @param bool           $written    Whether the edge must be written.
     */
    private function edgeWrittenBy( string $write , ?string $source , ?Documents $from , Documents $usersModel , bool $written = true ) :ResponseInterface
    {
        $controller = $this->edgesController
        (
            edges      : $this->edgesModelWritten( $write , $written ) ,
            to         : $this->targetModel( $this->permission( 'users' , 'GET' ) ) ,
            enforcer   : $this->enforcerHolding([ [ 'role_1' , self::DOMAIN , 'users' , 'GET' , 'allow' ] ]) ,
            usersModel : $usersModel ,
            from       : $from ?? $this->targetModel( null ) ,
            source     : $source ,
        ) ;

        return $controller->{ $write }( $this->callerRequest( strtoupper( $write ) ) , new Response() , $this->routeArgs() ) ;
    }

    /**
     * An edges model double.
     */
    private function edgesModel() :Edges
    {
        return $this->getMockBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods([ 'insertEdge' , 'existEdge' , 'deleteEdge' ])->getMock() ;
    }

    /**
     * An edges model double, held to what must be written.
     *
     * @param string $write   The method of the controller.
     * @param bool   $written Whether the edge must be written.
     */
    private function edgesModelWritten( string $write , bool $written ) :Edges
    {
        $edges = $this->edgesModel() ;
        $edges->method( 'existEdge' )->willReturn( $write === 'delete' ) ;
        $edges->expects( $written && $write === 'post'   ? $this->once() : $this->never() )->method( 'insertEdge' )->willReturn( (object) [] ) ;
        $edges->expects( $written && $write === 'delete' ? $this->once() : $this->never() )->method( 'deleteEdge' )->willReturn( (object) [ Schema::_KEY => 'edge-1' ] ) ;

        return $edges ;
    }

    /**
     * An enforcer answering the given tuples as the implicit permissions of anyone.
     *
     * @param array<int, array> $tuples The Casbin tuples.
     */
    private function enforcerHolding( array $tuples ) :Enforcer
    {
        $enforcer = $this->createStub( Enforcer::class ) ;
        $enforcer->method( 'getImplicitPermissionsForUser' )->willReturn( $tuples ) ;

        return $enforcer ;
    }

    /**
     * Gives a role of level 10 to an account, or takes it back, and holds the request to what must be written.
     *
     * @param string    $write      The method of the controller.
     * @param Documents $usersModel The users model.
     * @param bool      $written    Whether the edge must be written.
     */
    private function roleWrittenBy( string $write , Documents $usersModel , bool $written = true ) :ResponseInterface
    {
        $controller = $this->edgesController
        (
            mode       : AuthEdgesController::MODE_ROLE_LEVEL ,
            edges      : $this->edgesModelWritten( $write , $written ) ,
            to         : $this->targetModel( (object) [ Schema::_KEY => self::TARGET_KEY , Schema::NAME => 'reader' , Role::LEVEL => 10 ] ) ,
            usersModel : $usersModel ,
        ) ;

        return $controller->{ $write }( $this->callerRequest( strtoupper( $write ) ) , new Response() , $this->routeArgs() ) ;
    }

    /**
     * The roles, whose only one has the given level.
     */
    private function roleOfLevel( int $level ) :Documents
    {
        return $this->targetModel( (object) [ Schema::_KEY => self::ROLE_KEY , Schema::NAME => 'director' , Role::LEVEL => $level ] ) ;
    }

    /**
     * The route placeholders : the source vertex and the target vertex.
     *
     * @return array<string, string>
     */
    private function routeArgs() :array
    {
        return [ Schema::ID => self::ROLE_KEY , AuthEdgesController::TARGET_ID => self::TARGET_KEY ] ;
    }

    /**
     * The services, whose only one has the given owner.
     */
    private function serviceOf( mixed $owner ) :Documents
    {
        return $this->targetModel( (object) [ Schema::_KEY => self::ROLE_KEY , Schema::OWNER => $owner ] ) ;
    }

    /**
     * Gives a right to a service, or takes it back, as an administrator who holds it.
     *
     * @param ServiceAlerter $alerter What tells the team.
     * @param string         $mode    Whether the right is a permission or a policy.
     * @param Edges|null     $edges   The edges model ; one that writes by default.
     * @param string|null    $source  What the edge starts from.
     * @param Documents|null $from    The source vertices ; a service of another account by default.
     * @param string         $write   The method of the controller.
     */
    private function serviceRightGiven
    (
        ServiceAlerter $alerter ,
        string         $mode    = AuthEdgesController::MODE_PERMISSION ,
        ?Edges         $edges   = null ,
        ?string        $source  = AuthEdgesController::SOURCE_SERVICE ,
        ?Documents     $from    = null ,
        string         $write   = 'post' ,
    )
    :ResponseInterface
    {
        $controller = $this->edgesController
        (
            mode       : $mode ,
            edges      : $edges ?? $this->edgesModelWritten( 'post' , true ) ,
            to         : $this->targetModel( $this->permission( 'users' , 'GET' ) ) ,
            enforcer   : $mode === AuthEdgesController::MODE_POLICY ? null : $this->enforcerHolding([ [ 'role_1' , self::DOMAIN , 'users' , 'GET' , 'allow' ] ]) ,
            usersModel : $this->usersModelOfLevel( 100 , accountLevel : 50 ) ,
            from       : $from ?? $this->serviceOf( self::OWNER_KEY ) ,
            source     : $source ,
            alerter    : $alerter ,
        ) ;

        return $controller->{ $write }( $this->callerRequest( strtoupper( $write ) ) , new Response() , $this->routeArgs() ) ;
    }

    /**
     * A target vertices model : the given document is read, and exists, when given.
     */
    private function targetModel( ?object $document ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'exist' ])->getStub() ;

        $model->method( 'get'   )->willReturn( $document ) ;
        $model->method( 'exist' )->willReturn( $document !== null ) ;

        return $model ;
    }

    /**
     * A users model answering a caller of the given level, by their identifier, and the account of the route, by its key.
     *
     * @param int    $level        The level of the caller.
     * @param int    $accountLevel The level of the account.
     * @param string $account      The identifier of the account.
     */
    private function usersModelOfLevel( int $level , int $accountLevel = 0 , string $account = 'another-user-id' ) :Documents
    {
        $user = static fn( string $identifier , int $level ) :object => (object) [ Schema::IDENTIFIER => $identifier , User::ROLES => [ (object) [ Role::LEVEL => $level ] ] ] ;

        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;
        $model->method( 'get' )->willReturnCallback( static fn( array $init ) :object => ( $init[ Arango::KEY ] ?? null ) === Schema::IDENTIFIER
            ? $user( self::USER_ID , $level        )
            : $user( $account      , $accountLevel ) ) ;

        return $model ;
    }

    /**
     * An alerter that must be told nothing.
     */
    private function untoldAlerter() :ServiceAlerter
    {
        $alerter = $this->createMock( ServiceAlerter::class ) ;
        $alerter->expects( $this->never() )->method( 'onPermissionGiven' ) ;
        $alerter->expects( $this->never() )->method( 'onPolicyGiven'     ) ;

        return $alerter ;
    }
}
