<?php

namespace tests\oihana\api\medias\controllers ;

use DI\Container ;

use oihana\api\medias\controllers\MediasController ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\enums\MediaProvenance ;
use oihana\arango\clients\cursor\enums\CursorField ;
use oihana\arango\db\ArangoDB ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;

use Psr\Http\Message\ResponseInterface as Response ;
use Psr\Log\LoggerInterface ;
use Psr\Log\NullLogger ;

use ReflectionProperty ;

use Slim\Psr7\UploadedFile ;

/**
 * Tests of the accounts a media names in {@see MediasController} : `owner`, `author` and `service` written when a file
 * is sent, and `owner`, `author`, `contributor` changed by `PATCH /medias/{id}`.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediasController::class )]
final class MediasControllerAccountsTest extends MediasControllerTestCase
{
    /**
     * The capabilities of a caller who manages the posters.
     */
    private const array MANAGER = [ 'catalogue.posters' , 'manage.posters' , 'upload.posters' ] ;

    /**
     * Sends a PATCH.
     *
     * @param array<string, mixed> $body
     */
    private function patch( string $key , array $body ) :Response
    {
        $request  = $this->request( 'PATCH' , '/medias/' . $key )->withParsedBody( $body ) ;
        $response = $this->controller( self::MANAGER )->patch( $request , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Records a file through the way in, and returns the key of its record.
     */
    private function record() :string
    {
        $record = $this->recorder()->record( 'posters' , $this->png() , MediaProvenance::UPLOADED ) ;

        $this->assertIsObject( $record ) ;

        $key = $record->{ Schema::_KEY } ?? null ;

        $this->assertIsString( $key ) ;

        return $key ;
    }

    /**
     * Sends a file into the posters, as the user or as the service.
     */
    private function send( bool $m2m = false ) :Response
    {
        $file = $this->png() ;

        $request = $this->request( 'POST' , '/medias' )
                        ->withParsedBody( [ 'catalogue' => 'posters' ] )
                        ->withUploadedFiles( [ 'file' => new UploadedFile( $file , basename( $file ) , 'image/png' , (int) filesize( $file ) ) ] ) ;

        $response = $this->controller( self::MANAGER , $m2m )->post( $request , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * The stored record.
     *
     * @return array<string, mixed>
     */
    private function stored( string $key ) :array
    {
        foreach ( $this->records->records as $record )
        {
            if ( $record[ Schema::_KEY ] === $key )
            {
                return $record ;
            }
        }

        $this->fail( 'No record ' . $key ) ;
    }

    // ------------------------------------------------------------------ sending

    public function testTheUserWhoSendsAFileIsItsOwnerAndItsAuthor() :void
    {
        $response = $this->send() ;
        $key      = self::json( $response )[ 'result' ][ '_key' ] ?? null ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsString( $key ) ;

        $record = $this->stored( $key ) ;

        $this->assertSame( self::USER , $record[ Schema::OWNER  ] ?? null , 'the user, by its key' ) ;
        $this->assertSame( self::USER , $record[ Schema::AUTHOR ] ?? null ) ;
        $this->assertNull( $record[ MediaProp::SERVICE ] ?? null , 'a person sent it' ) ;
    }

    public function testAFileSentByAServiceHasNoOwnerNorAuthor() :void
    {
        $response = $this->send( m2m : true ) ;
        $key      = self::json( $response )[ 'result' ][ '_key' ] ?? null ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsString( $key ) ;

        $record = $this->stored( $key ) ;

        $this->assertNull( $record[ Schema::OWNER  ] ?? null , 'a service is not a person' ) ;
        $this->assertNull( $record[ Schema::AUTHOR ] ?? null ) ;
        $this->assertSame( self::SERVICE , $record[ MediaProp::SERVICE ] ?? null ) ;
    }

    public function testTheFormCannotNameTheAccounts() :void
    {
        $file = $this->png() ;

        $request = $this->request( 'POST' , '/medias' )
                        ->withParsedBody( [ 'catalogue' => 'posters' , 'owner' => self::OTHER_USER ] )
                        ->withUploadedFiles( [ 'file' => new UploadedFile( $file , basename( $file ) , 'image/png' , (int) filesize( $file ) ) ] ) ;

        $response = $this->controller( self::MANAGER )->post( $request , $this->response() ) ;

        $this->assertInstanceOf( Response::class , $response ) ;
        $this->assertSame( 422 , $response->getStatusCode() ) ;
    }

    // ------------------------------------------------------------------ change

    public function testAManagerChangesTheAccounts() :void
    {
        $key = $this->record() ;

        $response = $this->patch( $key , [ 'owner' => self::OTHER_USER , 'author' => ' ' . self::OTHER_USER . ' ' , 'contributor' => [ self::USER , self::OTHER_USER , self::USER , '' ] ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;

        $record = $this->stored( $key ) ;

        $this->assertSame( self::OTHER_USER , $record[ Schema::OWNER  ] ?? null ) ;
        $this->assertSame( self::OTHER_USER , $record[ Schema::AUTHOR ] ?? null , 'trimmed' ) ;
        $this->assertSame( [ self::USER , self::OTHER_USER ] , $record[ Schema::CONTRIBUTOR ] ?? null , 'the empty and repeated keys left out' ) ;
    }

    public function testNullOrAnEmptyListClearsThem() :void
    {
        $key = $this->record() ;

        $this->patch( $key , [ 'owner' => self::USER , 'contributor' => [ self::USER ] ] ) ;

        $this->assertSame( 200 , $this->patch( $key , [ 'owner' => null , 'author' => '' , 'contributor' => null ] )->getStatusCode() ) ;

        $record = $this->stored( $key ) ;

        $this->assertNull( $record[ Schema::OWNER  ] ?? null ) ;
        $this->assertNull( $record[ Schema::AUTHOR ] ?? null ) ;
        $this->assertSame( [] , $record[ Schema::CONTRIBUTOR ] ?? null ) ;
    }

    public function testAKeyNoUserHoldsIsRefused() :void
    {
        $key = $this->record() ;

        $response = $this->patch( $key , [ 'contributor' => [ self::USER , '79999' ] ] ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
        $this->assertStringContainsString( '79999' , (string) $response->getBody() ) ;
        $this->assertArrayNotHasKey( Schema::CONTRIBUTOR , $this->stored( $key ) , 'nothing is written' ) ;
    }

    /**
     * The same two answers from a real {@see Documents} : a stand-in that answers in its place hid that it looked for
     * the key in another attribute than `_key`, and refused every account.
     */
    public function testTheModelOfTheUsersFindsAnAccountByItsKey() :void
    {
        $key = $this->record() ;

        foreach ( [ self::OTHER_USER => 200 , '79999' => 422 ] as $owner => $status )
        {
            $request    = $this->request( 'PATCH' , '/medias/' . $key )->withParsedBody( [ 'owner' => (string) $owner ] ) ;
            $controller = $this->controller( self::MANAGER ) ;

            new ReflectionProperty( $controller , 'usersModel' )->setValue( $controller , $this->usersModel() ) ;

            $response = $controller->patch( $request , $this->response() , [ 'id' => $key ] ) ;

            $this->assertInstanceOf( Response::class , $response ) ;
            $this->assertSame( $status , $response->getStatusCode() , (string) $owner ) ;
        }

        $this->assertSame( self::OTHER_USER , $this->stored( $key )[ Schema::OWNER ] ?? null ) ;
    }

    /**
     * The model of the users, on a database that holds {@see self::USER} and {@see self::OTHER_USER} : it counts the
     * keys a query gives it, when that query reads them in `_key`.
     */
    private function usersModel() :Documents
    {
        $database = $this->createStub( ArangoDB::class ) ;
        $asked    = [] ;

        $database->method( 'execute' )->willReturnSelf() ;
        $database->method( 'prepare' )->willReturnCallback( function( array $data ) use ( $database , &$asked ) :ArangoDB
        {
            $asked = $data ;
            return $database ;
        } ) ;

        $database->method( 'getFirstResult' )->willReturnCallback( function() use ( &$asked ) :int
        {
            $query = $asked[ CursorField::QUERY     ] ?? null ;
            $binds = $asked[ CursorField::BIND_VARS ] ?? null ;

            return is_string( $query ) && is_array( $binds ) && str_contains( $query , 'FILTER doc._key IN' )
                 ? count( array_intersect( [ self::USER , self::OTHER_USER ] , $binds ) )
                 : 0 ;
        } ) ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container , [ Arango::DATABASE => $database , AQL::COLLECTION => 'users' , AQL::LAZY => false ] ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function unreadable() :array
    {
        return
        [
            'an owner that is not a text'      => [ [ 'owner'       => 73005 ] ] ,
            'contributors that are not a list' => [ [ 'contributor' => self::USER ] ] ,
            'contributors given by key'        => [ [ 'contributor' => [ 'a' => self::USER ] ] ] ,
            'a contributor that is not a text' => [ [ 'contributor' => [ 73005 ] ] ] ,
            'the service'                      => [ [ 'service'     => '72002' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider( 'unreadable' )]
    public function testAnAccountThatCannotBeReadIsRefused( array $body ) :void
    {
        $this->assertSame( 422 , $this->patch( $this->record() , $body )->getStatusCode() ) ;
    }
}
