<?php

namespace tests\oihana\api\controllers\auth;

use oihana\api\auth\PermissionHolders;
use oihana\api\controllers\auth\PermissionsController;
use oihana\api\medias\enums\MediaRelation;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\auth\CapabilityEnforcerInterface;
use oihana\auth\PermissionSubjectResolverInterface;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\http\RequestAttribute;
use oihana\models\enums\ModelParam;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\Rule\InvocationOrder;
use PHPUnit\Framework\TestCase;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

use ReflectionProperty;

use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

use tests\oihana\api\auth\HoldersFixtureTrait;
use tests\oihana\api\controllers\ControllerContainer;
use tests\oihana\api\medias\MediaHeldFixtureTrait;
use tests\oihana\api\medias\MediaHeldModel;

/**
 * Essays `POST /permissions` : the `isPartOf` of the body is resolved to the
 * `_key` of its API — from an identifier, or from the default API when the body
 * names none — before the generic creation writes it.
 *
 * Essays `GET /permissions/{id}/access` too : who holds a permission, each list
 * shown to who may read it.
 */
#[CoversClass( PermissionsController::class )]
final class PermissionsControllerTest extends TestCase
{
    use HoldersFixtureTrait   ,
        MediaHeldFixtureTrait ;

    /**
     * The subjects that show every list of the access of a permission.
     */
    private const array ALL_LISTS = [ 'roles:list' , 'policies:list' , 'services:list' , 'users:list' ] ;

    /**
     * The body field carrying the parent API reference.
     */
    private const string IS_PART_OF = 'isPartOf' ;

    private const string API_IDENTIFIER = 'example-api' ;
    private const string API_KEY        = '71000001' ;

    /**
     * A body without `isPartOf` is written under the `_key` of the default API.
     */
    public function testAMissingApiIsTheDefaultOne() :void
    {
        $written = $this->post([ Schema::NAME => 'users:list' ]) ;

        $this->assertSame( self::API_KEY , $written[ self::IS_PART_OF ] ?? null ) ;
    }

    public function testAnApiIdentifierIsWrittenAsItsKey() :void
    {
        $written = $this->post([ Schema::NAME => 'users:list' , self::IS_PART_OF => self::API_IDENTIFIER ] , default : '' ) ;

        $this->assertSame( self::API_KEY , $written[ self::IS_PART_OF ] ?? null ) ;
    }

    /**
     * An API that cannot be resolved is left as sent, for the validation to judge.
     */
    public function testAnUnknownApiIsLeftAsSent() :void
    {
        $written = $this->post([ Schema::NAME => 'users:list' , self::IS_PART_OF => 'unknown-api' ] , default : '' ) ;

        $this->assertSame( 'unknown-api' , $written[ self::IS_PART_OF ] ?? null ) ;
    }

    /**
     * Without request, nothing is resolved : the generic creation receives no
     * `isPartOf`, not even the default one.
     */
    public function testWithoutRequestNothingIsResolved() :void
    {
        $written = null ;
        $model   = $this->permissionsModel( $written , $this->once() ) ;

        $this->assertNull( $this->controller( $model , self::API_IDENTIFIER )->post() ) ;
        $this->assertArrayNotHasKey( self::IS_PART_OF , $written ?? [] ) ;
    }

    public function testAccessReadsWhoHoldsThePermission() :void
    {
        [ $status , $access ] = $this->access( 'quotes' , self::ALL_LISTS ) ;

        $this->assertSame( HttpStatusCode::OK , $status ) ;
        $this->assertSame( [ '_key' => 'quotes' , 'subject' => 'quotes:list' , 'effect' => 'allow' ] , $access[ 'permission' ] ) ;
        $this->assertSame( [ 'permission' , 'everyone' , 'roles' , 'policies' , 'services' , 'users' ] , array_keys( $access ) ) ;
        $this->assertSame( 4 , $access[ 'users' ][ 'total' ] ) ;
        $this->assertCount( 4 , $access[ 'users' ][ 'items' ] ) ;
    }

    /**
     * Each list asks for the permission that lists the resource itself : without it, the list is absent.
     */
    public function testAListTheCallerCannotReadIsAbsent() :void
    {
        $this->assertSame( [ 'permission' , 'everyone' , 'roles' ] , array_keys( $this->access( 'quotes' , [ 'roles:list' ] )[ 1 ] ) ) ;
        $this->assertSame( [ 'permission' , 'everyone' , 'users' ] , array_keys( $this->access( 'quotes' , [ 'users:list' ] )[ 1 ] ) ) ;
        $this->assertSame( [ 'permission' , 'everyone' ]           , array_keys( $this->access( 'quotes' , [] )[ 1 ] ) ) ;
        $this->assertSame( [ 'permission' , 'everyone' ]           , array_keys( $this->access( 'quotes' , self::ALL_LISTS , user : null )[ 1 ] ) , 'nobody is told : nothing is shown' ) ;
    }

