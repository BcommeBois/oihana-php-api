<?php

namespace tests\oihana\api\medias\controllers ;

use Closure ;
use ReflectionClass ;
use ReflectionProperty ;

use oihana\api\medias\controllers\MediaFoldersController ;
use oihana\api\medias\controllers\MediaSharesController ;
use oihana\api\mail\EmailTemplateRenderer ;
use oihana\api\mail\MailerService ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\controllers\MediaClosedFoldersController ;
use oihana\api\medias\enums\MediaProp ;
use oihana\api\medias\MediaAttacher ;
use oihana\api\medias\MediaClosedFolders ;
use oihana\api\medias\MediaClosedNotifier ;
use oihana\api\medias\MediaFolders ;
use oihana\api\medias\MediaProperties ;
use oihana\api\medias\MediaResource ;
use oihana\api\medias\MediaResources ;
use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShareLinkSigner ;
use oihana\api\medias\MediaShares ;
use oihana\arango\enums\Arango ;
use oihana\models\interfaces\DocumentsModel ;
use oihana\models\interfaces\GetModel ;

use org\schema\constants\Schema ;

use PHPUnit\Framework\Attributes\CoversClass ;

use Psr\Http\Message\ResponseInterface as Response ;

use Symfony\Component\Mailer\Envelope ;
use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\Email ;
use Symfony\Component\Mime\RawMessage ;

use Twig\Environment ;
use Twig\Loader\ArrayLoader ;

use tests\oihana\api\medias\MediaLinksModel ;
use tests\oihana\api\medias\MediaPropertiesModel ;
use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaShareLinksModel ;
use tests\oihana\api\medias\MediaSharesModel ;
use tests\oihana\api\medias\controllers\traits\MediaRefusalAssertionTrait ;

use xyz\oihana\schema\medias\MediaFolder ;

