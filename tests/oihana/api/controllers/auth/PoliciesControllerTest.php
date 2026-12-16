<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\PoliciesController;

use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;

use ReflectionException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use stdClass;

/**
 * Tests for the PoliciesController protection enforcement logic.
 *
 * Verifies that system/protected policies cannot be deleted or renamed.
 *
 * Mocks are used as stubs (no call-count expectations); controller behavior
 * is what is being verified, not model-access patterns.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversClass( PoliciesController::class )]
class PoliciesControllerTest extends TestCase
{
    /**
     * Creates a PoliciesController with a mocked model.
     * @param stdClass|null $policy
     * @param bool $exists
     * @param stdClass|null $result
     * @return PoliciesController
     * @throws ReflectionException
     */
    private function createController
    (
        ?stdClass $policy = null ,
        bool      $exists = false ,
        ?stdClass $result = null
    )
    :PoliciesController
    {
        $model = $this->getMockBuilder( Documents::class )
               ->disableOriginalConstructor()
               ->onlyMethods([ 'get' , 'exist' , 'delete' , 'update' , 'insert' ])
               ->getMock() ;

        $model->method( 'get'    )->willReturn( $policy ) ;
        $model->method( 'exist'  )->willReturn( $exists ) ;
        $model->method( 'delete' )->willReturn( $result ) ;
        $model->method( 'update' )->willReturn( $result ) ;
        $model->method( 'insert' )->willReturn( $result ) ;

        $ref        = new ReflectionClass( PoliciesController::class ) ;
        $controller = $ref->newInstanceWithoutConstructor() ;

        $ref->getProperty( 'model' )->setValue( $controller , $model ) ;
        $ref->getProperty( 'validator' )->setValue( $controller , new Validator() ) ;

        return $controller ;
    }

    /**
     * Creates a test policy object.
     */
    private function createPolicy
    (
        string $key       = '1' ,
        string $name      = 'test' ,
        bool   $protected = false ,
        bool   $system    = false
    )
    :stdClass
    {
        $policy = new stdClass() ;
        $policy->_key      = $key ;
        $policy->name      = $name ;
        $policy->protected = $protected ;
        $policy->system    = $system ;

        return $policy ;
    }

    /**
     * Creates a request for testing.
     */
    private function createRequest( string $method , string $uri , ?array $body = null ) :mixed
    {
        $request = new ServerRequestFactory()->createServerRequest( $method , $uri ) ;

        if( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        return $request ;
    }

    // =========================================================================
    // DELETE : Protection
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDeleteProtectedPolicyReturnsForbidden() :void
    {
        $policy     = $this->createPolicy( '1' , 'core-read' , protected: true ) ;
        $controller = $this->createController( policy: $policy ) ;

        $request = $this->createRequest( 'DELETE' , '/policies/1' ) ;

        $this->assertEquals( 403 , $controller->delete( $request , new Response() , [ Arango::ID => '1' ] )->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDeleteSystemPolicyReturnsForbidden() :void
    {
        $policy     = $this->createPolicy( '2' , 'system-policy' , system: true ) ;
        $controller = $this->createController( policy: $policy ) ;

        $request = $this->createRequest( 'DELETE' , '/policies/2' ) ;

        $this->assertEquals( 403 , $controller->delete( $request , new Response() , [ Arango::ID => '2' ] )->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     */
    public function testDeleteNormalPolicyDelegatesToParent() :void
    {
        $policy     = $this->createPolicy( '3' , 'custom' ) ;
        $deleted    = (object) [ '_key' => '3' ] ;
        $controller = $this->createController( policy: $policy , exists: true , result: $deleted ) ;

        $request = $this->createRequest( 'DELETE' , '/policies/3' ) ;

        $this->assertEquals( 200 , $controller->delete( $request , new Response() , [ Arango::ID => '3' ] )->getStatusCode() ) ;
    }

    // =========================================================================
    // POST : System/protected forced to false
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testPostDelegatesToParent() :void
    {
        $created    = (object) [ '_key' => '10' ] ;
        $controller = $this->createController( result: $created ) ;

        $request = $this->createRequest( 'POST' , '/policies' , [ 'name' => 'new-policy' ] ) ;

        $response = $controller->post( $request , new Response() ) ;

        $this->assertNotEquals( 403 , $response->getStatusCode() ) ;
    }

    // =========================================================================
    // PATCH : System policy protection
    // =========================================================================

    /**
     * @return void
     * @throws ReflectionException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testPatchSystemPolicyNameReturnsForbidden() :void
    {
        $policy     = $this->createPolicy( '1' , 'system-policy' , system: true ) ;
        $controller = $this->createController( policy: $policy ) ;

        $request = $this->createRequest( 'PATCH' , '/policies/1' , [ 'name' => 'renamed' ] ) ;

        $this->assertEquals( 403 , $controller->patch( $request , new Response() , [ Arango::ID => '1' ] )->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ReflectionException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function testPatchSystemPolicyColorDoesNotReturnForbidden() :void
    {
        $policy     = $this->createPolicy( '1' , 'system-policy' , system: true ) ;
        $updated    = (object) [ '_key' => '1' ] ;
        $controller = $this->createController( policy: $policy , exists: true , result: $updated ) ;

        $request = $this->createRequest( 'PATCH' , '/policies/1' , [ 'color' => '#FF0000' ] ) ;

        $this->assertNotEquals( 403 , $controller->patch( $request , new Response() , [ Arango::ID => '1' ] )->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testPatchNormalPolicyDelegatesToParent() :void
    {
        $policy      = $this->createPolicy( '3' , 'custom' ) ;
        $updated    = (object) [ '_key' => '3' ] ;
        $controller = $this->createController( policy: $policy , exists: true , result: $updated ) ;

        $request = $this->createRequest( 'PATCH' , '/policies/3' , [ 'name' => 'renamed' ] ) ;

        $this->assertNotEquals( 403 , $controller->patch( $request , new Response() , [ Arango::ID => '3' ] )->getStatusCode() ) ;
    }
}
