<?php

namespace tests\oihana\api\controllers\auth ;

use oihana\api\controllers\AddressedPropertyController ;
use oihana\api\controllers\auth\MeController ;
use oihana\api\controllers\auth\MePropertyController ;
use oihana\api\controllers\auth\MeServicesController ;
use oihana\api\controllers\auth\PoliciesController ;
use oihana\api\controllers\auth\RolesController ;
use oihana\api\controllers\auth\ServicesController ;
use oihana\api\controllers\auth\UserServicesController ;
use oihana\api\controllers\auth\UsersController ;
use oihana\api\medias\controllers\MediaDocumentsController ;
use oihana\api\medias\controllers\traits\MediaHeldDocumentsTrait ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\enums\Output ;
use oihana\enums\http\HttpStatusCode ;
use oihana\enums\http\RequestAttribute ;
use oihana\models\interfaces\ListModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\MediaHeldFixtureTrait ;

/**
 * The icon of the roles and of the policies another record holds, in the answer of every controller that shows them.
 *
 * The values are fictional.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( AddressedPropertyController::class )]
#[CoversClass( MeController::class )]
#[CoversClass( MeServicesController::class )]
#[CoversClass( MePropertyController::class )]
#[CoversClass( MediaDocumentsController::class )]
#[CoversClass( ServicesController::class )]
#[CoversClass( UserServicesController::class )]
#[CoversClass( UsersController::class )]
#[CoversTrait( MediaHeldDocumentsTrait::class )]
final class HeldIconsTest extends TestCase
{
    use MediaHeldFixtureTrait ;

    /**
     * The person who asks, with his roles and their policies.
     *
     * @return array<string, mixed>
     */
    private static function person() :array
    {
        return [ '_key' => '12' , 'identifier' => 'u42' , 'roles' => [ (object) [ '_key' => '7' , 'policies' => [ (object) [ '_key' => '21' ] ] ] , (object) [ '_key' => '8' ] ] ] ;
    }

    /**
     * @return array<string, mixed>
     */
    private static function service() :array
    {
        return [ '_key' => '12' , 'owner' => '12' , 'policies' => [ (object) [ '_key' => '21' ] , (object) [ '_key' => '22' ] ] ] ;
    }

    /**
     * The controllers : how each is built and asked, what its model reads, where the records held are, and where they are in
     * its answer.
     *
     * @return array<string, array{ class-string , string , array<string, mixed> , array<string, string> , array<string, string> , 5? : array<string, mixed> }>
     */
    public static function answers() :array
    {
        $roles    = [ 'roles' => 'roles' , 'roles.policies' => 'policies' ] ;
        $policies = [ 'policies' => 'policies' ] ;
        $person   = [ 'roles.0' => '42' , 'roles.0.policies.0' => '45' , 'roles.1' => '' ] ;
        $service  = [ 'policies.0' => '45' , 'policies.1' => '' ] ;

        return
        [
            'a user'                      => [ UsersController::class             , 'get'   , self::person()  , $roles    , $person  ] ,
            'the users'                   => [ UsersController::class             , 'list'  , self::person()  , $roles    , [ '0.roles.0' => '42' , '0.roles.0.policies.0' => '45' , '0.roles.1' => '' ] ] ,
            'a user, once changed'        => [ UsersController::class             , 'patch' , self::person()  , $roles    , $person  ] ,
            'the roles of a user'         => [ AddressedPropertyController::class , 'get'   , self::person()  , $roles    , [ '0' => '42' , '0.policies.0' => '45' , '1' => '' ] , [ Arango::PROPERTY => 'roles' ] ] ,
            'my account'                  => [ MeController::class                , 'get'   , self::person()  , $roles    , $person  ] ,
            'my roles'                    => [ MePropertyController::class        , 'get'   , self::person()  , $roles    , [ '0' => '42' , '0.policies.0' => '45' , '1' => '' ] , [ MePropertyController::PROPERTY => 'roles' ] ] ,
            'a service'                   => [ ServicesController::class          , 'get'   , self::service() , $policies , $service ] ,
            'the services'                => [ ServicesController::class          , 'list'  , self::service() , $policies , [ '0.policies.0' => '45' , '0.policies.1' => '' ] ] ,
            'one of my services'          => [ MeServicesController::class        , 'get'   , self::service() , $policies , $service ] ,
            'my services'                 => [ MeServicesController::class        , 'list'  , self::service() , $policies , [ '0.policies.0' => '45' , '0.policies.1' => '' ] ] ,
            'the services of a user'      => [ UserServicesController::class      , 'list'  , self::service() , $policies , [ '0.policies.0' => '45' , '0.policies.1' => '' ] ] ,
            'a role'                      => [ RolesController::class             , 'get'   , self::service() , $policies , $service ] ,
            'a policy'                    => [ PoliciesController::class          , 'get'   , self::person()  , [ 'roles' => 'roles' ] , [ 'roles.0' => '42' , 'roles.1' => '' ] ] ,
            'a profile, and its one role' => [ MediaDocumentsController::class    , 'list'  , [ '_key' => '12' , 'role' => (object) [ '_key' => '7' ] ] , [ 'role' => 'roles' ] , [ '0.role' => '42' ] ] ,
        ] ;
    }

    /**
     * @param class-string          $class
     * @param array<string, mixed>  $document
     * @param array<string, string> $held
     * @param array<string, string> $icons
     * @param array<string, mixed>  $options
     */
    #[DataProvider( 'answers' )]
    public function testTheRecordsHeldAreShownWithTheirIcon( string $class , string $method , array $document , array $held , array $icons , array $options = [] ) :void
    {
        $result = $this->answer( $class , $method , $document , $held , $options ) ;

        foreach ( $icons as $path => $icon )
        {
            $record = self::at( $result , $path ) ;

            $this->assertArrayHasKey( 'icon' , $record , $path ) ;
            $this->assertEquals( $icon === '' ? null : self::heldShown( $icon ) , $record[ 'icon' ] , $path ) ;
        }
    }

    /**
     * Without the option, an answer is what it was.
     *
     * @param class-string          $class
     * @param array<string, mixed>  $document
     * @param array<string, string> $held
     * @param array<string, string> $icons
     * @param array<string, mixed>  $options
     */
    #[DataProvider( 'answers' )]
    public function testWithoutTheOptionNoIconIsAdded( string $class , string $method , array $document , array $held , array $icons , array $options = [] ) :void
    {
        $result = $this->answer( $class , $method , $document , [] , $options ) ;

        foreach ( array_keys( $icons ) as $path )
        {
            $this->assertArrayNotHasKey( 'icon' , self::at( $result , (string) $path ) ) ;
        }
    }

    /**
     * Asks a controller, and gives the result of its answer.
     *
     * @param class-string          $class
     * @param array<string, mixed>  $document
     * @param array<string, string> $held
     * @param array<string, mixed>  $options
     */
    private function answer( string $class , string $method , array $document , array $held , array $options ) :mixed
    {
        $models = [ 'policies' => $this->heldPolicies() , 'roles' => $this->heldRoles() ] ;
        $model  = $this->model( $document ) ;

        $controller = new $class
        (
            ControllerContainer::create() ,
            [
                Arango::MODEL              => $model ,
                MeController::USERS_MODEL  => $model ,
                MediaRelation::HELD        => $held === [] ? [] : [ 'icon' => array_map( static fn( string $name ) :ListModel => $models[ $name ] , $held ) ] ,
                MediaRelation::HELD_READER => $this->heldReader() ,
                ...$options ,
            ]
        ) ;

        $request  = new ServerRequestFactory()->createServerRequest( strtoupper( $method === 'list' ? 'get' : $method ) , '/' )->withAttribute( RequestAttribute::USER_ID , 'u42' )->withParsedBody( [] ) ;
        $response = $controller->{ $method }( $request , new Response() , [ Arango::ID => '12' ] ) ;

        $this->assertInstanceOf( ResponseInterface::class , $response ) ;
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() , (string) $response->getBody() ) ;

        $body = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $body ) ? ( $body[ Output::RESULT ] ?? null ) : null ;
    }

    /**
     * What a result holds at a path.
     *
     * @return array<mixed>
     */
    private static function at( mixed $result , string $path ) :array
    {
        foreach ( explode( '.' , $path ) as $name )
        {
            $result = is_array( $result ) ? ( $result[ $name ] ?? null ) : null ;
        }

        self::assertIsArray( $result , $path ) ;

        return $result ;
    }

    /**
     * A model that holds one document, read anew each time.
     *
     * @param array<string, mixed> $document
     */
    private function model( array $document ) :Documents
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'exist' , 'foundRows' , 'get' , 'list' , 'update' ] )->getStub() ;
        $read  = static fn() :object => (object) unserialize( serialize( $document ) ) ;

        $model->method( 'exist'     )->willReturn( true ) ;
        $model->method( 'foundRows' )->willReturn( 1 ) ;
        $model->method( 'get'       )->willReturnCallback( $read ) ;
        $model->method( 'list'      )->willReturnCallback( static fn() :array => [ $read() ] ) ;
        $model->method( 'update'    )->willReturnCallback( static fn() :object => (object) [ '_key' => '12' ] ) ;

        return $model ;
    }
}
