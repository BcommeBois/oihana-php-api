<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;

use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediaShareRecipientsController ;
use oihana\api\medias\MediaShares ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\RequestAttribute ;
use oihana\models\interfaces\DocumentsModel ;
use oihana\models\interfaces\ListModel ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;
use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaSharesModel ;

/**
 * Tests of {@see MediaShareRecipientsController} : the users and the roles a caller may share with, found by their
 * names.
 *
 * The caller is the user {@see self::USER}, Lea Dubois. The other users : Léa Martin, Paul Martin, Hugo Léandre
 * (disabled) and Zoe Roux. The roles : `sellers` (« Vendeurs »), `admin`, and `superadmin`, hidden.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareRecipientsController::class )]
final class MediaShareRecipientsControllerTest extends TestCase
{
    use MediaAccountsStubTrait ;

    /**
     * The capabilities of a caller who sends into the posters.
     */
    private const array SENDER = [ 'catalogue.posters' , 'upload.posters' ] ;

    /**
     * The capabilities of a reader of the posters.
     */
    private const array READER = [ 'catalogue.posters' ] ;

    /**
     * Asks the directory.
     *
     * @param list<string>          $granted The capabilities of the caller.
     * @param array<string, string> $query   The query.
     */
    private function ask( array $granted , array $query , bool $m2m = false ) :Response
    {
        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/shares/recipients' )
            ->withAttribute( RequestAttribute::USER_ID , 'u42' )
            ->withQueryParams( $query ) ;

        $response = $this->withAccounts( $this->controller( $granted ) , $m2m )->list( $request , new SlimResponse() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Builds the controller, granting the given capabilities on `/medias` to the user `u42`.
     *
     * @param list<string> $granted
     */
    private function controller( array $granted ) :MediaShareRecipientsController
    {
        $reflection = new ReflectionClass( MediaShareRecipientsController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $object === '/medias' && $prefix === CapabilityAction::PARAM && in_array( $capability , $granted , true )
        ) ;

        $users = $this->createStub( DocumentsModel::class ) ;

        $users->method( 'list' )->willReturn
        ([
            (object) [ '_key' => self::USER , 'givenName' => 'Lea'  , 'familyName' => 'Dubois'  , 'status' => 'active'   ] ,
            (object) [ '_key' => '4710'     , 'givenName' => 'Léa'  , 'familyName' => 'Martin'  , 'status' => 'active'   ] ,
            (object) [ '_key' => '4711'     , 'givenName' => 'Paul' , 'familyName' => 'Martin'  , 'status' => 'active'   ] ,
            (object) [ '_key' => '4712'     , 'givenName' => 'Hugo' , 'familyName' => 'Léandre' , 'status' => 'disabled' ] ,
            (object) [ '_key' => '4713'     , 'givenName' => 'Zoe'  , 'familyName' => 'Roux'    , 'status' => 'invited'  ] ,
        ]) ;

        $roles = $this->createStub( ListModel::class ) ;

        $roles->method( 'list' )->willReturn
        ([
            (object) [ '_key' => 'r1' , 'name' => 'superadmin' , 'alternateName' => (object) [ 'fr' => 'Super administrateur' ] ] ,
            (object) [ '_key' => 'r2' , 'name' => 'sellers'    , 'alternateName' => (object) [ 'fr' => 'Vendeurs' , 'en' => 'Sellers' ] , 'color' => '#F97316' ] ,
            (object) [ '_key' => 'r3' , 'name' => 'admin'      , 'alternateName' => null ] ,
        ]) ;

        $reflection->getProperty( 'baseUrl'            )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'application/pdf' ] , 1048576 ) ] ) ) ;
        $reflection->getProperty( 'hiddenRoles'        )->setValue( $controller , [ 'superadmin' , 'guest' ] ) ;
        $reflection->getProperty( 'model'              )->setValue( $controller , $users ) ;
        $reflection->getProperty( 'roles'              )->setValue( $controller , $roles ) ;

        return $controller ;
    }

    /**
     * The result of a response.
     *
     * @return array<mixed>
     */
    private static function found( Response $response ) :array
    {
        $json = json_decode( (string) $response->getBody() , true ) ;

        return is_array( $json ) && is_array( $json[ 'result' ] ?? null ) ? $json[ 'result' ] : [] ;
    }

    public function testTheSearchIgnoresTheCaseAndTheAccents() :void
    {
        $response = $this->ask( self::SENDER , [ 'search' => 'LEA' ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame
        (
            [ [ 'additionalType' => 'user' , '_key' => '4710' , 'givenName' => 'Léa' , 'familyName' => 'Martin' ] ] ,
            self::found( $response ) ,
            'not the caller, not Hugo Léandre who is disabled'
        ) ;
    }

    public function testTheUsersComeFirstThenTheRolesEachByName() :void
    {
        $result = self::found( $this->ask( self::SENDER , [ 'search' => 'ma' ] ) ) ;

        $this->assertSame( [ '4710' , '4711' ] , array_column( $result , '_key' ) , 'Léa then Paul Martin, by given name' ) ;

        $result = self::found( $this->ask( self::SENDER , [ 'search' => 'in' ] ) ) ;

        $this->assertSame( [ 'user' , 'user' , 'role' ] , array_column( $result , 'additionalType' ) ) ;
        $this->assertSame( [ '4710' , '4711' , 'r3' ] , array_column( $result , '_key' ) , 'admin, never superadmin' ) ;
    }

    public function testARoleIsFoundByItsAlternateNamesAndServedWithThem() :void
    {
        $this->assertSame
        (
            [ [ 'additionalType' => 'role' , '_key' => 'r2' , 'name' => 'sellers' , 'alternateName' => [ 'fr' => 'Vendeurs' , 'en' => 'Sellers' ] , 'color' => '#F97316' ] ] ,
            self::found( $this->ask( self::SENDER , [ 'search' => 'vendeur' ] ) )
        ) ;

        $this->assertSame( [] , self::found( $this->ask( self::SENDER , [ 'search' => 'super' ] ) ) , 'a hidden role' ) ;
        $this->assertSame( [ null ] , array_column( self::found( $this->ask( self::SENDER , [ 'search' => 'admin' ] ) ) , 'color' ) , 'a role without a color' ) ;
        $this->assertArrayHasKey( 'color' , MediaShareRecipientsController::ROLE_FIELDS , 'asked of the model' ) ;
    }

    public function testAnInvitedUserIsARecipient() :void
    {
        $this->assertSame( [ '4713' ] , array_column( self::found( $this->ask( self::SENDER , [ 'search' => 'zo' ] ) ) , '_key' ) ) ;
    }

    public function testTheTypeAndTheLimitNarrowTheRecipients() :void
    {
        $this->assertSame( [ 'r3' ] , array_column( self::found( $this->ask( self::SENDER , [ 'search' => 'in' , 'additionalType' => 'role' ] ) ) , '_key' ) ) ;
        $this->assertSame( [ '4710' , '4711' ] , array_column( self::found( $this->ask( self::SENDER , [ 'search' => 'in' , 'additionalType' => 'user' ] ) ) , '_key' ) ) ;
        $this->assertSame( [ '4710' ] , array_column( self::found( $this->ask( self::SENDER , [ 'search' => 'in' , 'limit' => '1' ] ) ) , '_key' ) ) ;
    }

    public function testASearchTooShortOrAQueryUnreadIsRefused() :void
    {
        $this->assertSame( 422 , $this->ask( self::SENDER , [] )->getStatusCode() , 'no search' ) ;
        $this->assertSame( 422 , $this->ask( self::SENDER , [ 'search' => ' l ' ] )->getStatusCode() , 'one character' ) ;
        $this->assertSame( 422 , $this->ask( self::SENDER , [ 'search' => 'lea' , 'additionalType' => 'team' ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->ask( self::SENDER , [ 'search' => 'lea' , 'limit' => '0' ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->ask( self::SENDER , [ 'search' => 'lea' , 'limit' => '51' ] )->getStatusCode() ) ;
    }

    public function testOnlyWhoMayShareSomethingReadsTheDirectory() :void
    {
        $this->assertSame( 403 , $this->ask( self::READER , [ 'search' => 'lea' ] )->getStatusCode() , 'a reader' ) ;
        $this->assertSame( 200 , $this->ask( [ 'manage.posters' ] , [ 'search' => 'lea' ] )->getStatusCode() , 'a manager' ) ;
        $this->assertSame( 401 , $this->ask( self::SENDER , [ 'search' => 'lea' ] , m2m : true )->getStatusCode() , 'a service' ) ;
    }

    /**
     * Asks the directory for a caller without any capability, who receives a folder with the rights given, or none, and
     * owns a media, or none.
     *
     * @param array<string, mixed> $rights
     */
    private function statusFor( array $rights , bool $owner = false ) :int
    {
        $edges = new MediaSharesModel() ;

        if ( $rights !== [] )
        {
            $edges->edges[ '9001' ] = [ '_key' => '9001' , '_from' => 'medias_folders/200' , '_to' => 'users/' . self::USER , 'catalogue' => 'posters' , ...$rights ] ;
        }

        $shares = new MediaShares
        (
            $edges ,
            [
                'folder' => new MediaShareEndsModel() ,
                'media'  => new MediaShareEndsModel( $owner ? [ '100042' => [ 'owner' => self::USER ] ] : [] ) ,
                'user'   => new MediaShareEndsModel( [ self::USER => [ 'status' => 'active' ] ] ) ,
                'role'   => new MediaShareEndsModel() ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel()
        ) ;

        $controller = $this->withAccounts( $this->controller( [] ) ) ;

        new ReflectionClass( MediaShareRecipientsController::class )->getProperty( 'readShares' )->setValue( $controller , $shares ) ;

        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/medias/shares/recipients' )
            ->withAttribute( RequestAttribute::USER_ID , 'u42' )
            ->withQueryParams( [ 'search' => 'lea' ] ) ;

        $response = $controller->list( $request , new SlimResponse() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response->getStatusCode() ;
    }

    public function testWhoSharesThroughAShareOrOwnsAMediaReadsTheDirectory() :void
    {
        $this->assertSame( 403 , $this->statusFor( [] ) ) ;
        $this->assertSame( 403 , $this->statusFor( [ 'role' => 'view' ] ) ) ;
        $this->assertSame( 403 , $this->statusFor( [ 'role' => 'contribute' ] ) , 'he owns nothing yet' ) ;
        $this->assertSame( 200 , $this->statusFor( [ 'role' => 'contribute' , 'canShare' => true ] ) ) ;
        $this->assertSame( 200 , $this->statusFor( [ 'role' => 'manage' ] ) ) ;
        $this->assertSame( 200 , $this->statusFor( [] , true ) , 'the owner of a media' ) ;
    }

    public function testWhoAdministersTheClosedFoldersReadsTheDirectory() :void
    {
        $this->assertSame( 403 , $this->ask( [] , [ 'search' => 'lea' ] )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->ask( [ 'closed.admin' ] , [ 'search' => 'lea' ] )->getStatusCode() ) ;
    }
}