/**
 * Tests of the closed folders in {@see MediaFoldersController} and {@see MediaSharesController} : close a folder, open
 * it again, and what its closing keeps from those it is not shared with.
 *
 * The tree : in `posters`, « Clients » (100) holds « Contracts » (101), which holds « 2026 » (102) ; « Fences » (103)
 * lies at the root. The caller ({@see self::USER}) manages the catalogue unless a test says otherwise ; Zoe
 * ({@see self::OTHER_USER}) is the other one.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaClosedFoldersController::class )]
#[CoversClass( MediaFoldersController::class )]
#[CoversClass( MediaSharesController::class )]
final class MediaFoldersControllerClosedTest extends MediasControllerTestCase
{
    use MediaRefusalAssertionTrait ;

    /**
     * The capabilities of a manager of the posters.
     */
    private const array MANAGER = [ 'catalogue.posters' , 'manage.posters' , 'upload.posters' ] ;

    /**
     * The capabilities of who administers the closed folders : he reads no catalogue.
     */
    private const array ADMIN = [ 'closed.admin' ] ;

    private MediaSharesModel $edges ;

    /**
     * The catalogues that let the share links out, when a test gives some.
     */
    private ?Catalogues $lets = null ;

    /**
     * The share links, when a test makes some.
     */
    private ?MediaShareLinks $links = null ;

    /**
     * The mails sent to those who manage a closed folder : the address, and the text.
     *
     * @var list<array{string, string}>
     */
    private array $mails = [] ;

    /**
     * The properties of the shops, once a test links a media.
     */
    private ?MediaProperties $properties = null ;

    private MediaShares $shares ;

    /**
     * The number of transactions.
     */
    private int $transactions = 0 ;

    /**
     * The links between the media and the shops.
     */
    private ?MediaLinksModel $uses = null ;

    protected function setUp() :void
    {
        parent::setUp() ;

        $clients   = $this->folderRecords->add( 'Clients'   , 'posters' ) ;
        $contracts = $this->folderRecords->add( 'Contracts' , 'posters' , $clients ) ;

        $this->folderRecords->add( '2026'   , 'posters' , $contracts ) ;
        $this->folderRecords->add( 'Fences' , 'posters' ) ;

        $this->edges  = new MediaSharesModel() ;
        $this->shares = new MediaShares
        (
            $this->edges ,
            [
                'folder' => $this->folderRecords ,
                'media'  => new MediaShareEndsModel() ,
                'user'   => new MediaShareEndsModel
                ([
                    self::USER       => [ 'givenName' => 'Lea' , 'familyName' => 'Dubois' , 'status' => 'active' ] ,
                    self::OTHER_USER => [ 'givenName' => 'Zoe' , 'familyName' => 'Roux'   , 'status' => 'active' , 'email' => 'zoe@example.org' ] ,
                ]) ,
                'role'   => new MediaShareEndsModel( [ 'sellers' => [ 'name' => 'Sellers' ] ] ) ,
            ] ,
            [ 'folder' => 'medias_folders' , 'media' => 'medias' , 'user' => 'users' , 'role' => 'roles' ] ,
            new MediaShareEndsModel() ,
            static fn() :string => gmdate( 'Y-m-d\TH:i:s.000\Z' )
        ) ;
    }

    /**
     * Asks a method of the folders, and returns its response.
     *
     * @param array<string, mixed>|null $body
     * @param list<string>              $granted
     */
    private function ask( string $method , ?string $key = null , ?array $body = null , array $granted = self::MANAGER , bool $m2m = false ) :Response
    {
        $request = $this->request( 'POST' , '/medias/folders' ) ;

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $response = $this->folders( $granted , $m2m )->{ $method }( $request , $this->response() , $key === null ? [] : [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Asks a method of the shares, and returns its response.
     *
     * @param array<string, mixed>|null $body
     * @param list<string>              $granted
     */
    private function askShares( string $method , ?string $type , string $key , ?array $body = null , array $granted = self::MANAGER ) :Response
    {
        $controller = $this->wired( MediaSharesController::class , $granted ) ;

        new ReflectionProperty( MediaSharesController::class , 'model'  )->setValue( $controller , $this->createStub( DocumentsModel::class ) ) ;
        new ReflectionProperty( MediaSharesController::class , 'shares' )->setValue( $controller , $this->shares ) ;
        new ReflectionProperty( MediaSharesController::class , 'type'   )->setValue( $controller , $type ) ;

        new ReflectionProperty( MediaSharesController::class , 'closedNotifier' )->setValue( $controller , $this->notifier() ) ;

        $response = $controller->{ $method }( $this->request( 'POST' , '/medias/shares' )->withParsedBody( $body ) , $this->response() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * Asks a method of the closed folders, and returns its response.
     *
     * @param array<string, mixed>|null $body
     * @param list<string>              $granted
     */
    private function askClosed( string $method , ?string $key = null , ?array $body = null , array $granted = self::ADMIN , bool $m2m = false ) :Response
    {
        $controller = $this->wired( MediaClosedFoldersController::class , $granted , $m2m ) ;
        $source     = $this->controller( $granted ) ;
        $catalogues = new ReflectionProperty( $source , 'catalogues' )->getValue( $source ) ;
        $tree       = new MediaFolders( $this->folderRecords , $this->records , static fn( Closure $work ) :mixed => $work() ) ;

        $this->assertInstanceOf( Catalogues::class , $catalogues ) ;

        new ReflectionProperty( MediaClosedFoldersController::class , 'closed'   )->setValue( $controller , new MediaClosedFolders( $tree , $this->shares , $catalogues , $this->links , $this->attacher() ) ) ;
        new ReflectionProperty( MediaClosedFoldersController::class , 'model'    )->setValue( $controller , $this->createStub( DocumentsModel::class ) ) ;
        new ReflectionProperty( MediaClosedFoldersController::class , 'notifier' )->setValue( $controller , $this->notifier() ) ;

        $response = $controller->{ $method }( $this->request( 'POST' , '/medias/folders/closed' )->withParsedBody( $body ) , $this->response() , $key === null ? [] : [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        return $response ;
    }

    /**
     * The mails to those who manage a closed folder, kept in {@see self::$mails}.
     */
    private function notifier() :MediaClosedNotifier
    {
        $keep   = function( RawMessage $message ) :void
        {
            if ( $message instanceof Email )
            {
                $this->mails[] = [ $message->getTo()[ 0 ]->getAddress() , (string) $message->getHtmlBody() ] ;
            }
        } ;
        $mailer = new class( $keep ) implements MailerInterface
        {
            public function __construct( private readonly Closure $keep )
            {
            }

            public function send( RawMessage $message , ?Envelope $envelope = null ) :void
            {
                ( $this->keep )( $message ) ;
            }
        } ;

        $renderer = new EmailTemplateRenderer( new Environment( new ArrayLoader( [ 'media-closed.html' => '{{ objectName }} : {{ change }}|{{ access }}' ] ) ) ) ;

        return new MediaClosedNotifier( new MailerService( $mailer , $renderer , 'noreply@example.org' ) , $this->shares , 'https://app.example.org/{share}' ) ;
    }

    /**
     * Closes a folder, as the caller.
     */
    private function close( string $key ) :void
    {
        $this->assertSame( 200 , $this->ask( 'patch' , $key , [ 'closed' => true ] )->getStatusCode() ) ;
    }

    /**
     * Returns a field of a folder.
     */
    private function field( string $key , string $field ) :mixed
    {
        return array_find( $this->folderRecords->folders , static fn( array $folder ) :bool => $folder[ Schema::_KEY ] === $key )[ $field ] ?? null ;
    }

    /**
     * The controller of the folders.
     *
     * @param list<string> $granted
     */
    private function folders( array $granted , bool $m2m = false ) :MediaFoldersController
    {
        $controller = $this->wired( MediaFoldersController::class , $granted , $m2m ) ;
        $model      = $this->createStub( DocumentsModel::class ) ;

        $model->method( 'delete' )->willReturnCallback( fn( array $init = [] ) :mixed => $this->folderRecords->delete( $init ) ) ;
        $model->method( 'get'    )->willReturnCallback( fn( array $init = [] ) :mixed => $this->folderRecords->get( $init ) ) ;
        $model->method( 'insert' )->willReturnCallback( fn( array $init = [] ) :mixed => $this->folderRecords->insert( $init ) ) ;
        $model->method( 'update' )->willReturnCallback( fn( array $init = [] ) :mixed => $this->folderRecords->update( $init ) ) ;

        $atomic = function( Closure $work ) :mixed
        {
            $this->transactions++ ;
            return $work() ;
        } ;

        new ReflectionProperty( MediaFoldersController::class , 'attacher' )->setValue( $controller , $this->attacher() ) ;
        new ReflectionProperty( MediaFoldersController::class , 'links'    )->setValue( $controller , $this->links ) ;
        new ReflectionProperty( MediaFoldersController::class , 'model'    )->setValue( $controller , $model ) ;
        new ReflectionProperty( MediaFoldersController::class , 'folders'  )->setValue( $controller , new MediaFolders( $this->folderRecords , $this->records , $atomic ) ) ;

        return $controller ;
    }

    /**
     * Forgets the shares of the caller on a folder : he is someone else, who holds the same capabilities.
     */
    private function leave( string $folder ) :void
    {
        $this->edges->edges = array_filter
        (
            $this->edges->edges ,
            static fn( array $edge ) :bool => $edge[ Schema::_FROM ] !== 'medias_folders/' . $folder || $edge[ Schema::_TO ] !== 'users/' . self::USER
        ) ;
    }

    /**
     * Gives a user, or a role, a share of a folder, and returns its key.
     *
     * @param array<string, mixed> $rights
     */
    private function give( string $folder , string $to , array $rights ) :string
    {
        $edge = $this->edges->insert
        ([
            Arango::DOC =>
            [
                Schema::_FROM        => 'medias_folders/' . $folder ,
                Schema::_TO          => $to ,
                MediaProp::CATALOGUE => 'posters' ,
                'allFiles'           => false ,
                'canShare'           => false ,
                'expires'            => null ,
                'author'             => self::OTHER_USER ,
                ...$rights ,
            ] ,
        ]) ;

        return is_object( $edge ) && is_string( $edge->{ Schema::_KEY } ?? null ) ? $edge->{ Schema::_KEY } : '' ;
    }

    /**
     * Builds a controller with what both take : the capabilities, the catalogues, the shares, the accounts.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     * @param list<string>    $granted
     *
     * @return T
     */
    private function wired( string $class , array $granted , bool $m2m = false ) :object
    {
        $source     = $this->controller( $granted ) ;
        $reflection = new ReflectionClass( $class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        foreach ( [ 'baseUrl' , 'capabilityEnforcer' , 'capabilityObject' , 'catalogues' ] as $property )
        {
            $reflection->getProperty( $property )->setValue( $controller , new ReflectionProperty( $source , $property )->getValue( $source ) ) ;
        }

        $reflection->getProperty( 'readShares' )->setValue( $controller , $this->shares ) ;

        if ( $this->lets !== null )
        {
            $reflection->getProperty( 'catalogues' )->setValue( $controller , $this->lets ) ;
        }

        return $this->withAccounts( $controller , $m2m ) ;
    }

    // ------------------------------------------------------------------ close

    public function testAManagerClosesAFolderAndHoldsIt() :void
    {
        $this->records->records[] = [ Schema::_KEY => '1' , MediaProp::ANCESTORS => [ '100' , '101' , '102' ] ] ;
        $this->records->records[] = [ Schema::_KEY => '2' , MediaProp::ANCESTORS => [ '100' ] ] ;

        $response = $this->ask( 'patch' , '101' , [ 'closed' => true ] ) ;
        $folder   = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertIsArray( $folder ) ;
        $this->assertTrue( $folder[ 'closed' ] ) ;
        $this->assertSame( [ 'upload' => true , 'create' => true , 'createClosed' => true , 'update' => true , 'delete' => true , 'deposits' => false , 'events' => true , 'share' => true , 'shareCode' => false , 'shareDeposit' => false , 'shareLink' => false , 'close' => true ] , $folder[ 'can' ] ) ;

        $this->assertSame( 1 , $this->transactions , 'the folder and what it holds, together' ) ;
        $this->assertSame( '101' , $this->field( '101' , 'closedIn' ) ) ;
        $this->assertIsString( $this->field( '101' , 'closedDate' ) , 'each closing has its date : the links let into another fall' ) ;
        $this->assertNull( $this->field( '102' , 'closedDate' ) ) ;
        $this->assertSame( '101' , $this->field( '102' , 'closedIn' ) ) ;
        $this->assertNull( $this->field( '100' , 'closedIn' ) ) ;
        $this->assertSame( '101' , $this->records->find( '1' )[ 'closedIn' ] ?? null ) ;
        $this->assertNull( $this->records->find( '2' )[ 'closedIn' ] ?? null ) ;

        $edge = array_values( $this->edges->edges )[ 0 ] ?? [] ;

        $this->assertSame( [ 'medias_folders/101' , 'users/' . self::USER , 'manage' , null ] , [ $edge[ '_from' ] ?? null , $edge[ '_to' ] ?? null , $edge[ 'role' ] ?? null , $edge[ 'expires' ] ?? null ] ) ;
    }

    public function testOnlyAUserWhoManagesTheCatalogueCloses() :void
    {
        $this->give( '101' , 'users/' . self::USER , [ 'role' => 'manage' ] ) ;

        $this->assertRefused( 403 , 'closing' , $this->ask( 'patch' , '101' , [ 'closed' => true ] , [ 'catalogue.posters' ] ) , 'a share that manages it is not enough' ) ;
        $this->assertRefused( 403 , 'closing' , $this->ask( 'patch' , '101' , [ 'closed' => true ] , m2m : true ) , 'a service' ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , '101' , [ 'closed' => 'yes' ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , '101' , [ 'closed' => null ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , '101' , [ 'closed' => true , 'isPartOf' => null ] )->getStatusCode() , 'not moved by the same body' ) ;
        $this->assertNull( $this->field( '101' , 'closed' ) ) ;
        $this->assertSame( 0 , $this->transactions ) ;
    }

    public function testAFolderIsMadeClosed() :void
    {
        $response = $this->ask( 'post' , null , [ 'name' => 'Salaries' , 'catalogue' => 'posters' , 'closed' => true ] ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertTrue( $this->field( '104' , 'closed' ) ) ;
        $this->assertSame( '104' , $this->field( '104' , 'closedIn' ) ) ;
        $this->assertCount( 1 , $this->edges->edges ) ;

        $this->assertRefused( 403 , 'closing' , $this->ask( 'post' , null , [ 'name' => 'Other' , 'catalogue' => 'posters' , 'closed' => true ] , m2m : true ) , 'a service would lose it at once' ) ;

        $this->give( '100' , 'users/' . self::USER , [ 'role' => 'manage' ] ) ;

        $this->assertRefused( 403 , 'closing' , $this->ask( 'post' , null , [ 'name' => 'Other' , 'catalogue' => 'posters' , 'isPartOf' => '100' , 'closed' => true ] , [ 'catalogue.posters' ] ) ) ;
    }

    public function testACatalogueThatKeepsItsFoldersOpenClosesNoneMore() :void
    {
        $this->close( '101' ) ;

        $this->lets = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , security : new MediaSecurity( closedFolders : false ) ) ] ) ;

        $can = function( string $key ) :mixed
        {
            $folder = self::json( $this->ask( 'get' , $key ) )[ 'result' ] ?? null ;

            $this->assertIsArray( $folder ) ;
            $this->assertIsArray( $folder[ 'can' ] ?? null ) ;

            return [ $folder[ 'can' ][ 'close' ] ?? null , $folder[ 'can' ][ 'createClosed' ] ?? null ] ;
        } ;

        $this->assertSame( [ true , false ] , $can( '101' ) , 'a folder closed before is opened again, and holds no closed one more' ) ;
        $this->assertSame( [ false , false ] , $can( '100' ) ) ;

        $refused = $this->ask( 'post' , null , [ 'name' => 'Salaries' , 'catalogue' => 'posters' , 'closed' => true ] ) ;
        $turned  = $this->ask( 'patch' , '100' , [ 'closed' => true ] ) ;

        $this->assertSame( 422 , $refused->getStatusCode() ) ;
        $this->assertStringContainsString( 'does not let its folders be closed' , (string) $refused->getBody() ) ;
        $this->assertSame( [ 'closedFolders' , 'closedFolders' ] , [ self::json( $refused )[ 'reason' ] ?? null , self::json( $turned )[ 'reason' ] ?? null ] ) ;
        $this->assertSame( 422 , $turned->getStatusCode() ) ;
        $this->assertSame( 201 , $this->ask( 'post' , null , [ 'name' => 'Salaries' , 'catalogue' => 'posters' ] )->getStatusCode() , 'an open one is made' ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , '101' , [ 'closed' => false ] )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , '101' , [ 'closed' => true ] )->getStatusCode() , 'once opened, it stays so' ) ;
        $this->assertTrue( $this->field( '100' , 'closed' ) !== true ) ;
    }

    public function testAFolderMadeInAClosedOneLiesInIt() :void
    {
        $this->close( '101' ) ;

        $this->assertSame( 201 , $this->ask( 'post' , null , [ 'name' => '2027' , 'catalogue' => 'posters' , 'isPartOf' => '102' ] )->getStatusCode() ) ;
        $this->assertSame( '101' , $this->field( '104' , 'closedIn' ) ) ;
    }

    public function testWhoMayCloseIsToldWhatItWouldHide() :void
    {
        $this->records->records =
        [
            [ Schema::_KEY => '1' , MediaProp::ANCESTORS => [ '100' , '101' ] , Schema::OWNER => self::USER ] ,
            [ Schema::_KEY => '2' , MediaProp::ANCESTORS => [ '100' , '101' , '102' ] , Schema::OWNER => self::OTHER_USER , Schema::DATE_PUBLISHED => '2027-01-02T10:00:00Z' ] ,
            [ Schema::_KEY => '3' , MediaProp::ANCESTORS => [ '100' , '101' ] , Schema::OWNER => self::OTHER_USER , MediaProp::TRASHED => '2027-01-02T10:00:00Z' ] ,
        ] ;

        $this->give( '102' , 'users/' . self::OTHER_USER , [ 'role' => 'view' ] ) ;
        $this->give( '101' , 'roles/sellers' , [ 'role' => 'view' ] ) ;
        $this->give( '101' , 'users/' . self::OTHER_USER , [ 'role' => 'view' ] ) ;

        $this->link( '2' , '12' ) ;
        $this->link( '2' , '13' ) ;
        $this->link( '3' , '12' ) ;

        $read = function( array $granted , array $query = [ 'closing' => 'true' ] , bool $typed = false ) :object
        {
            $init    = [] ;
            $fields  = [ Schema::_KEY => '101' , MediaProp::CATALOGUE => 'posters' , MediaProp::ANCESTORS => [ '100' ] , MediaProp::CLOSED_IN => null ] ;
            $folder  = $typed ? new MediaFolder( $fields ) : (object) $fields ;
            $request = $this->request( 'GET' , '/medias/folders/101' )->withQueryParams( $query ) ;

            new ReflectionClass( MediaFoldersController::class )->getMethod( 'afterModelCall' )->invokeArgs( $this->folders( $granted ) , [ $request , &$init , &$folder ] ) ;

            return $folder ;
        } ;

        $this->assertSame( [ 'links' => 0 , 'medias' => 2 , 'others' => 1 , 'published' => 1 , 'shares' => 2 , 'used' => 1 ] , $read( self::MANAGER )->closing ?? null ) ;
        $this->assertEquals( $read( self::MANAGER )->closing ?? null , json_decode( (string) json_encode( $read( self::MANAGER , typed : true ) ) , true )[ 'closing' ] ?? null , 'a folder of its class' ) ;
        $this->assertObjectNotHasProperty( 'closing' , $read( self::MANAGER , [] ) , 'on request only' ) ;
        $this->assertObjectNotHasProperty( 'closing' , $read( [ 'catalogue.posters' ] ) , 'to who may close it only' ) ;
    }

    // ------------------------------------------------------------------ what a closed folder keeps

    public function testAnotherManagerOfTheCatalogueNoLongerFindsTheFolder() :void
    {
        $this->close( '101' ) ;
        $this->leave( '101' ) ;

        $this->assertSame( 404 , $this->ask( 'patch'  , '101' , [ 'name' => 'Mine' ] )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'patch'  , '101' , [ 'closed' => false ] )->getStatusCode() , 'nor opens it again' ) ;
        $this->assertSame( 404 , $this->ask( 'patch'  , '102' , [ 'name' => 'Mine' ] )->getStatusCode() , 'nor what it holds' ) ;
        $this->assertSame( 404 , $this->ask( 'delete' , '102' )->getStatusCode() ) ;

        $this->give( '100' , 'users/' . self::USER , [ 'role' => 'manage' ] ) ;
        $this->give( '102' , 'users/' . self::USER , [ 'role' => 'manage' ] ) ;

        $this->assertSame( 404 , $this->ask( 'patch' , '102' , [ 'name' => 'Mine' ] )->getStatusCode() , 'a share above, or below, opens nothing' ) ;
    }

    public function testAClosedFolderHeDoesNotEnterAnswersAsOneThatIsNotThere() :void
    {
        $this->close( '101' ) ;
        $this->leave( '101' ) ;

        $body  = static fn( string $parent ) :array => [ 'name' => 'New' , 'catalogue' => 'posters' , 'isPartOf' => $parent ] ;
        $close = $this->ask( 'post' , null , $body( '102' ) ) ;
        $none  = $this->ask( 'post' , null , $body( '999' ) ) ;

        $this->assertRefused( 422 , 'foreignFolder' , $close ) ;
        $this->assertSame( (string) $none->getBody() , (string) $close->getBody() ) ;

        $close = $this->ask( 'patch' , '103' , [ 'isPartOf' => '101' ] ) ;
        $none  = $this->ask( 'patch' , '103' , [ 'isPartOf' => '999' ] ) ;

        $this->assertRefused( 422 , 'foreignFolder' , $close ) ;
        $this->assertSame( (string) $none->getBody() , (string) $close->getBody() ) ;
    }

    public function testAMemberWhoOnlySeesChangesNothingWhateverHisCapability() :void
    {
        $this->close( '101' ) ;
        $this->leave( '101' ) ;
        $this->give( '101' , 'users/' . self::USER , [ 'role' => 'view' ] ) ;

        $this->assertSame( 403 , $this->ask( 'patch' , '102' , [ 'name' => 'Mine' ] )->getStatusCode() ) ;
        $this->assertSame( 403 , $this->ask( 'patch' , '101' , [ 'closed' => false ] )->getStatusCode() ) ;
        $this->assertSame( 403 , $this->ask( 'post'  , null  , [ 'name' => 'New' , 'catalogue' => 'posters' , 'isPartOf' => '101' ] )->getStatusCode() ) ;
        $this->assertSame( 403 , $this->ask( 'patch' , '103' , [ 'isPartOf' => '101' ] )->getStatusCode() ) ;
    }

    // ------------------------------------------------------------------ open again, move, remove

    public function testAFolderOpenedAgainGivesBackWhatItHolds() :void
    {
        $this->records->records[] = [ Schema::_KEY => '1' , MediaProp::ANCESTORS => [ '100' , '101' ] ] ;

        $this->close( '101' ) ;

        $this->assertSame( 403 , $this->ask( 'patch' , '101' , [ 'closed' => false ] , [ 'catalogue.posters' ] )->getStatusCode() , 'the share alone' ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , '101' , [ 'closed' => false ] )->getStatusCode() ) ;

        $this->assertFalse( $this->field( '101' , 'closed' ) ) ;
        $this->assertNull( $this->field( '101' , 'closedIn' ) ) ;
        $this->assertNull( $this->field( '102' , 'closedIn' ) ) ;
        $this->assertNull( $this->records->find( '1' )[ 'closedIn' ] ?? null ) ;
        $this->assertCount( 1 , $this->edges->edges , 'his share stays' ) ;
    }

    public function testAClosedFolderInAClosedFolderOpensIntoTheOneAbove() :void
    {
        $this->records->records[] = [ Schema::_KEY => '1' , MediaProp::ANCESTORS => [ '100' , '101' , '102' ] ] ;
        $this->records->records[] = [ Schema::_KEY => '2' , MediaProp::ANCESTORS => [ '100' , '101' ] ] ;

        $this->close( '102' ) ;
        $this->close( '100' ) ;

        $this->assertSame( [ '102' , '100' ] , array_column( $this->records->records , 'closedIn' ) ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , '102' , [ 'closed' => false ] )->getStatusCode() ) ;

        $this->assertSame( '100' , $this->field( '102' , 'closedIn' ) ) ;
        $this->assertSame( [ '100' , '100' ] , array_column( $this->records->records , 'closedIn' ) ) ;
    }

    public function testAFolderThatHoldsAClosedOneMovesWithIt() :void
    {
        $this->close( '102' ) ;
        $this->leave( '102' ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , '101' , [ 'isPartOf' => '103' ] )->getStatusCode() ) ;
        $this->assertSame( [ '103' , '101' ] , $this->field( '102' , 'ancestors' ) ) ;
        $this->assertSame( '102' , $this->field( '102' , 'closedIn' ) , 'still closed' ) ;
    }

    public function testAClosedFolderMovesWithBothRights() :void
    {
        $this->close( '101' ) ;

        $this->assertSame( 403 , $this->ask( 'patch' , '101' , [ 'isPartOf' => null ] , [ 'catalogue.posters' ] )->getStatusCode() , 'without a right on the folder it leaves' ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , '101' , [ 'isPartOf' => null ] )->getStatusCode() ) ;
        $this->assertSame( '101' , $this->field( '101' , 'closedIn' ) ) ;
        $this->assertSame( '101' , $this->field( '102' , 'closedIn' ) ) ;
        $this->assertSame( [ '101' ] , $this->field( '102' , 'ancestors' ) ) ;
    }

    public function testAFolderMovedIntoAClosedOneIsClosedWithIt() :void
    {
        $this->records->records[] = [ Schema::_KEY => '1' , MediaProp::ANCESTORS => [ '103' ] ] ;

        $this->close( '101' ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , '103' , [ 'isPartOf' => '101' ] )->getStatusCode() ) ;
        $this->assertSame( '101' , $this->field( '103' , 'closedIn' ) ) ;
        $this->assertSame( '101' , $this->records->find( '1' )[ 'closedIn' ] ?? null ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , '103' , [ 'isPartOf' => null ] )->getStatusCode() ) ;
        $this->assertNull( $this->field( '103' , 'closedIn' ) ) ;
        $this->assertNull( $this->records->find( '1' )[ 'closedIn' ] ?? null ) ;
    }

    public function testAClosedFolderWhoseTrashHoldsMediaStays() :void
    {
        $this->close( '102' ) ;

        $this->records->records[] = [ Schema::_KEY => '1' , Schema::IS_PART_OF => '102' , MediaProp::ANCESTORS => [ '100' , '101' , '102' ] , MediaProp::CLOSED_IN => '102' , MediaProp::TRASHED => '2027-01-02T10:00:00Z' ] ;

        $response = $this->ask( 'delete' , '102' ) ;

        $this->assertSame( 409 , $response->getStatusCode() ) ;
        $this->assertSame( 'trashed' , self::json( $response )[ 'reason' ] ?? null ) ;

        $this->records->records = [] ;

        $this->assertSame( 204 , $this->ask( 'delete' , '102' )->getStatusCode() ) ;
    }

    // ------------------------------------------------------------------ its shares

    public function testWhoManagesAClosedFolderSharesItWithUsersOnly() :void
    {
        $this->close( '101' ) ;

        $zoe = [ 'recipientType' => 'user' , 'recipient' => self::OTHER_USER , 'role' => 'contribute' ] ;

        $this->assertSame( 201 , $this->askShares( 'post' , 'folder' , '101' , $zoe )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->askShares( 'post' , 'folder' , '101' , [ 'recipientType' => 'role' , 'recipient' => 'sellers' , 'role' => 'view' ] )->getStatusCode() ) ;

        $apart = $this->askShares( 'post' , 'folder' , '102' , $zoe ) ;

        $this->assertSame( 409 , $apart->getStatusCode() , 'what it holds is not shared apart' ) ;
        $this->assertSame( 'closed' , self::json( $apart )[ 'reason' ] ?? null ) ;

        $this->leave( '101' ) ;

        $this->assertSame( 404 , $this->askShares( 'list' , 'folder' , '101' )->getStatusCode() , 'another manager of the catalogue' ) ;

        $this->give( '101' , 'users/' . self::USER , [ 'role' => 'contribute' , 'canShare' => true ] ) ;

        $this->assertSame( 403 , $this->askShares( 'post' , 'folder' , '101' , $zoe )->getStatusCode() , 'canShare is not to manage it' ) ;
    }

    public function testWhoManagesAClosedFolderChangesTheSharesOfTheOthers() :void
    {
        $this->close( '101' ) ;

        $his = $this->give( '101' , 'users/' . self::OTHER_USER , [ 'role' => 'contribute' ] ) ;

        $this->assertSame( 200 , $this->askShares( 'patch'  , null , $his , [ 'role' => 'view' ] , [] )->getStatusCode() , 'made by another, without the capability' ) ;
        $this->assertSame( 204 , $this->askShares( 'delete' , null , $his , null , [] )->getStatusCode() ) ;
    }

    public function testWhoManagesAClosedFolderSeesAndRemovesTheSharesItPauses() :void
    {
        $below = $this->give( '102' , 'users/' . self::OTHER_USER , [ 'role' => 'manage' ] ) ;

        $this->close( '101' ) ;

        $listed = self::json( $this->askShares( 'list' , 'folder' , '102' ) )[ 'result' ] ?? null ;

        $this->assertIsArray( $listed ) ;
        $this->assertSame( [ 'paused' ] , array_column( $listed , 'status' ) ) ;
        $this->assertSame( 204 , $this->askShares( 'delete' , null , $below , null , [] )->getStatusCode() ) ;

        $below = $this->give( '102' , 'users/' . self::OTHER_USER , [ 'role' => 'view' ] ) ;

        $this->leave( '101' ) ;
        $this->give( '101' , 'users/' . self::USER , [ 'role' => 'contribute' , 'canShare' => true ] ) ;

        $this->assertSame( 403 , $this->askShares( 'list'   , 'folder' , '102'  )->getStatusCode() , 'who only sends into it' ) ;
        $this->assertSame( 403 , $this->askShares( 'delete' , null     , $below )->getStatusCode() ) ;
    }

    public function testTheLastOneWhoManagesAClosedFolderIsNotRemoved() :void
    {
        $this->close( '101' ) ;

        $last = (string) array_key_first( $this->edges->edges ) ;

        foreach ( [ [ 'delete' , null ] , [ 'patch' , [ 'role' => 'view' ] ] , [ 'patch' , [ 'expires' => gmdate( 'Y-m-d' , time() + 30 * 86400 ) ] ] ] as [ $method , $body ] )
        {
            $response = $this->askShares( $method , null , $last , $body ) ;

            $this->assertSame( 409 , $response->getStatusCode() ) ;
            $this->assertSame( 'lastManager' , self::json( $response )[ 'reason' ] ?? null ) ;
        }

        $this->give( '101' , 'users/' . self::OTHER_USER , [ 'role' => 'manage' ] ) ;

        $this->assertSame( 204 , $this->askShares( 'delete' , null , $last )->getStatusCode() ) ;
    }

    // ------------------------------------------------------------------ the share links

    /**
     * Lets the links out of the posters — of its closed folders too, unless told otherwise.
     *
     * @param list<string> $external
     */
    private function letOut( array $external = [ 'link' , 'code' , 'closed' ] , bool $notifyManagers = false ) :MediaShareLinks
    {
        $this->lets = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , security : new MediaSecurity( $external , notifyManagers : $notifyManagers ) ) ] ) ;

        return $this->links = new MediaShareLinks
        (
            new MediaShareLinksModel() ,
            $this->shares ,
            $this->lets ,
            new MediaShareLinkSigner( 'a-secret-of-thirty-two-characters' , 'https://app.example.org/l/{token}' )
        ) ;
    }

    /**
     * Returns a folder, as the shares read it.
     */
    private function folderEnd( string $key ) :object
    {
        return $this->shares->object( 'folder' , $key ) ?? (object) [] ;
    }

    public function testWhoClosesIsToldTheLinksItWouldPause() :void
    {
        $links = $this->letOut() ;
        $read  = function() :mixed
        {
            $init    = [] ;
            $folder  = (object) [ Schema::_KEY => '101' , MediaProp::CATALOGUE => 'posters' , MediaProp::ANCESTORS => [ '100' ] , MediaProp::CLOSED_IN => null ] ;
            $request = $this->request( 'GET' , '/medias/folders/101' )->withQueryParams( [ 'closing' => 'true' ] ) ;

            new ReflectionClass( MediaFoldersController::class )->getMethod( 'afterModelCall' )->invokeArgs( $this->folders( self::MANAGER ) , [ $request , &$init , &$folder ] ) ;

            return ( (array) ( $folder->closing ?? [] ) )[ 'links' ] ?? null ;
        } ;

        $this->assertSame( 0 , $read() ) ;

        $links->create( 'folder' , $this->folderEnd( '101' ) , [] , self::USER ) ;
        $links->create( 'folder' , $this->folderEnd( '102' ) , [ 'email' => 'jane.doe@example.org' ] , self::USER ) ;
        $links->create( 'folder' , $this->folderEnd( '103' ) , [] , self::USER ) ;

        $this->assertSame( 2 , $read() , 'the folder and those it holds, not the one beside' ) ;
    }

    public function testAClosedFolderIsOpenedByAPersonalLinkToItselfOnly() :void
    {
        $this->letOut() ;

        $can = fn( string $key ) :array => array_intersect_key
        (
            (array) ( ( (array) ( self::json( $this->ask( 'patch' , $key , [ 'closed' => true ] ) )[ 'result' ] ?? [] ) )[ 'can' ] ?? [] ) ,
            [ 'shareCode' => true , 'shareLink' => true ]
        ) ;

        $this->assertSame( [ 'shareCode' => true , 'shareLink' => false ] , $can( '101' ) ) ;

        $held  = (array) ( self::json( $this->ask( 'patch' , '102' , [ 'name' => '2027' ] ) )[ 'result' ] ?? [] ) ;
        $media = (object) [ Schema::_KEY => '1' , MediaProp::CATALOGUE => 'posters' , MediaProp::ANCESTORS => [ '100' , '101' ] , MediaProp::CLOSED_IN => '101' , MediaProp::NATURE => 'hosted' ] ;

        new ReflectionClass( MediaFoldersController::class )->getMethod( 'addCan' )->invoke( $this->folders( self::MANAGER ) , $this->request( 'GET' , '/medias/1' ) , $media , 'media' ) ;

        foreach ( [ 'a folder it holds' => (array) ( $held[ 'can' ] ?? [] ) , 'a file it holds' => (array) ( $media->can ?? [] ) ] as $what => $rights )
        {
            $this->assertSame( [ false , false , false ] , [ $rights[ 'share' ] ?? null , $rights[ 'shareCode' ] ?? null , $rights[ 'shareLink' ] ?? null ] , $what ) ;
        }

        $this->letOut( [ 'link' , 'code' ] ) ;

        $this->assertSame( [ 'shareCode' => false , 'shareLink' => false ] , $can( '103' ) , 'its catalogue lets no closed folder out' ) ;
    }

    public function testWhoMayMakeALinkIsToldWhetherTheOtherManagersWouldBe() :void
    {
        $read = fn( string $key , array $body ) :array => (array) ( self::json( $this->ask( 'patch' , $key , $body ) )[ 'result' ] ?? [] ) ;

        $this->letOut() ;

        $this->assertArrayNotHasKey( 'notifiesManagers' , $read( '101' , [ 'name' => 'Deals' ] ) , 'not closed' ) ;
        $this->assertFalse( $read( '101' , [ 'closed' => true ] )[ 'notifiesManagers' ] ?? null ) ;

        $this->letOut( notifyManagers : true ) ;

        $this->assertTrue( $read( '101' , [ 'name' => 'Contracts' ] )[ 'notifiesManagers' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'notifiesManagers' , $read( '102' , [ 'name' => '2027' ] ) , 'what it holds takes no link' ) ;

        $this->letOut( [ 'code' ] , true ) ;

        $this->assertArrayNotHasKey( 'notifiesManagers' , $read( '101' , [ 'name' => 'Deals' ] ) , 'its catalogue lets no closed folder out' ) ;
    }

    public function testWhoMayMakeALinkIsToldTheRulesOfTheLinks() :void
    {
        $read  = fn( string $key ) :array => (array) ( self::json( $this->ask( 'get' , $key ) )[ 'result' ] ?? [] ) ;
        $rules = fn( string $key ) :mixed => $read( $key )[ 'linkRules' ] ?? null ;
        $media = fn() :object => (object) [ Schema::_KEY => '1' , MediaProp::CATALOGUE => 'posters' , MediaProp::ANCESTORS => [ '100' ] , MediaProp::NATURE => 'hosted' ] ;
        $serve = function( object $media ) :object
        {
            new ReflectionClass( MediaFoldersController::class )->getMethod( 'addCan' )->invoke( $this->folders( self::MANAGER ) , $this->request( 'GET' , '/medias/1' ) , $media , 'media' ) ;

            return $media ;
        } ;

        $this->assertArrayNotHasKey( 'linkRules' , $read( '100' ) , 'its catalogue lets no link out' ) ;

        $this->letOut( [ 'link' ] ) ;

        $this->assertSame( [ 'passwordRequired' => false , 'canDownload' => true ] , $rules( '100' ) ) ;

        $this->lets = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , security : new MediaSecurity( [ 'link' , 'code' , 'closed' ] , passwordRequired : true , canDownload : false ) ) ] ) ;

        $this->assertSame( [ 'passwordRequired' => true , 'canDownload' => false ] , $rules( '100' ) ) ;
        $this->assertSame( [ 'passwordRequired' => true , 'canDownload' => false ] , $serve( $media() )->linkRules ?? null , 'a file' ) ;

        $this->close( '101' ) ;

        $this->assertSame( [ 'passwordRequired' => true , 'canDownload' => false ] , $rules( '101' ) , 'a closed folder takes a personal link' ) ;
        $this->assertObjectNotHasProperty( 'linkRules' , $serve( (object) [ ...(array) $media() , MediaProp::NATURE => 'embedded' ] ) , 'a file the library does not hold' ) ;

        $this->lets = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , security : new MediaSecurity( [ 'code' ] , canDownload : false ) ) ] ) ;

        $this->assertSame( [ 'passwordRequired' => false , 'canDownload' => false ] , $rules( '100' ) , 'its catalogue lets the personal links out only' ) ;
        $this->assertSame( [ 'passwordRequired' => false , 'canDownload' => false ] , $serve( $media() )->linkRules ?? null , 'a file, by a personal link' ) ;
        $this->assertArrayNotHasKey( 'linkRules' , $read( '101' ) , 'its catalogue lets no closed folder out' ) ;
    }

    // ------------------------------------------------------------------ the journal of the shares

    public function testWhoManagesAFolderIsToldHeReadsTheJournalOfItsLinks() :void
    {
        $events = fn( string $key , bool $reader = false ) :mixed => ( (array) ( ( (array) ( self::json( $this->ask( 'get' , $key , granted : $reader ? [ 'catalogue.posters' ] : self::MANAGER ) )[ 'result' ] ?? [] ) )[ 'can' ] ?? [] ) )[ 'events' ] ?? null ;

        $this->assertTrue( $events( '100' ) , 'who manages the catalogue' ) ;
        $this->assertFalse( $events( '100' , true ) , 'who reads it only' ) ;

        $this->give( '101' , 'users/' . self::USER , [ 'role' => 'view' , 'canShare' => true ] ) ;
        $this->give( '103' , 'users/' . self::USER , [ 'role' => 'manage' ] ) ;

        $this->assertFalse( $events( '101' , true ) , 'who reads it, and shares it again' ) ;
        $this->assertTrue( $events( '103' , true ) , 'who manages it by a share' ) ;
    }

    public function testWhoManagesAClosedFolderIsToldHeReadsTheJournalOfItsLinks() :void
    {
        $events = fn( string $key ) :mixed => ( (array) ( ( (array) ( self::json( $this->ask( 'get' , $key ) )[ 'result' ] ?? [] ) )[ 'can' ] ?? [] ) )[ 'events' ] ?? null ;

        $this->close( '101' ) ;

        $this->assertTrue( $events( '101' ) , 'who closed it manages it' ) ;
        $this->assertTrue( $events( '102' ) , 'and what it holds' ) ;

        $this->leave( '101' ) ;
        $this->give( '101' , 'users/' . self::USER , [ 'role' => 'contribute' ] ) ;

        $this->assertFalse( $events( '101' ) , 'who adds to it, whatever his capability' ) ;
    }

    public function testClosingAFolderAgainPausesTheLinksResumed() :void
    {
        $links = $this->letOut() ;
        $link  = $links->create( 'folder' , $this->folderEnd( '101' ) , [ 'email' => 'jane.doe@example.org' ] , self::USER ) ;
        $state = static fn() :mixed => $links->present( $links->of( 'folder' , '101' ) , self::USER )[ 0 ][ 'status' ] ?? null ;

        $this->close( '101' ) ;

        $this->assertSame( 'paused' , $state() ) ;

        $links->resume( $links->of( 'folder' , '101' )[ 0 ] ?? $link , self::USER ) ;

        $this->assertSame( 'active' , $state() ) ;

        $listed = (array) ( self::json( $this->askClosed( 'list' ) )[ 'result' ] ?? null ) ;

        $this->assertSame( [ 1 ] , array_column( $listed , 'links' ) , 'who administers them sees how many open' ) ;

        $this->assertSame( 200 , $this->ask( 'patch' , '101' , [ 'closed' => false ] )->getStatusCode() ) ;

        usleep( 2000 ) ;

        $this->close( '101' ) ;

        $this->assertSame( 'paused' , $state() ) ;
    }

    // ------------------------------------------------------------------ administered without being read

    public function testTheClosedFoldersAreListedWithoutTheNameOfAFile() :void
    {
        $this->close( '101' ) ;
        $this->close( '103' ) ;
        $this->leave( '101' ) ;

        $this->records->records =
        [
            [ Schema::_KEY => '1' , Schema::NAME => 'secret.pdf' , Schema::CONTENT_SIZE => 100 , MediaProp::CLOSED_IN => '101' ] ,
            [ Schema::_KEY => '2' , Schema::NAME => 'thrown.pdf' , Schema::CONTENT_SIZE => 50  , MediaProp::CLOSED_IN => '101' , MediaProp::TRASHED => '2027-01-12T09:30:00.000Z' ] ,
        ] ;

        $response = $this->askClosed( 'list' ) ;
        $folders  = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertIsArray( $folders ) ;
        $this->assertSame( [ '101' , '103' ] , array_column( $folders , '_key' ) , 'those nobody manages first' ) ;
        $this->assertSame( [ 0 , 1 ] , array_column( $folders , 'managers' ) ) ;

        $this->assertIsArray( $folders[ 0 ] ) ;
        $this->assertSame( [ 'Contracts' , 'posters' , 1 , 1 , 100 , 1 ] , array_map( static fn( string $name ) :mixed => $folders[ 0 ][ $name ] , [ 'name' , 'catalogue' , 'medias' , 'folders' , 'bytes' , 'trash' ] ) ) ;
        $this->assertSame( [ [ 'events' => true ] , [ 'events' => true ] ] , array_column( $folders , 'can' ) , 'he reads the journal of each' ) ;
        $this->assertIsArray( $folders[ 0 ][ 'inCatalogue' ] ) ;
        $this->assertSame( 'posters' , $folders[ 0 ][ 'inCatalogue' ][ '_key' ] ) ;
        $this->assertStringNotContainsString( '.pdf' , (string) $response->getBody() ) ;

        $this->assertSame( [ 'events' => true ] , ( (array) ( self::json( $this->askClosed( 'get' , '101' ) )[ 'result' ] ?? [] ) )[ 'can' ] ?? null ) ;
        $this->assertSame( 404 , $this->askClosed( 'get' , '102' )->getStatusCode() , 'lies in a closed folder, is not one' ) ;
        $this->assertSame( 404 , $this->askClosed( 'get' , '100' )->getStatusCode() , 'open' ) ;
    }

    public function testOnlyAUserWithTheCapabilityAdministersThem() :void
    {
        $this->close( '101' ) ;

        foreach ( [ 'list' , 'get' , 'empty' ] as $method )
        {
            $this->assertSame( 403 , $this->askClosed( $method , '101' , [ 'name' => 'Contracts' ] , self::MANAGER )->getStatusCode() , $method . ', a manager of the catalogue' ) ;
            $this->assertSame( 403 , $this->askClosed( $method , '101' , [ 'name' => 'Contracts' ] , m2m : true )->getStatusCode() , $method . ', a service' ) ;
        }
    }

    public function testAFolderNobodyManagesReceivesSomeoneButNeverWhoAdministersIt() :void
    {
        $this->close( '101' ) ;
        $this->leave( '101' ) ;

        $share = static fn( string $user , string $role = 'manage' ) :array => [ 'recipientType' => 'user' , 'recipient' => $user , 'role' => $role ] ;

        $self = $this->askShares( 'post' , 'folder' , '101' , $share( self::USER ) , self::ADMIN ) ;

        $this->assertSame( 403 , $self->getStatusCode() ) ;
        $this->assertSame( 'self' , self::json( $self )[ 'reason' ] ?? null ) ;
        $this->assertSame( [] , $this->edges->edges ) ;

        $this->assertSame( 201 , $this->askShares( 'post' , 'folder' , '101' , $share( self::OTHER_USER ) , self::ADMIN )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->askShares( 'list' , 'folder' , '101' , null , self::ADMIN )->getStatusCode() ) ;
        $this->assertSame( [] , $this->mails , 'nobody managed it before' ) ;

        $this->assertSame( 404 , $this->askShares( 'list' , 'folder' , '102' , null , self::ADMIN )->getStatusCode() , 'what it holds stays out of his sight' ) ;
        $this->assertSame( 404 , $this->askShares( 'list' , 'folder' , '100' , null , self::ADMIN )->getStatusCode() , 'an open folder' ) ;
        $this->assertSame( 404 , $this->askShares( 'list' , 'folder' , '101' , null , self::MANAGER )->getStatusCode() , 'a manager of the catalogue' ) ;
        $this->assertSame( 404 , $this->ask( 'patch' , '101' , [ 'closed' => false ] , self::ADMIN )->getStatusCode() , 'he does not open it' ) ;
    }

    public function testAMemberWhoAdministersTheFoldersDoesNotRaiseHimself() :void
    {
        $this->close( '101' ) ;
        $this->leave( '101' ) ;
        $this->give( '101' , 'users/' . self::OTHER_USER , [ 'role' => 'manage' ] ) ;

        $his = $this->give( '101' , 'users/' . self::USER , [ 'role' => 'view' ] ) ;

        $response = $this->askShares( 'patch' , null , $his , [ 'role' => 'manage' ] , self::ADMIN ) ;

        $this->assertSame( 403 , $response->getStatusCode() ) ;
        $this->assertSame( 'self' , self::json( $response )[ 'reason' ] ?? null ) ;
        $this->assertSame( 'view' , $this->edges->edges[ $his ][ 'role' ] ?? null ) ;
        $this->assertSame( [] , $this->mails ) ;
    }

    public function testThoseWhoManageTheFolderAreToldOfEachChange() :void
    {
        $this->close( '101' ) ;
        $this->leave( '101' ) ;

        $zoe  = $this->give( '101' , 'users/' . self::OTHER_USER , [ 'role' => 'manage' ] ) ;
        $gone = $this->give( '101' , 'users/9999' , [ 'role' => 'view' ] ) ;

        $this->assertSame( 200 , $this->askShares( 'patch'  , null , $gone , [ 'role' => 'contribute' , 'allFiles' => true , 'canShare' => true ] , self::ADMIN )->getStatusCode() ) ;
        $this->assertSame( 204 , $this->askShares( 'delete' , null , $gone , null , self::ADMIN )->getStatusCode() ) ;
        $this->assertSame( 409 , $this->askShares( 'delete' , null , $zoe  , null , self::ADMIN )->getStatusCode() , 'the last who manages it' ) ;

        $this->assertCount( 2 , $this->mails ) ;
        $this->assertSame( [ 'zoe@example.org' , 'zoe@example.org' ] , array_column( $this->mails , 0 ) ) ;
        $this->assertStringContainsString( 'Contracts : Lea Dubois a changé' , $this->mails[ 0 ][ 1 ] ) ;
        $this->assertStringContainsString( 'même ceux des autres. Elle peut aussi partager ce dossier.' , $this->mails[ 0 ][ 1 ] , 'with the options of the share' ) ;
        $this->assertStringContainsString( 'Lea Dubois a retiré' , $this->mails[ 1 ][ 1 ] ) ;
    }

    public function testAMemberWhoManagesTheFolderTellsNobody() :void
    {
        $this->close( '101' ) ;
        $this->give( '101' , 'users/' . self::OTHER_USER , [ 'role' => 'manage' ] ) ;

        $gone = $this->give( '101' , 'users/9999' , [ 'role' => 'view' ] ) ;

        $this->assertSame( 204 , $this->askShares( 'delete' , null , $gone , null , [ ...self::MANAGER , ...self::ADMIN ] )->getStatusCode() ) ;
        $this->assertSame( [] , $this->mails ) ;
    }

    public function testAClosedFolderIsEmptiedByItsNameOnly() :void
    {
        $this->close( '102' ) ;
        $this->close( '101' ) ;
        $this->leave( '101' ) ;
        $this->give( '101' , 'users/' . self::OTHER_USER , [ 'role' => 'manage' ] ) ;

        $this->records->records =
        [
            [ Schema::_KEY => '1' , Schema::CONTENT_SIZE => 100 , MediaProp::CLOSED_IN => '101' ] ,
            [ Schema::_KEY => '2' , Schema::CONTENT_SIZE => 50  , MediaProp::CLOSED_IN => '102' ] ,
        ] ;

        foreach ( [ null , [] , [ 'name' => 'contracts' ] , [ 'name' => 'Contracts' , 'force' => true ] ] as $body )
        {
            $response = $this->askClosed( 'empty' , '101' , $body ) ;

            $this->assertSame( 422 , $response->getStatusCode() ) ;
            $this->assertSame( 'confirm' , self::json( $response )[ 'reason' ] ?? null ) ;
        }

        $this->assertNull( $this->records->find( '1' )[ MediaProp::TRASHED ] ?? null ) ;
        $this->assertSame( 404 , $this->askClosed( 'empty' , '100' , [ 'name' => 'Clients' ] )->getStatusCode() , 'an open folder' ) ;

        $response = $this->askClosed( 'empty' , '101' , [ 'name' => 'Contracts' ] ) ;
        $result   = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertSame( [ 1 , 0 , 1 ] , [ $result[ 'emptied' ] ?? null , $result[ 'medias' ] ?? null , $result[ 'trash' ] ?? null ] ) ;

        $swept = $this->records->find( '1' ) ?? [] ;

        $this->assertIsString( $swept[ MediaProp::TRASHED ] ?? null ) ;
        $this->assertSame( self::USER , $swept[ MediaProp::TRASHED_BY ] ?? null ) ;
        $this->assertArrayHasKey( MediaProp::PURGE_DATE , $swept ) ;
        $this->assertNull( $this->records->find( '2' )[ MediaProp::TRASHED ] ?? null , 'the closed folder under it' ) ;
        $this->assertTrue( $this->field( '101' , 'closed' ) , 'the folder stays' ) ;

        $this->assertCount( 1 , $this->mails ) ;
        $this->assertStringContainsString( ' : 1 fichier est à la corbeille.' , $this->mails[ 0 ][ 1 ] ) ;

        $this->assertSame( 200 , $this->askClosed( 'empty' , '101' , [ 'name' => 'Contracts' ] )->getStatusCode() ) ;
        $this->assertCount( 1 , $this->mails , 'nothing left : nothing to tell' ) ;
    }

    /**
     * Nothing is published in it : sending there asks for no right to publish.
     */
    public function testAClosedFolderTakesFilesWhateverItsCataloguePublishesAtOnce() :void
    {
        $this->lets = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , public : true , maxPixels : 1000000 , autoPublish : true ) ] ) ;

        $can = fn( bool $closed ) :mixed => self::json( $this->ask( 'patch' , '101' , [ 'closed' => $closed ] ) )[ 'result' ][ 'can' ][ 'upload' ] ?? null ;

        $this->assertTrue ( $can( true  ) ) ;
        $this->assertFalse( $can( false ) , 'opened again, its files would be published' ) ;
    }

    /**
     * The links between the media and the shops, whose property `photos` may need its media.
     */
    private function attacher() :MediaAttacher
    {
        $this->properties ??= new MediaProperties
        (
            new MediaPropertiesModel() ,
            new MediaResources( [ new MediaResource( 'shops' , 'places' , 'models:shops' , '/shops' ) ] ) ,
            new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'application/pdf' ] , 1024 ) ] )
        ) ;

        if ( $this->properties->find( 'shops.photos' ) === null )
        {
            $this->properties->create( [ 'resource' => 'shops' , 'name' => 'photos' , 'catalogues' => [ 'posters' ] , 'max' => 6 ] ) ;
        }

        return new MediaAttacher( $this->uses ??= new MediaLinksModel() , $this->createStub( GetModel::class ) , $this->properties , 'medias' ) ;
    }

    /**
     * Links a media to the photos of a shop.
     */
    private function link( string $media , string $shop ) :void
    {
        $this->attacher() ;

        $key = 'e-' . $media . '-' . $shop ;

        $this->uses->edges[ $key ] = [ Schema::_KEY => $key , Schema::_FROM => 'places/' . $shop , Schema::_TO => 'medias/' . $media , Schema::ADDITIONAL_TYPE => 'shops' , 'property' => 'photos' ] ;
    }

    public function testAClosedFolderThatHoldsAMediaAPropertyNeedsIsNotEmptied() :void
    {
        $this->close( '101' ) ;

        $this->records->records =
        [
            [ Schema::_KEY => '1' , MediaProp::CATALOGUE => 'posters' , MediaProp::ANCESTORS => [ '100' , '101' ] , MediaProp::CLOSED_IN => '101' ] ,
            [ Schema::_KEY => '2' , MediaProp::CATALOGUE => 'posters' , MediaProp::ANCESTORS => [ '100' , '101' ] , MediaProp::CLOSED_IN => '101' ] ,
        ] ;

        $this->link( '2' , '12' ) ;
        $this->properties?->change( 'shops.photos' , [ 'required' => true ] ) ;

        $response = $this->askClosed( 'empty' , '101' , [ 'name' => 'Contracts' ] ) ;
        $body     = self::json( $response ) ;

        $this->assertSame( [ 409 , 'requiredProperty' , 1 ] , [ $response->getStatusCode() , $body[ 'reason' ] ?? null , $body[ 'count' ] ?? null ] ) ;
        $this->assertSame( [] , array_filter( array_column( $this->records->records , MediaProp::TRASHED ) ) , 'none goes' ) ;

        $this->properties?->change( 'shops.photos' , [ 'required' => false ] ) ;

        $this->assertSame( 200 , $this->askClosed( 'empty' , '101' , [ 'name' => 'Contracts' ] )->getStatusCode() , 'the name copied confirms the others' ) ;
        $this->assertCount( 2 , array_filter( array_column( $this->records->records , MediaProp::TRASHED ) ) ) ;
    }
}