    public function testTheSubjectOfAListCanBeAnother() :void
    {
        $requires = [ PermissionsController::REQUIRES => [ 'users' => 'accounts:list' ] ] ;

        $this->assertArrayNotHasKey( 'users' , $this->access( 'quotes' , [ 'users:list'    ] , init : $requires )[ 1 ] ) ;
        $this->assertArrayHasKey   ( 'users' , $this->access( 'quotes' , [ 'accounts:list' ] , init : $requires )[ 1 ] ) ;
        $this->assertArrayHasKey   ( 'roles' , $this->access( 'quotes' , [ 'roles:list'    ] , init : $requires )[ 1 ] , 'the others keep theirs' ) ;
    }

    public function testTheUsersComeByPage() :void
    {
        $users = $this->access( 'quotes' , self::ALL_LISTS , query : [ 'limit' => '1' , 'offset' => '2' ] )[ 1 ][ 'users' ] ;

        $this->assertSame( 4 , $users[ 'total' ] ) ;
        $this->assertSame( [ '73005' ] , array_column( $users[ 'items' ] , '_key' ) ) ;
    }

    public function testAPermissionThatIsNotThereIsNotFound() :void
    {
        $this->assertSame( HttpStatusCode::NOT_FOUND , $this->access( 'nothing' , self::ALL_LISTS )[ 0 ] ) ;
    }

