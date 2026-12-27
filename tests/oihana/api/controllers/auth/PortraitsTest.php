<?php

namespace tests\oihana\api\controllers\auth ;

use RuntimeException ;

use oihana\api\controllers\auth\MeController ;
use oihana\api\controllers\auth\UsersController ;
use oihana\api\medias\MediaPortraits ;
use oihana\api\medias\controllers\traits\MediaPortraitTrait ;
use oihana\api\medias\enums\MediaRelation ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\models\interfaces\ListModel ;
use oihana\zitadel\ZitadelClient ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\CoversTrait ;
use PHPUnit\Framework\Attributes\DataProvider ;

use Psr\Http\Message\ResponseInterface as Response ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\PortraitTestCase ;

/**
 * The photo of the persons, in the answer of the controllers that show them.
 *
 * @package tests\oihana\api\controllers\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( MeController::class )]
#[CoversClass( UsersController::class )]
#[CoversTrait( MediaPortraitTrait::class )]
final class PortraitsTest extends PortraitTestCase
{
    /**
     * @return array<string, array{ class-string<MeController|UsersController> , string }>
     */
    public static function answers() :array
    {
        return
        [
            'a user'               => [ UsersController::class , 'get'   ] ,
            'the users'            => [ UsersController::class , 'list'  ] ,
            'a user, once changed' => [ UsersController::class , 'patch' ] ,
            'my account'           => [ MeController::class    , 'get'   ] ,
        ] ;
    }

    /**
     * @param class-string<MeController|UsersController> $class
     */
    #[DataProvider( 'answers' )]
    public function testAPersonIsShownWithThePhoto( string $class , string $method ) :void
    {
        $without = $this->answer( $class , $method , [ MediaRelation::PORTRAITS => $this->portraits ] ) ;

        $this->assertArrayHasKey( 'image' , $without ) ;
        $this->assertNull( $without[ 'image' ] ) ;

        $this->portraits->replace( '12' , $this->photo() ) ;

        $image = $this->answer( $class , $method , [ MediaRelation::PORTRAITS => $this->portraits ] )[ 'image' ] ?? null ;

        $this->assertIsArray( $image ) ;
        $this->assertSame( self::USERS . '/12/image' , $image[ 'contentUrl' ] ?? null ) ;
    }

    /**
     * @param class-string<MeController|UsersController> $class
     */
    #[DataProvider( 'answers' )]
    public function testWithoutTheOptionAnAnswerIsWhatItWas( string $class , string $method ) :void
    {
        $this->portraits->replace( '12' , $this->photo() ) ;

        $this->assertArrayNotHasKey( 'image' , $this->answer( $class , $method , [] ) ) ;
    }

    /**
     * @param class-string<MeController|UsersController> $class
     */
    #[DataProvider( 'answers' )]
    public function testAReadingThatFailsKeepsNobodyFromBeingShown( string $class , string $method ) :void
    {
        $this->portraits->replace( '12' , $this->photo() ) ;

        $medias = $this->createStub( ListModel::class ) ;

        $medias->method( 'list' )->willThrowException( new RuntimeException( 'The database is down.' ) ) ;

        $portraits = new MediaPortraits( $this->attacher , $this->recorder() , $this->releaser() , $this->purger() , $medias , $this->catalogues , $this->users , self::USERS ) ;

        $this->assertSame( '12' , $this->answer( $class , $method , [ MediaRelation::PORTRAITS => $portraits ] )[ '_key' ] ?? null ) ;
    }

    /**
     * The person just created is read again : he has no photo yet, and is told so.
     */
    public function testAPersonJustCreatedHasNoPhotoYet() :void
    {
        $model   = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'exist' , 'get' , 'insert' , 'list' ] )->getStub() ;
        $zitadel = static::getStubBuilder( ZitadelClient::class )->disableOriginalConstructor()->onlyMethods( [ 'findUserByEmail' ] )->getStub() ;
        $read    = static fn() :object => (object) [ '_key' => '12' ] ;

        $model->method( 'exist'  )->willReturn( false ) ;
        $model->method( 'get'    )->willReturnCallback( $read ) ;
        $model->method( 'insert' )->willReturnCallback( $read ) ;
        $model->method( 'list'   )->willReturn( [] ) ;

        $zitadel->method( 'findUserByEmail' )->willReturn( (object) [ 'id' => 'u42' , 'state' => 'USER_STATE_ACTIVE' ] ) ;

        $controller = new UsersController( ControllerContainer::create() , [ Arango::MODEL => $model , UsersController::ZITADEL_CLIENT => $zitadel , MediaRelation::PORTRAITS => $this->portraits ] ) ;
        $response   = $controller->post( $this->request( 'POST' , '/users' )->withParsedBody( [ 'givenName' => 'Lea' , 'familyName' => 'Martin' , 'email' => 'lea@example.com' ] ) , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $person = self::json( $response )[ 'result' ] ?? null ;

        $this->assertIsArray( $person , (string) $response->getBody() ) ;
        $this->assertArrayHasKey( 'image' , $person ) ;
        $this->assertNull( $person[ 'image' ] ) ;
    }

    /**
     * Asks a controller, and gives the person it answers.
     *
     * @param class-string<MeController|UsersController> $class
     * @param array<string, mixed>                       $options
     *
     * @return array<mixed>
     */
    private function answer( string $class , string $method , array $options ) :array
    {
        $model = static::getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'exist' , 'foundRows' , 'get' , 'list' , 'update' ] )->getStub() ;
        $read  = static fn() :object => (object) [ '_key' => '12' , 'identifier' => 'u42' ] ;

        $model->method( 'exist'     )->willReturn( true ) ;
        $model->method( 'foundRows' )->willReturn( 1 ) ;
        $model->method( 'get'       )->willReturnCallback( $read ) ;
        $model->method( 'list'      )->willReturnCallback( static fn() :array => [ $read() ] ) ;
        $model->method( 'update'    )->willReturnCallback( $read ) ;

        $controller = new $class( ControllerContainer::create() , [ Arango::MODEL => $model , MeController::USERS_MODEL => $model , ...$options ] ) ;
        $request    = $this->request( strtoupper( $method === 'list' ? 'get' : $method ) , '/' )->withParsedBody( [] ) ;
        $response   = $controller->{ $method }( $request , $this->response() , [ Arango::ID => '12' ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 200 , $response->getStatusCode() , (string) $response->getBody() ) ;

        $result = self::json( $response )[ 'result' ] ?? null ;
        $person = is_array( $result ) && $method === 'list' ? ( $result[ 0 ] ?? null ) : $result ;

        $this->assertIsArray( $person ) ;

        return $person ;
    }
}
