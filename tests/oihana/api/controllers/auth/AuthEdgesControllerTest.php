<?php

namespace tests\oihana\api\controllers\auth;

use Casbin\Enforcer;

use oihana\api\controllers\auth\AuthEdgesController;
use oihana\enums\http\RequestAttribute;

use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Exception;
use PHPUnit\Framework\TestCase;

use ReflectionClass;

use ReflectionException;
use ReflectionMethod;
use Slim\Psr7\Factory\ServerRequestFactory;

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
    private const string USER_ID = 'test-user-id' ;
    private const string DOMAIN  = 'api' ;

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
     * @return string|null
     * @throws ReflectionException
     */
    private function invokeValidate( AuthEdgesController $controller , ?string $targetKey , bool $authenticated = true ) :?string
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

        $error = $this->invokeValidate( $controller , 'user-read-delete' ) ;

        $this->assertNotNull( $error ) ;
        $this->assertStringContainsString( 'user-read-delete' , $error ) ;
        $this->assertStringContainsString( 'users:DELETE' , $error ) ;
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

        $this->assertSame( 'Authentication required' , $this->invokeValidate( $controller , 'any' , authenticated: false ) ) ;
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
}