    public function testAccessNeedsTheHolders() :void
    {
        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->access( 'quotes' , self::ALL_LISTS , init : [ PermissionsController::HOLDERS => null ] )[ 0 ] ) ;
    }

    /**
     * The roles and the policies are given their icon where they have a color ; what a holder comes through has neither.
     */
    public function testTheRolesAndThePoliciesHaveTheirIcon() :void
    {
        $before = $this->access( 'quotes' , self::ALL_LISTS )[ 1 ] ;
        $access = $this->access( 'quotes' , self::ALL_LISTS , init : $this->icons() )[ 1 ] ;

        $this->assertSame( [ self::heldShown( '42' ) , null ] , array_column( $access[ 'roles' ] , 'icon' ) , 'the designer has one, the seller has none' ) ;
        $this->assertSame( [ self::heldShown( '45' ) ] , array_column( $access[ 'policies' ] , 'icon' ) ) ;

        foreach ( [ 'roles' , 'policies' ] as $list )
        {
            foreach ( array_keys( $access[ $list ] ) as $index )
            {
                unset( $access[ $list ][ $index ][ 'icon' ] ) ;
            }
        }

        $this->assertSame( $before , $access , 'nothing else changes' ) ;
    }

    public function testAListTheCallerCannotReadIsNotAskedForItsIcons() :void
    {
        $policies = new MediaHeldModel() ;
        $access   = $this->access( 'quotes' , [ 'roles:list' ] , init : $this->icons( $policies ) )[ 1 ] ;

        $this->assertSame( [ 'permission' , 'everyone' , 'roles' ] , array_keys( $access ) ) ;
        $this->assertSame( self::heldShown( '42' ) , $access[ 'roles' ][ 0 ][ 'icon' ] ) ;
        $this->assertSame( [] , $policies->calls ) ;
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * Reads who holds a permission, and answers the status with the result.
     *
     * @param string                $permission The key of the permission.
     * @param list<string>          $granted    The subjects of the permissions of the caller.
     * @param array<string, string> $query      The parameters of the query.
     * @param array<string, mixed>  $init       The options of the controller, over those of the test.
     * @param string|null           $user       The account of the caller.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function access( string $permission , array $granted , array $query = [] , array $init = [] , ?string $user = 'u42' ) :array
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => ( $init[ Arango::VALUE ] ?? null ) === 'quotes' && ( $init[ Arango::KEY ] ?? null ) === Schema::_KEY
                ? (object) [ Schema::_KEY => 'quotes' , 'subject' => 'quotes:list' ]
                : null
        ) ;

        // The subject stands for the object : the catalog resolves one into the other.
        $resolver = $this->createStub( PermissionSubjectResolverInterface::class ) ;
        $resolver->method( 'resolve' )->willReturnCallback( fn( string $subject ) :array => [ 'object' => $subject , 'action' => 'GET' ] ) ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;
        $enforcer->method( 'enforceObjectAction' )->willReturnCallback( fn( string $userId , string $object ) :bool => $userId === 'u42' && in_array( $object , $granted , true ) ) ;

        $controller = new PermissionsController
        (
            ControllerContainer::create( [ PermissionHolders::class => $this->holders() ] ) ,
            [
                ModelParam::MODEL              => $model ,
                PermissionsController::HOLDERS => PermissionHolders::class ,
                ...$init
            ]
        ) ;

        new ReflectionProperty( $controller , 'capabilityEnforcer'        )->setValue( $controller , $enforcer ) ;
        new ReflectionProperty( $controller , 'permissionSubjectResolver' )->setValue( $controller , $resolver ) ;

        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , "/permissions/$permission/access" )->withQueryParams( $query )->withAttribute( RequestAttribute::USER_ID , $user ) ;
        $response = $controller->access( $request , new Response() , [ Schema::ID => $permission ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;

        $body   = json_decode( (string) $response->getBody() , true ) ;
        $result = is_array( $body ) ? ( $body[ 'result' ] ?? null ) : null ;

        return [ $response->getStatusCode() , is_array( $result ) ? $result : [] ] ;
    }

    /**
     * The options that show the icons of the roles and of the policies.
     *
     * @param MediaHeldModel|null $policies The model of the policies, in place of that of the test.
     *
     * @return array<string, mixed>
     */
    private function icons( ?MediaHeldModel $policies = null ) :array
    {
        return
        [
            MediaRelation::HELD =>
            [
                'icon' =>
                [
                    'roles'    => new MediaHeldModel( [ '70007' => self::heldIcon( '42' ) ] ) ,
                    'policies' => $policies ?? new MediaHeldModel( [ '71003' => self::heldIcon( '45' ) ] ) ,
                ] ,
            ] ,
            MediaRelation::HELD_READER => $this->heldReader() ,
        ] ;
    }

    /**
     * An apis model knowing the fictional API by its key and its identifier.
     */
    private function apisModel() :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' ])->getStub() ;

        $model->method( 'get' )->willReturnCallback
        (
            fn( array $init ) :?object => ( $init[ Arango::VALUE ] ?? null ) === self::API_IDENTIFIER && ( $init[ Arango::KEY ] ?? null ) === Schema::IDENTIFIER
                ? (object) [ Schema::_KEY => self::API_KEY ]
                : null
        ) ;

        return $model ;
    }

    /**
     * Builds the controller through its constructor.
     */
    private function controller( Documents $model , string $default ) :PermissionsController
    {
        return new PermissionsController
        (
            ControllerContainer::create() ,
            [
                ModelParam::MODEL                         => $model ,
                PermissionsController::APIS_MODEL         => $this->apisModel() ,
                PermissionsController::DEFAULT_IDENTIFIER => $default ,
            ]
        ) ;
    }

    /**
     * A permissions model that keeps the document it is asked to insert.
     *
     * @param array<string, mixed>|null $written    Filled with the inserted document.
     * @param InvocationOrder           $insertions How many insertions are expected.
     */
    private function permissionsModel( ?array &$written , InvocationOrder $insertions ) :Documents
    {
        $model = $this->getMockBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods([ 'get' , 'insert' ])->getMock() ;

        $model->expects( $insertions )->method( 'insert' )->willReturnCallback
        (
            function( array $init ) use ( &$written ) :object
            {
                $written = (array) ( $init[ Arango::DOC ] ?? [] ) ;
                return (object) [ Schema::_KEY => '800001' , ...$written ] ;
            }
        ) ;

        return $model ;
    }

    /**
     * Posts the given body and answers the document the model was asked to insert.
     *
     * @param array<string, mixed> $body The body of the request.
     *
     * @return array<string, mixed>|null
     */
    private function post( array $body , string $default = self::API_IDENTIFIER ) :?array
    {
        $written = null ;
        $model   = $this->permissionsModel( $written , $this->once() ) ;

        $this->controller( $model , $default )->post( $this->request( $body ) , new Response() ) ;

        return $written ;
    }

    /**
     * The creation request with its body.
     *
     * @param array<string, mixed> $body The body of the request.
     */
    private function request( array $body ) :ServerRequestInterface
    {
        return new ServerRequestFactory()->createServerRequest( 'POST' , '/permissions' )->withParsedBody( $body ) ;
    }
}
