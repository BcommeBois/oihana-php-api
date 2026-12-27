<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\controllers\auth\PoliciesController;

use oihana\api\enums\ApiReason;
use oihana\api\enums\ApiRefusalField;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\models\enums\ModelParam;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use ReflectionClass;

use ReflectionException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use Somnambulist\Components\Validation\Factory as Validator;

use RuntimeException;
use stdClass;
use Stringable;

use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\http\RefusalAssertionTrait;

/**
 * A PSR-3 logger whose first line fails, and that keeps the next ones.
 */
final class PoliciesFailingOnceLogger extends AbstractLogger
{
    /**
     * The messages received after the failure, in their order.
     *
     * @var list<string>
     */
    public array $messages = [] ;

    /**
     * Whether the first line already failed.
     */
    private bool $failed = false ;

    /**
     * Throws on the first line, keeps the next ones.
     *
     * @param mixed             $level   The level.
     * @param string|Stringable $message The message.
     * @param array<mixed>      $context The context.
     */
    public function log( $level , string|Stringable $message , array $context = [] ) :void
    {
        if( !$this->failed )
        {
            $this->failed = true ;
            throw new RuntimeException( 'disk full' ) ;
        }

        $this->messages[] = (string) $message ;
    }
}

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
    use RefusalAssertionTrait ;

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

        $this->assertRefusal( $controller->delete( $request , new Response() , [ Arango::ID => '1' ] ) , HttpStatusCode::FORBIDDEN , ApiReason::POLICY_PROTECTED , [ ApiRefusalField::POLICY => 'core-read' ] ) ;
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

        $this->assertRefusal( $controller->delete( $request , new Response() , [ Arango::ID => '2' ] ) , HttpStatusCode::FORBIDDEN , ApiReason::POLICY_SYSTEM , [ ApiRefusalField::POLICY => 'system-policy' ] ) ;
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

        $this->assertRefusal( $controller->patch( $request , new Response() , [ Arango::ID => '1' ] ) , HttpStatusCode::FORBIDDEN , ApiReason::POLICY_SYSTEM , [ ApiRefusalField::POLICY => 'system-policy' ] ) ;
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

    // =========================================================================
    // Constructor
    // =========================================================================

    /**
     * The model is read from the container by the id its init key names.
     */
    public function testTheConstructorWiresTheModel() :void
    {
        $model = $this->failingModel() ;

        $controller = new PoliciesController
        (
            ControllerContainer::create([ Documents::class => $model ]) ,
            [ ModelParam::MODEL => Documents::class ]
        ) ;

        $this->assertSame( $model , $controller->model ) ;
    }

    // =========================================================================
    // DELETE : the other paths
    // =========================================================================

    /**
     * Without route id, no policy is checked : the generic deletion answers that
     * nothing was named.
     */
    public function testDeleteWithoutIdIsLeftToTheGenericDeletion() :void
    {
        $response = $this->createController()->delete( $this->createRequest( 'DELETE' , '/policies' ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::BAD_REQUEST , 'No document ID provided.' ) ;
    }

    /**
     * 🚨 The ids of the query string are checked like the id of the route : a protected
     * policy named by `?id=` is refused, and nothing is deleted.
     */
    public function testDeleteChecksTheIdsOfTheQueryString() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'exist' , 'delete' ])->getMock() ;

        $model->expects( $this->never() )->method( 'delete' ) ;

        $model->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => ( $init[ Arango::VALUE ] ?? null ) === '2' ? $this->createPolicy( '2' , 'core-read' , protected: true ) : null
        ) ;

        $request  = $this->createRequest( 'DELETE' , '/policies' )->withQueryParams( [ Arango::ID => '1,2' ] ) ;
        $response = $this->constructController( $model )->delete( $request , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot delete the protected policy "core-read"' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::POLICY_PROTECTED , [ ApiRefusalField::POLICY => 'core-read' ] ) ;
    }

    /**
     * An unknown policy among several is skipped, and the protected one after it
     * is still refused.
     */
    public function testDeleteSkipsAnUnknownPolicyAndChecksTheNextOne() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'exist' , 'delete' ])->getMock() ;

        $model->expects( $this->never() )->method( 'delete' ) ;

        $model->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => ( $init[ Arango::VALUE ] ?? null ) === '2' ? $this->createPolicy( '2' , 'core-read' , protected: true ) : null
        ) ;

        $response = $this->constructController( $model )->delete( $this->createRequest( 'DELETE' , '/policies' ) , new Response() , [ Arango::ID => [ '1' , '2' ] ] ) ;

        $this->assertFailure( $response , HttpStatusCode::FORBIDDEN , 'Cannot delete the protected policy "core-read"' ) ;
        $this->assertRefusal( $response , HttpStatusCode::FORBIDDEN , ApiReason::POLICY_PROTECTED , [ ApiRefusalField::POLICY => 'core-read' ] ) ;
    }

    public function testDeleteAnswers500WhenThePolicyCannotBeRead() :void
    {
        $response = $this->constructController( $this->failingModel() )->delete( $this->createRequest( 'DELETE' , '/policies/1' ) , new Response() , [ Arango::ID => '1' ] ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'the base is down' ) ;
    }

    // =========================================================================
    // PATCH : the other paths
    // =========================================================================

    public function testPatchAnswers500WhenThePolicyCannotBeRead() :void
    {
        $request  = $this->createRequest( 'PATCH' , '/policies/1' , [ Schema::NAME => 'renamed' ] ) ;
        $response = $this->constructController( $this->failingModel() )->patch( $request , new Response() , [ Arango::ID => '1' ] ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'the base is down' ) ;
    }

    // =========================================================================
    // POST : the error of the error
    // =========================================================================

    /**
     * The generic creation catches its own failures : only a failure while it
     * reports one (here, the log line of its error) reaches the controller, which
     * answers a 500 with the message of that second failure.
     */
    public function testPostAnswers500WhenTheGenericCreationFailsToReportItsFailure() :void
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'insert' ])->getMock() ;

        $model->expects( $this->once() )->method( 'insert' )->willThrowException( new RuntimeException( 'the base is down' ) ) ;

        $logger     = new PoliciesFailingOnceLogger() ;
        $controller = $this->constructController( $model , [ PoliciesController::LOGGABLE => true ] , [ LoggerInterface::class => $logger ] ) ;

        $response = $controller->post( $this->createRequest( 'POST' , '/policies' , [ Schema::NAME => 'new-policy' ] ) , new Response() ) ;

        $this->assertFailure( $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'disk full' ) ;
        $this->assertCount( 1 , $logger->messages ) ;
        $this->assertStringEndsWith( '| disk full' , $logger->messages[ 0 ] ) ;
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
     * Builds the controller through its constructor, on the given model.
     *
     * @param array<string, mixed> $init    The other init keys.
     * @param array<string, mixed> $entries The other entries of the container.
     */
    private function constructController( Documents $model , array $init = [] , array $entries = [] ) :PoliciesController
    {
        return new PoliciesController( ControllerContainer::create( $entries ) , [ ModelParam::MODEL => $model , ...$init ] ) ;
    }

    /**
     * A policies model whose reads fail.
     */
    private function failingModel() :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;
        $model->method( 'get' )->willThrowException( new RuntimeException( 'the base is down' ) ) ;

        return $model ;
    }
}
