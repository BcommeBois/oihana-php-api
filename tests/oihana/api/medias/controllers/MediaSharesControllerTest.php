<?php

namespace tests\oihana\api\medias\controllers ;

use ReflectionClass ;
use RuntimeException ;

use oihana\api\init\AfterResponse ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\mail\EmailTemplateRenderer ;
use oihana\api\mail\MailerService ;
use oihana\api\medias\controllers\MediaSharesController ;
use oihana\api\medias\MediaShareNotifier ;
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

use Symfony\Component\Mailer\Envelope ;
use Symfony\Component\Mailer\MailerInterface ;
use Symfony\Component\Mime\RawMessage ;

use Twig\Environment ;
use Twig\Loader\ArrayLoader ;

use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;
use tests\oihana\api\medias\controllers\traits\MediaRefusalAssertionTrait ;
use tests\oihana\api\medias\MediaShareEndsModel ;
use tests\oihana\api\medias\MediaSharesModel ;

/**
 * Tests of {@see MediaSharesController} : read, make, change and remove the shares of a folder or a media — by a
 * manager of the catalogue, or by the owner of a media.
 *
 * The caller is the user {@see self::USER}. In `posters`, the folder « Decks » (200), the media `deck.jpg` (100042,
 * owned by the caller) and `pine.jpg` (100044, owned by another). In `invoices`, the folder « Paid » (201). Paul (4711,
 * with an address) receives the shares ; a mail tells him when the notifier is set ({@see self::notifier()}).
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaSharesController::class )]
final class MediaSharesControllerTest extends TestCase
{
    use MediaAccountsStubTrait ,
        MediaRefusalAssertionTrait ;

    /**
     * The capabilities of a manager of the posters.
     */
    private const array MANAGER = [ 'catalogue.posters' , 'manage.posters' ] ;

    /**
     * The capabilities of a reader of the posters.
     */
    private const array READER = [ 'catalogue.posters' ] ;

    /**
     * The tasks left for after the response ; none by default.
     */
    private ?AfterResponse $afterResponse = null ;

    private MediaSharesModel $edges ;

    /**
     * The notifier of the controller ; none by default.
     */
    private ?MediaShareNotifier $notifier = null ;

    /**
     * The number of mails sent.
     */
    private int $sent = 0 ;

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
                    '4711'     => [ 'givenName' => 'Paul' , 'familyName' => 'Martin' , 'status' => 'active' , 'email' => 'paul@example.org' ] ,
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

        $reflection->getProperty( 'afterResponse'      )->setValue( $controller , $this->afterResponse ) ;
        $reflection->getProperty( 'baseUrl'            )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , $catalogues ) ;
        $reflection->getProperty( 'model'              )->setValue( $controller , $this->createStub( DocumentsModel::class ) ) ;
        $reflection->getProperty( 'notifier'           )->setValue( $controller , $this->notifier ) ;
        $reflection->getProperty( 'readShares'         )->setValue( $controller , $this->shares ) ;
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
     * Sets the notifier of the controller : its mailer counts the mails sent, or fails.
     */
    private function notifier( bool $failing = false ) :void
    {
        $sent   = &$this->sent ;
        $mailer = new class( $sent , $failing ) implements MailerInterface
        {
            public function __construct( private int &$sent , private readonly bool $failing )
            {
            }

            public function send( RawMessage $message , ?Envelope $envelope = null ) :void
            {
                if ( $this->failing )
                {
                    throw new RuntimeException( 'SMTP is down.' ) ;
                }

                $this->sent++ ;
            }
        } ;

        $renderer = new EmailTemplateRenderer( new Environment( new ArrayLoader( [ 'media-share.html' => '{{ sharerName }} {{ message }}' ] ) ) ) ;

        $this->notifier = new MediaShareNotifier
        (
            mailer  : new MailerService( $mailer , $renderer , 'noreply@example.org' ) ,
            shares  : $this->shares ,
            openUrl : 'https://app.example.org/medias/shared/{share}'
        ) ;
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
        $this->assertSame( [ 'additionalType' => 'folder' , '_key' => '200' , 'name' => 'Decks' , 'color' => null ] , $result[ 'object' ] ) ;
        $this->assertSame( [ 'additionalType' => 'user' , '_key' => '4711' , 'givenName' => 'Paul' , 'familyName' => 'Martin' ] , $result[ 'recipient' ] ) ;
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

    public function testEveryShareSaysWhetherTheCallerReadsItsJournal() :void
    {
        $paul    = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' ] ) ;
        $sellers = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'role' , 'recipient' => 'sellers' , 'role' => 'view' ] ) ;

        $this->receive( [ 'role' => 'view' ] ) ;

        $this->assertSame( [ 'events' => true  ] , self::json( $paul    )[ 'result' ][ 'can' ] ?? null , 'the share made' ) ;
        $this->assertSame( [ 'events' => false ] , self::json( $sellers )[ 'result' ][ 'can' ] ?? null , 'a share to a role has no journal' ) ;

        $key  = self::json( $paul )[ 'result' ][ '_key' ] ?? null ;
        $list = self::json( $this->ask( 'list' , self::MANAGER , 'folder' , '200' ) )[ 'result' ] ?? [] ;

        $this->assertIsString( $key ) ;
        $this->assertIsArray( $list ) ;
        $events = array_column( array_map( static fn( array $share ) :array => [ $share[ '_key' ] , $share[ 'can' ][ 'events' ] ?? null ] , $list ) , 1 , 0 ) ;

        $this->assertTrue ( $events[ $key   ] ?? null , 'the share made' ) ;
        $this->assertFalse( $events[ '8001' ] ?? null , 'not the journal of a share made to the caller' ) ;
        $this->assertSame( [ 'events' => true ] , self::json( $this->ask( 'patch' , self::MANAGER , null , $key , [ 'role' => 'contribute' ] ) )[ 'result' ][ 'can' ] ?? null , 'the share changed' ) ;
    }

    public function testThroughAShareOneReadsTheJournalOfEveryShareOfTheFolder() :void
    {
        $this->receive( [ 'role' => 'manage' ] ) ;

        $this->edges->edges[ '8002' ] = [ '_key' => '8002' , '_from' => 'medias_folders/200' , '_to' => 'users/4712' , 'catalogue' => 'posters' , 'author' => (object) [ '_key' => '4711' ] , 'role' => 'view' ] ;

        $list = self::json( $this->ask( 'list' , [] , 'folder' , '200' ) )[ 'result' ] ?? [] ;

        $this->assertIsArray( $list ) ;
        $this->assertSame
        (
            [ '8001' => false , '8002' => true ] ,
            array_column( array_map( static fn( array $share ) :array => [ $share[ '_key' ] , $share[ 'can' ][ 'events' ] ?? null ] , $list ) , 1 , 0 ) ,
            'a share he did not make, not his own'
        ) ;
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

    public function testAShareMadeTellsItsUserByMail() :void
    {
        $this->notifier() ;

        $response = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' , 'notify' => true , 'message' => 'The photos of the site' ] ) ;
        $result   = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertSame( '2027-01-12T08:00:00Z' , $result[ 'notified' ] ) ;
        $this->assertSame( 'sent' , $result[ 'mailStatus' ] ) ;
        $this->assertSame( 1 , $this->sent ) ;
        $this->assertArrayNotHasKey( 'message' , $this->edges->edges[ $result[ '_key' ] ] , 'the words are not kept' ) ;
        $this->assertArrayNotHasKey( 'notify' , $this->edges->edges[ $result[ '_key' ] ] ) ;
    }

    public function testAShareMadeWithoutNotifyTellsNobody() :void
    {
        $this->notifier() ;

        $key = $this->share( 'folder' , '200' ) ;

        $this->assertSame( 0 , $this->sent ) ;
        $this->assertNull( $this->shares->present( [ $this->shares->get( $key ) ] )[ 0 ][ 'notified' ] ?? null ) ;
    }

    public function testAMailThatDoesNotLeaveKeepsTheShare() :void
    {
        $this->notifier( failing : true ) ;

        $response = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' , 'notify' => true ] ) ;

        $result = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertArrayHasKey( 'notified' , $result ) ;
        $this->assertNull( $result[ 'notified' ] , 'served, and empty' ) ;
        $this->assertSame( 'failed' , $result[ 'mailStatus' ] ) ;
        $this->assertCount( 1 , $this->edges->edges ) ;
    }

    public function testTheMailOfANewShareLeavesAfterTheResponse() :void
    {
        $this->notifier() ;

        $released            = false ;
        $this->afterResponse = new AfterResponse( release : function() use ( &$released ) :void { $released = true ; } ) ;

        $response = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' , 'notify' => true ] ) ;
        $result   = self::json( $response )[ 'result' ] ?? null ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertIsArray( $result ) ;
        $this->assertSame( 'pending' , $result[ 'mailStatus' ] ) ;
        $this->assertNull( $result[ 'notified' ] ) ;
        $this->assertSame( 0 , $this->sent , 'the response does not wait for the mail' ) ;

        $this->afterResponse->run() ;

        $edge = $this->edges->edges[ $result[ '_key' ] ] ;

        $this->assertTrue( $released ) ;
        $this->assertSame( 1 , $this->sent ) ;
        $this->assertSame( 'sent' , $edge[ 'mailStatus' ] ) ;
        $this->assertSame( '2027-01-12T08:00:00Z' , $edge[ 'notified' ] ) ;
    }

    public function testAMailThatDoesNotLeaveAfterTheResponseIsToldByTheShare() :void
    {
        $this->notifier( failing : true ) ;

        $this->afterResponse = new AfterResponse( release : static function() :void {} ) ;

        $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' , 'notify' => true ] ) ;

        $this->afterResponse->run() ;

        $this->assertSame( [ 'failed' ] , array_values( array_column( $this->edges->edges , 'mailStatus' ) ) ) ;
    }

    public function testAMailSentAgainDoesNotWaitForTheResponse() :void
    {
        $key = $this->share( 'folder' , '200' ) ;

        $this->notifier() ;

        $this->afterResponse = new AfterResponse( release : static function() :void {} ) ;

        $response = $this->ask( 'notify' , self::MANAGER , null , $key ) ;

        $this->assertSame( 1 , $this->sent ) ;
        $this->assertSame( 'sent' , self::json( $response )[ 'result' ][ 'mailStatus' ] ?? null ) ;
    }

    public function testWithoutANotifierAMailAskedDoesNotLeave() :void
    {
        $this->afterResponse = new AfterResponse( release : static function() :void {} ) ;

        $response = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' , 'notify' => true ] ) ;

        $this->assertSame( 201 , $response->getStatusCode() ) ;
        $this->assertSame( 'failed' , self::json( $response )[ 'result' ][ 'mailStatus' ] ?? null ) ;
    }

    public function testAMailGoesToAUserOnlyWithWordsOfFiveHundredCharactersAtMost() :void
    {
        $this->notifier() ;

        $toRole   = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'role' , 'recipient' => 'sellers' , 'role' => 'view' , 'notify' => true ] ) ;
        $notBool  = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' , 'notify' => 'yes' ] ) ;
        $alone    = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' , 'message' => 'Hello' ] ) ;
        $tooLong  = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' , 'notify' => true , 'message' => str_repeat( 'é' , 501 ) ] ) ;
        $justFits = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' , 'notify' => true , 'message' => str_repeat( 'é' , 500 ) ] ) ;

        $this->assertSame( 422 , $toRole->getStatusCode() ) ;
        $this->assertSame( 'notify' , self::json( $toRole )[ 'reason' ] ?? null ) ;
        $this->assertSame( 'notify' , self::json( $notBool )[ 'reason' ] ?? null ) ;
        $this->assertSame( 'message' , self::json( $alone )[ 'reason' ] ?? null , 'words without a mail' ) ;
        $this->assertSame( 422 , $tooLong->getStatusCode() ) ;
        $this->assertSame( 'message' , self::json( $tooLong )[ 'reason' ] ?? null ) ;
        $this->assertSame( 201 , $justFits->getStatusCode() , '500 characters, not bytes' ) ;
        $this->assertCount( 1 , $this->edges->edges ) ;
    }

    public function testAManagerSendsTheMailAgain() :void
    {
        $key = $this->share( 'folder' , '200' ) ;

        $this->notifier() ;

        $response = $this->ask( 'notify' , self::MANAGER , null , $key , [ 'message' => 'Again' ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertSame( '2027-01-12T08:00:00Z' , self::json( $response )[ 'result' ][ 'notified' ] ?? null ) ;
        $this->assertSame( 1 , $this->sent ) ;
        $this->assertSame( 200 , $this->ask( 'notify' , self::MANAGER , null , $key )->getStatusCode() , 'an empty body' ) ;
        $this->assertSame( 2 , $this->sent ) ;
    }

    public function testTheMailIsSentAgainByWhoMayChangeTheShareToAUserStillShared() :void
    {
        $key = $this->share( 'folder' , '200' ) ;

        $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'recipientType' => 'role' , 'recipient' => 'sellers' , 'role' => 'view' ] ) ;

        $toRole = (string) array_key_last( $this->edges->edges ) ;

        $this->notifier() ;

        $this->assertSame( 403 , $this->ask( 'notify' , self::READER  , null , $key )->getStatusCode() , 'a reader' ) ;
        $this->assertSame( 404 , $this->ask( 'notify' , self::MANAGER , null , '1' )->getStatusCode() ) ;
        $this->assertSame( 422 , $this->ask( 'notify' , self::MANAGER , null , $key , [ 'note' => 'x' ] )->getStatusCode() , 'a property a mail does not take' ) ;
        $this->assertSame( 'message' , self::json( $this->ask( 'notify' , self::MANAGER , null , $key , [ 'message' => str_repeat( 'a' , 501 ) ] ) )[ 'reason' ] ?? null ) ;

        $role = $this->ask( 'notify' , self::MANAGER , null , $toRole ) ;

        $this->assertSame( 422 , $role->getStatusCode() ) ;
        $this->assertSame( 'notify' , self::json( $role )[ 'reason' ] ?? null ) ;

        $this->edges->edges[ $key ][ 'expires' ] = '2027-01-10T08:00:00.000Z' ;

        $expired = $this->ask( 'notify' , self::MANAGER , null , $key ) ;

        $this->assertSame( 409 , $expired->getStatusCode() ) ;
        $this->assertSame( 'expired' , self::json( $expired )[ 'reason' ] ?? null ) ;
        $this->assertSame( 0 , $this->sent ) ;
    }

    public function testAMailSentAgainThatDoesNotLeaveAnswers502() :void
    {
        $key = $this->share( 'folder' , '200' ) ;

        $this->assertRefused( 502 , 'mail' , $this->ask( 'notify' , self::MANAGER , null , $key ) , 'no notifier' ) ;

        $this->notifier( failing : true ) ;

        $this->assertRefused( 502 , 'mail' , $this->ask( 'notify' , self::MANAGER , null , $key ) ) ;
        $this->assertArrayNotHasKey( 'notified' , $this->edges->edges[ $key ] ) ;
    }

    // ------------------------------------------------------------------ the sharing through a share

    /**
     * Shares « Decks » with the caller, who holds no capability.
     *
     * @param array<string, mixed> $rights
     */
    private function receive( array $rights ) :void
    {
        $this->edges->edges[ '8001' ] = [ '_key' => '8001' , '_from' => 'medias_folders/200' , '_to' => 'users/' . self::USER , 'catalogue' => 'posters' , 'author' => '4711' , ...$rights ] ;
    }

    /**
     * Asks to share « Decks » with the sellers, and returns the response.
     *
     * @param array<string, mixed> $rights
     */
    private function give( array $rights ) :Response
    {
        return $this->ask( 'post' , [] , 'folder' , '200' , [ 'recipientType' => 'role' , 'recipient' => 'sellers' , ...$rights ] ) ;
    }

    public function testWhoReceivesAShareSharesOnlyWhenItLetsHim() :void
    {
        $this->assertSame( 404 , $this->give( [ 'role' => 'view' ] )->getStatusCode() , 'not shared with him' ) ;

        foreach ( [ [ 'role' => 'view' ] , [ 'role' => 'contribute' ] , [ 'role' => 'contribute' , 'allFiles' => true ] ] as $rights )
        {
            $this->receive( $rights ) ;

            $this->assertSame( 403 , $this->give( [ 'role' => 'view' ] )->getStatusCode() ) ;
            $this->assertSame( 403 , $this->ask( 'list' , [] , 'folder' , '200' )->getStatusCode() ) ;
        }

        $this->receive( [ 'role' => 'contribute' , 'canShare' => true ] ) ;

        $this->assertSame( 200 , $this->ask( 'list' , [] , 'folder' , '200' )->getStatusCode() ) ;

        $more = $this->give( [ 'role' => 'manage' ] ) ;

        $this->assertSame( 403 , $more->getStatusCode() ) ;
        $this->assertSame( 'tooMuch' , self::json( $more )[ 'reason' ] ?? null ) ;
        $this->assertSame( 'tooMuch' , self::json( $this->give( [ 'role' => 'contribute' , 'allFiles' => true ] ) )[ 'reason' ] ?? null , 'an option he does not hold' ) ;
        $this->assertSame( 201 , $this->give( [ 'role' => 'contribute' , 'canShare' => true ] )->getStatusCode() ) ;
    }

    public function testAShareMadeThroughAShareEndsWithItAtTheLatest() :void
    {
        $this->receive( [ 'role' => 'manage' , 'expires' => '2027-03-31T23:59:59Z' ] ) ;

        $late = $this->give( [ 'role' => 'manage' , 'expires' => '2027-04-30T00:00:00Z' ] ) ;

        $this->assertSame( 422 , $late->getStatusCode() ) ;
        $this->assertSame( 'expires' , self::json( $late )[ 'reason' ] ?? null ) ;

        $made = $this->give( [ 'role' => 'manage' ] ) ;

        $this->assertSame( 201 , $made->getStatusCode() ) ;
        $this->assertSame( '2027-03-31T23:59:59Z' , self::json( $made )[ 'result' ][ 'expires' ] ?? null ) ;
    }

    public function testThroughAShareOneChangesTheSharesHeMadeOnly() :void
    {
        $this->receive( [ 'role' => 'manage' ] ) ;

        $his  = self::json( $this->give( [ 'role' => 'view' ] ) )[ 'result' ][ '_key' ] ?? null ;
        $mine = '8001' ;

        $this->assertIsString( $his ) ;

        $this->edges->edges[ '8002' ] = [ '_key' => '8002' , '_from' => 'medias_folders/200' , '_to' => 'users/4712' , 'catalogue' => 'posters' , 'author' => (object) [ '_key' => '4711' ] , 'role' => 'view' ] ;

        foreach ( [ $mine , '8002' ] as $other )
        {
            $this->assertSame( 403 , $this->ask( 'patch'  , [] , null , $other , [ 'role' => 'contribute' ] )->getStatusCode() ) ;
            $this->assertSame( 403 , $this->ask( 'delete' , [] , null , $other )->getStatusCode() ) ;
        }

        $this->edges->edges[ $his ][ 'author' ] = (object) [ '_key' => self::USER ] ;

        $this->assertSame( 200 , $this->ask( 'patch'  , [] , null , $his , [ 'role' => 'contribute' ] )->getStatusCode() , 'its author, served as a document' ) ;
        $this->assertSame( 204 , $this->ask( 'delete' , [] , null , $his )->getStatusCode() ) ;
        $this->assertSame( 204 , $this->ask( 'delete' , self::MANAGER , null , '8002' )->getStatusCode() , 'who manages the catalogue removes any' ) ;
    }

    public function testAShareMadeThroughAShareStaysWhenThatShareIsRemoved() :void
    {
        $this->receive( [ 'role' => 'manage' ] ) ;

        $made = self::json( $this->give( [ 'role' => 'view' ] ) )[ 'result' ][ '_key' ] ?? null ;

        $this->assertSame( 204 , $this->ask( 'delete' , self::MANAGER , null , '8001' )->getStatusCode() ) ;
        $this->assertSame( [ $made ] , array_map( strval( ... ) , array_keys( $this->edges->edges ) ) ) ;
        $this->assertSame( 404 , $this->ask( 'delete' , [] , null , (string) $made )->getStatusCode() , 'he no longer reads the folder' ) ;
    }

    public function testTheOwnerSharesHisMediaWithoutReadingItsCatalogue() :void
    {
        $body = [ 'recipientType' => 'user' , 'recipient' => '4711' , 'role' => 'view' ] ;

        $this->assertSame( 201 , $this->ask( 'post' , [] , 'media' , '100042' , $body )->getStatusCode() ) ;
        $this->assertSame( 404 , $this->ask( 'post' , [] , 'media' , '100044' , $body )->getStatusCode() , 'not his' ) ;
    }
}
