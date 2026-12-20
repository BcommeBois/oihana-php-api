<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediaSharesController ;
use oihana\api\medias\MediaShares ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\RequestAttribute ;
use oihana\models\interfaces\DocumentsModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;
use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaSharesModel ;

/**
 * Tests of {@see MediaSharesController} : read, make, change and remove the shares of a folder or a media — by a
 * manager of the catalogue, or by the owner of a media.
 *
 * The caller is the user {@see self::USER}. In `posters`, the folder « Decks » (200), the media `deck.jpg` (100042,
 * owned by the caller) and `pine.jpg` (100044, owned by another). In `invoices`, the folder « Paid » (201). Paul (4711)
 * receives the shares.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaSharesController::class )]
final class MediaSharesControllerTest extends TestCase
{
    use MediaAccountsStubTrait ;

    /**
     * The capabilities of a manager of the posters.
     */
    private const array MANAGER = [ 'catalogue.posters' , 'manage.posters' ] ;

    /**
     * The capabilities of a reader of the posters.
     */
    private const array READER = [ 'catalogue.posters' ] ;

    private MediaSharesModel $edges ;

    private MediaShares $shares ;

    protected function setUp() :void
    {
        $this->edges = new MediaSharesModel() ;

        $this->shares = new MediaShares
        (
            $this->edges ,
            [
                'folder' => new MediaShareEndsModel
                ([
                    '200' => [ 'name' => 'Decks' , 'catalogue' => 'posters'  ] ,
                    '201' => [ 'name' => 'Paid'  , 'catalogue' => 'invoices' ] ,
                ]) ,
                'media' => new MediaShareEndsModel
                ([
                    '100042' => [ 'name' => 'deck.jpg' , 'catalogue' => 'posters' , 'owner' => self::USER       , 'trashed' => null ] ,
                    '100044' => [ 'name' => 'pine.jpg' , 'catalogue' => 'posters' , 'owner' => self::OTHER_USER , 'trashed' => null ] ,
                ]) ,
                'user' => new MediaShareEndsModel
                ([
                    self::USER => [ 'givenName' => 'Lea'  , 'familyName' => 'Dubois' , 'status' => 'active' ] ,
                    '4711'     => [ 'givenName' => 'Paul' , 'familyName' => 'Martin' , 'status' => 'active' ] ,
                ]) ,
                'role' => new MediaShareEndsModel( [ 'sellers' => [ 'name' => 'Sellers' ] ] ) ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            static fn() :string => '2027-01-12T08:00:00.000Z'
        ) ;
    }

    /**
     * Asks a method of the controller, and returns its response.
     *
     * @param list<string>              $granted The capabilities of the caller.
     * @param array<string, mixed>|null $body    The body of the request.
     */
    private function ask( string $method , array $granted , ?string $type , string $key , ?array $body = null ) :Response
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/medias/shares' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $response = $this->controller( $granted , $type )->{ $method }( $request , new SlimResponse() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Builds the controller, granting the given capabilities on `/medias` to the user `u42`.
     *
     * @param list<string> $granted
     */
    private function controller( array $granted , ?string $type ) :MediaSharesController
    {
        $reflection = new ReflectionClass( MediaSharesController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $object === '/medias' && $prefix === CapabilityAction::PARAM && in_array( $capability , $granted , true )
        ) ;

        $catalogues = new Catalogues
        ([
            new Catalogue( 'posters'  , 'Posters'  , [ 'image/*' ]         , 1048576 , maxPixels : 1000000 ) ,
            new Catalogue( 'invoices' , 'Invoices' , [ 'application/pdf' ] , 1048576 ) ,
        ]) ;

        $reflection->getProperty( 'baseUrl'            )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , $catalogues ) ;
        $reflection->getProperty( 'model'              )->setValue( $controller , $this->createStub( DocumentsModel::class ) ) ;
        $reflection->getProperty( 'shares'             )->setValue( $controller , $this->shares ) ;
        $reflection->getProperty( 'type'               )->setValue( $controller , $type ) ;

        return $this->withAccounts( $controller ) ;
    }

    /**
     * Decodes the body of a response.
     *
     * @return array<mixed>
     */
    private static function json( Response $response ) :array
    {
        $json = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $json ) ? $json : [] ;
    }

    /**
     * Makes a share, as a manager, and returns its key.
     */
    private function share( string $type , string $key , string $role = 'view' ) :string
    {
        $response = $this->ask( 'post' , self::MANAGER , $type , $key , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => $role ] ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;

        $result = self::json( $response )[ 'result' ] ?? null ;

        $this->assertIsArray( $result ) ;
        $this->assertIsString( $result[ '_key' ] ?? null ) ;

        return $result[ '_key' ] ;
    }

    public function testAManagerSharesAFolder() :void
    {
        $response = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'contribute' , 'canShare' => true ] ) ;
        $result   = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertSame( [ 'type' => 'folder' , '_key' => '200' , 'name' => 'Decks' ] , $result[ 'object' ] ) ;
        $this->assertSame( [ 'type' => 'user' , '_key' => '4711' , 'givenName' => 'Paul' , 'familyName' => 'Martin' ] , $result[ 'recipient' ] ) ;
        $this->assertSame( 'contribute' , $result[ 'role' ] ) ;
        $this->assertTrue( $result[ 'canShare' ] ) ;
        $this->assertSame( 'active' , $result[ 'status' ] ) ;
        $this->assertSame( self::USER , $result[ 'author' ] , 'the user, by its key' ) ;
    }

    public function testAManagerReadsTheSharesOfAFolder() :void
    {
        $first = $this->share( 'folder' , '200' ) ;

        $response = $this->ask( 'list' , self::MANAGER , 'folder' , '200' ) ;
        $result   = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertCount( 1 , $result ) ;
        $this->assertSame( $first , $result[ 0 ][ '_key' ] ?? null ) ;
    }

    public function testOnlyWhoMayShareAnObjectSeesOrMakesItsShares() :void
    {
        $this->assertSame( 403 , $this->ask( 'list' , self::READER  , 'folder' , '200'  )->getStatusCode() , 'a reader' ) ;
        $this->assertSame( 404 , $this->ask( 'list' , self::MANAGER , 'folder' , '201'  )->getStatusCode() , 'a catalogue he cannot read' ) ;
        $this->assertSame( 404 , $this->ask( 'list' , self::MANAGER , 'folder' , '999'  )->getStatusCode() , 'no such folder' ) ;
        $this->assertSame( 403 , $this->ask( 'post' , self::READER  , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' ] )->getStatusCode() ) ;
        $this->assertSame( [] , $this->edges->edges ) ;
    }

    public function testTheOwnerOfAMediaSharesItToBeSeen() :void
    {
        $view = $this->ask( 'post' , self::READER , 'media' , '100042' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' ] ) ;
        $more = $this->ask( 'post' , self::READER , 'media' , '100042' , [ 'recipientType' => 'role' , 'recipient' => 'sellers' , 'role' => 'contribute' ] ) ;

        $this->assertSame( 201 , $view->getStatusCode() ) ;
        $this->assertSame( 403 , $more->getStatusCode() ) ;
        $this->assertSame( 'tooMuch' , self::json( $more )[ 'reason' ] ?? null ) ;
        $this->assertSame( 403 , $this->ask( 'post' , self::READER , 'media' , '100044' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' ] )->getStatusCode() , 'not his media' ) ;
    }

    public function testARefusalSaysItsReason() :void
    {
        $first = $this->share( 'folder' , '200' ) ;
        $twice = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'manage' ] ) ;

        $this->assertSame( 409 , $twice->getStatusCode() ) ;
        $this->assertSame( 'alreadyShared' , self::json( $twice )[ 'reason' ] ?? null ) ;
        $this->assertSame( $first , self::json( $twice )[ 'share' ] ?? null , 'the share already there' ) ;

        $nobody = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'role' => 'view' ] ) ;

        $this->assertSame( 422 , $nobody->getStatusCode() ) ;
        $this->assertSame( 'recipient' , self::json( $nobody )[ 'reason' ] ?? null ) ;

        $this->assertSame( 422 , $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' , 'note' => 'x' ] )->getStatusCode() , 'a property a share does not take' ) ;
        $this->assertSame( 422 , $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => self::USER , 'role' => 'view' ] )->getStatusCode() , 'himself' ) ;
    }

    public function testAManagerChangesAShare() :void
    {
        $key      = $this->share( 'folder' , '200' ) ;
        $response = $this->ask( 'patch' , self::MANAGER , null , $key , [ 'role' => 'manage' ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( 'manage' , self::json( $response )[ 'result' ][ 'role' ] ?? null ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , self::MANAGER , null , $key , [ 'recipient' => 'sellers' ] )->getStatusCode() , 'the recipient does not change' ) ;
        $this->assertSame( 404 , $this->ask( 'patch' , self::MANAGER , null , '1' , [ 'role' => 'view' ] )->getStatusCode() ) ;
    }

    public function testTheOwnerDoesNotChangeAShareAboveWhatHeGives() :void
    {
        $key = $this->share( 'media' , '100042' , 'contribute' ) ;

        $this->assertSame( 403 , $this->ask( 'patch'  , self::READER , null , $key , [ 'role' => 'view' ] )->getStatusCode() ) ;
        $this->assertSame( 403 , $this->ask( 'delete' , self::READER , null , $key )->getStatusCode() ) ;
        $this->assertCount( 1 , $this->edges->edges ) ;
    }

    public function testAManagerRemovesAShare() :void
    {
        $key = $this->share( 'folder' , '200' ) ;

        $this->assertSame( 403 , $this->ask( 'delete' , self::READER  , null , $key )->getStatusCode() ) ;
        $this->assertSame( 204 , $this->ask( 'delete' , self::MANAGER , null , $key )->getStatusCode() ) ;
        $this->assertSame( [] , $this->edges->edges ) ;
        $this->assertSame( 404 , $this->ask( 'delete' , self::MANAGER , null , $key )->getStatusCode() ) ;
    }
}
