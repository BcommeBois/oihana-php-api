<?php

namespace tests\oihana\api\medias\controllers ;

use InvalidArgumentException ;
use ReflectionClass ;

use oihana\api\init\AfterResponse ;
use oihana\api\medias\controllers\MediaShareLinksController ;
use oihana\api\medias\Catalogue ;
use oihana\api\medias\Catalogues ;
use oihana\api\medias\MediaClosedNotifier ;
use oihana\api\medias\MediaDepositLimits ;
use oihana\api\medias\MediaSecurity ;
use oihana\api\medias\MediaShareLinkNotifier ;
use oihana\api\medias\MediaShareLinkRemovedNotifier ;
use oihana\api\medias\MediaShareLinks ;
use oihana\api\medias\MediaShares ;
use oihana\auth\CapabilityEnforcerInterface ;
use oihana\auth\enums\CapabilityAction ;
use oihana\enums\http\RequestAttribute ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use Psr\Http\Message\ResponseInterface as Response ;

use Slim\Psr7\Factory\ServerRequestFactory ;
use Slim\Psr7\Response as SlimResponse ;

use tests\oihana\api\controllers\ControllerContainer ;
use tests\oihana\api\medias\controllers\traits\MediaAccountsStubTrait ;
use tests\oihana\api\medias\controllers\traits\MediaRefusalAssertionTrait ;
use tests\oihana\api\medias\MediaShareLinkMailsTrait ;
use tests\oihana\api\medias\MediaShareLinksFixtureTrait ;

use xyz\oihana\schema\medias\MediaShareLink ;

/**
 * Tests of {@see MediaShareLinksController} : who makes, reads, changes and removes the share links of an object.
 *
 * The caller is Lea ({@see self::USER}) ; {@see MediaShareLinksFixtureTrait} says what there is.
 *
 * @package tests\oihana\api\medias\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( MediaShareLinksController::class )]
final class MediaShareLinksControllerTest extends TestCase
{
    use MediaAccountsStubTrait ,
        MediaRefusalAssertionTrait ,
        MediaShareLinkMailsTrait ,
        MediaShareLinksFixtureTrait ;

    /**
     * The capabilities of a manager of every catalogue.
     */
    private const array MANAGER = [ 'catalogue.posters' , 'manage.posters' , 'catalogue.invoices' , 'manage.invoices' ] ;

    /**
     * The capabilities of a reader of the posters.
     */
    private const array READER = [ 'catalogue.posters' ] ;

    /**
     * What tells those who manage a closed folder.
     */
    private ?MediaClosedNotifier $closedNotifier = null ;

    /**
     * The tasks left for after the response.
     */
    private ?AfterResponse $afterResponse = null ;

    /**
     * What sends the links.
     */
    private ?MediaShareLinkNotifier $notifier = null ;

    /**
     * What tells who made a link someone else removes.
     */
    private ?MediaShareLinkRemovedNotifier $removedNotifier = null ;

    protected function setUp() :void
    {
        $this->openLinks() ;
    }

    /**
     * Asks a method of the controller, and returns its status and its body.
     *
     * @param list<string>              $granted The capabilities of the caller.
     * @param array<string, mixed>|null $body    The body of the request.
     *
     * @return array{0: int, 1: array<mixed>}
     */
    private function ask( string $method , array $granted , ?string $type = null , string $key = '' , ?array $body = null , bool $m2m = false ) :array
    {
        $request = new ServerRequestFactory()->createServerRequest( 'POST' , '/medias/shares/links' )->withAttribute( RequestAttribute::USER_ID , 'u42' ) ;

        if ( $body !== null )
        {
            $request = $request->withParsedBody( $body ) ;
        }

        $response = $this->controller( $granted , $type , $m2m )->{ $method }( $request , new SlimResponse() , [ 'id' => $key ] ) ;

        $this->assertInstanceOf( Response::class , $response ) ;

        $json = json_decode( (string) $response->getBody() , true ) ;

        return [ $response->getStatusCode() , is_array( $json ) ? $json : [] ] ;
    }

    /**
     * @param list<string> $granted
     */
    private function controller( array $granted , ?string $type , bool $m2m ) :object
    {
        $reflection = new ReflectionClass( MediaShareLinksController::class ) ;
        $controller = $reflection->newInstanceWithoutConstructor() ;

        $enforcer = $this->createStub( CapabilityEnforcerInterface::class ) ;

        $enforcer->method( 'has' )->willReturnCallback
        (
            fn( string $userId , string $object , string $capability , string $prefix = CapabilityAction::PARAM ) :bool =>
                $userId === 'u42' && $object === '/medias' && $prefix === CapabilityAction::PARAM && in_array( $capability , $granted , true )
        ) ;

        $reflection->getProperty( 'afterResponse'      )->setValue( $controller , $this->afterResponse ) ;
        $reflection->getProperty( 'baseUrl'            )->setValue( $controller , 'https://api.example.org' ) ;
        $reflection->getProperty( 'capabilityEnforcer' )->setValue( $controller , $enforcer ) ;
        $reflection->getProperty( 'capabilityObject'   )->setValue( $controller , '/medias' ) ;
        $reflection->getProperty( 'catalogues'         )->setValue( $controller , $this->catalogues ) ;
        $reflection->getProperty( 'closedNotifier'     )->setValue( $controller , $this->closedNotifier ) ;
        $reflection->getProperty( 'links'              )->setValue( $controller , $this->links ) ;
        $reflection->getProperty( 'notifier'           )->setValue( $controller , $this->notifier ) ;
        $reflection->getProperty( 'readShares'         )->setValue( $controller , $this->shares ) ;
        $reflection->getProperty( 'removedNotifier'    )->setValue( $controller , $this->removedNotifier ) ;
        $reflection->getProperty( 'shares'             )->setValue( $controller , $this->shares ) ;
        $reflection->getProperty( 'type'               )->setValue( $controller , $type ) ;

        return $this->withAccounts( $controller , $m2m ) ;
    }

    /**
     * Shares « Decks » with Lea, until 2027-01-20 : she may share it in turn.
     */
    private function shareDecks() :void
    {
        $this->edges->edges[ '8001' ] = [ '_key' => '8001' , '_from' => 'medias_folders/200' , '_to' => 'users/73005' , 'role' => 'contribute' , 'canShare' => true , 'expires' => '2027-01-20T08:00:00Z' , 'catalogue' => 'posters' ] ;
    }

    public function testTheControllerNeedsItsServices() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;

        new MediaShareLinksController( ControllerContainer::create() , [ MediaShareLinksController::CATALOGUES => $this->catalogues ] ) ;
    }

    public function testTheControllerTakesItsServices() :void
    {
        $this->expectNotToPerformAssertions() ;

        new MediaShareLinksController
        (
            ControllerContainer::create( [ MediaShareLinks::class => $this->links , MediaShares::class => $this->shares ] ) ,
            [
                MediaShareLinksController::CATALOGUES => $this->catalogues ,
                MediaShareLinksController::LINKS      => MediaShareLinks::class ,
                MediaShareLinksController::SHARES     => MediaShares::class ,
                MediaShareLinksController::TYPE       => 'folder' ,
            ]
        ) ;
    }

    public function testAManagerMakesALink() :void
    {
        [ $status , $json ] = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'name' => 'Oak Street' , 'password' => 'oak-and-pine' ] ) ;

        $link = (array) ( $json[ 'result' ] ?? [] ) ;

        $this->assertSame( 201 , $status ) ;
        $this->assertStringStartsWith( 'https://app.example.org/l/9001-' , is_string( $link[ 'url' ] ?? null ) ? $link[ 'url' ] : '' ) ;
        $this->assertTrue( $link[ 'hasPassword' ] ?? null ) ;
        $this->assertSame( self::USER , $this->records->links[ '9001' ][ 'author' ] ?? null ) ;
        $this->assertSame( 201 , $this->ask( 'post' , self::MANAGER , 'folder' , '200' )[ 0 ] , 'an empty body' ) ;
    }

    /**
     * @return array<string, array{0: class-string|null}>
     */
    public static function schemas() :array
    {
        return [ 'plain objects' => [ null ] , 'objects of their class' => [ MediaShareLink::class ] ] ;
    }

    /**
     * @param class-string|null $schema
     */
    #[DataProvider( 'schemas' )]
    public function testNoAnswerHoldsTheHashOfThePasswordNorTheSalt( ?string $schema ) :void
    {
        $this->records->schema = $schema ;

        $answers =
        [
            $this->ask( 'post'  , self::MANAGER , 'folder' , '200' , [ 'password' => 'oak-and-pine' ] ) ,
            $this->ask( 'list'  , self::MANAGER , 'folder' , '200' ) ,
            $this->ask( 'patch' , self::MANAGER , null , '9001' , [ 'name' => 'Oak Street' ] ) ,
            $this->ask( 'mine' , self::MANAGER ) ,
        ] ;

        $stored = $this->records->links[ '9001' ] ?? [] ;

        $this->assertIsString( $stored[ 'password' ] ?? null ) ;
        $this->assertIsString( $stored[ 'salt'     ] ?? null ) ;

        foreach ( $answers as [ $status , $json ] )
        {
            $body = (string) json_encode( $json , JSON_UNESCAPED_SLASHES ) ;

            $this->assertLessThan( 300 , $status ) ;
            $this->assertStringContainsString( '"hasPassword":true' , $body ) ;
            $this->assertStringNotContainsString( $stored[ 'password' ] , $body ) ;
            $this->assertStringNotContainsString( $stored[ 'salt'     ] , $body ) ;
        }
    }

    public function testOnlyWhoMayShareAnObjectMakesALinkToIt() :void
    {
        $this->assertSame( 403 , $this->ask( 'post' , self::READER  , 'folder' , '200' )[ 0 ] , 'a reader' ) ;
        $this->assertSame( 404 , $this->ask( 'post' , []            , 'folder' , '200' )[ 0 ] , 'who does not read it' ) ;
        $this->assertSame( 404 , $this->ask( 'post' , self::MANAGER , 'folder' , '999' )[ 0 ] ) ;
        $this->assertSame( 403 , $this->ask( 'post' , self::MANAGER , 'folder' , '200' , m2m : true )[ 0 ] , 'a service' ) ;
        $this->assertSame( [] , $this->records->links ) ;
        $this->assertSame( 201 , $this->ask( 'post' , self::READER , 'media' , '100042' )[ 0 ] , 'the owner of a media' ) ;
    }

    public function testARefusalSaysItsReason() :void
    {
        foreach
        (
            [
                [ '201' , []                          , 403 , 'notAllowed' ] ,
                [ '200' , [ 'password' => 'oak' ]     , 422 , 'password'   ] ,
                [ '200' , [ 'expires' => 'some day' ] , 422 , 'expires'    ] ,
                [ '200' , [ 'name' => [] ]            , 422 , 'name'       ] ,
            ]
            as [ $key , $body , $expected , $reason ]
        )
        {
            [ $status , $json ] = $this->ask( 'post' , self::MANAGER , 'folder' , $key , $body ) ;

            $this->assertSame( [ $expected , $reason ] , [ $status , $json[ 'reason' ] ?? null ] ) ;
        }

        $this->assertSame( 422 , $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'opened' => 0 ] )[ 0 ] , 'a property a link does not take' ) ;
    }

    public function testALinkEndsNoLaterThanTheShareItIsMadeThrough() :void
    {
        $this->shareDecks() ;

        [ $status , $json ] = $this->ask( 'post' , [] , 'folder' , '200' ) ;

        $this->assertSame( 201 , $status ) ;
        $this->assertSame( '2027-01-20T08:00:00Z' , ( (array) ( $json[ 'result' ] ?? [] ) )[ 'expires' ] ?? null ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , [] , null , '9001' , [ 'expires' => '2027-01-21T08:00:00Z' ] )[ 0 ] ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , [] , null , '9001' , [ 'expires' => '2027-01-19T08:00:00Z' ] )[ 0 ] ) ;
    }

    public function testAManagerReadsEveryLinkAndAnyOtherHisOwn() :void
    {
        $this->link( author : '73006' ) ;
        $this->link() ;

        $links = (array) ( $this->ask( 'list' , self::MANAGER , 'folder' , '200' )[ 1 ][ 'result' ] ?? [] ) ;

        $this->assertSame( [ '9001' , '9002' ] , array_column( $links , '_key' ) ) ;
        $this->assertSame( [ true , false ] , array_map( static fn( mixed $url ) :bool => $url === null , array_column( $links , 'url' ) ) , 'the address of his own only' ) ;

        $this->shareDecks() ;

        $this->assertSame( [ '9002' ] , array_column( (array) ( $this->ask( 'list' , [] , 'folder' , '200' )[ 1 ][ 'result' ] ?? [] ) , '_key' ) ) ;
        $this->assertSame( 404 , $this->ask( 'list' , self::READER , 'folder' , '201' )[ 0 ] , 'a catalogue he does not read' ) ;
    }

    public function testTheAuthorOnlyChangesOrRenewsALink() :void
    {
        $this->link( author : '73006' ) ;
        $this->link() ;

        $former = $this->tokenOf( $this->links->get( '9002' ) ?? (object) [] ) ;

        $this->assertSame( 403 , $this->ask( 'patch' , self::MANAGER , null , '9001' , [ 'name' => 'Mine' ] )[ 0 ] , 'even for a manager' ) ;
        $this->assertSame( 403 , $this->ask( 'renew' , self::MANAGER , null , '9001' )[ 0 ] ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , self::MANAGER , null , '9002' , [ 'name' => 'Mine' ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , self::MANAGER , null , '9002' , [] )[ 0 ] ) ;
        $this->assertSame( 200 , $this->ask( 'renew' , self::MANAGER , null , '9002' )[ 0 ] ) ;
        $this->assertNull( $this->links->visit( $former ) ) ;
        $this->assertSame( 403 , $this->ask( 'renew' , self::READER , null , '9002' )[ 0 ] , 'once he may not share it any longer' ) ;
        $this->assertSame( 404 , $this->ask( 'renew' , self::MANAGER , null , '1' )[ 0 ] ) ;
    }

    public function testALinkIsRemovedByItsAuthorOrAManager() :void
    {
        $this->link( author : '73006' ) ;
        $this->link() ;

        $this->assertSame( 403 , $this->ask( 'delete' , self::READER , null , '9001' )[ 0 ] ) ;
        $this->assertSame( 404 , $this->ask( 'delete' , [] , null , '9001' )[ 0 ] , 'who does not read the object' ) ;
        $this->assertSame( 204 , $this->ask( 'delete' , self::MANAGER , null , '9001' )[ 0 ] ) ;
        $this->assertSame( 204 , $this->ask( 'delete' , [] , null , '9002' )[ 0 ] , 'his own, even without any access left' ) ;
        $this->assertSame( [] , $this->records->links ) ;
    }

    public function testWhoAdministersTheLinksRemovesThemAll() :void
    {
        $admin = [ 'links.admin' ] ;

        $this->link( author : '73006' ) ;
        $this->link( author : '73006' ) ;
        $this->linkToPrices( '73006' ) ;
        $this->enter( '73006' ) ;
        $this->tellThem( false ) ;

        $this->assertSame( 404 , $this->ask( 'delete' , $admin , null , '9001' , m2m : true )[ 0 ] , 'a service' ) ;
        $this->assertSame( 404 , $this->ask( 'patch' , $admin , null , '9001' , [ 'name' => 'Mine' ] )[ 0 ] , 'he does not change them' ) ;
        $this->assertSame( 404 , $this->ask( 'renew' , $admin , null , '9001' )[ 0 ] ) ;
        $this->assertSame( 404 , $this->ask( 'list' , $admin , 'folder' , '200' )[ 0 ] , 'nor reads what they open' ) ;
        $this->assertSame( 204 , $this->ask( 'delete' , $admin , null , '9001' )[ 0 ] ) ;
        $this->assertSame( [] , $this->sent ) ;

        unset( $this->ends[ 'folder' ]->documents[ '200' ] ) ;

        $this->assertSame( 404 , $this->ask( 'delete' , self::MANAGER , null , '9002' )[ 0 ] ) ;
        $this->assertSame( 204 , $this->ask( 'delete' , $admin , null , '9002' )[ 0 ] , 'even once its object is gone' ) ;
        $this->assertSame( [] , $this->sent ) ;

        $this->assertSame( 204 , $this->ask( 'delete' , $admin , null , '9003' )[ 0 ] ) ;
        $this->assertCount( 1 , $this->sent , 'those who manage the closed folder are told' ) ;
        $this->assertSame( [] , $this->records->links ) ;
    }

    /**
     * The addresses the mails were sent to, and their subjects.
     *
     * @return list<array{string, string|null}>
     */
    private function told() :array
    {
        $told = [] ;

        foreach ( $this->sent as $mail )
        {
            $told[] = [ $mail->getTo()[ 0 ]->getAddress() , $mail->getSubject() ] ;
        }

        return $told ;
    }

    public function testWhoMadeALinkIsToldWhenAnotherRemovesIt() :void
    {
        $this->tellThem( false ) ;

        $this->removedNotifier = $this->linkRemovedNotifier( $this->links , $this->shares ) ;

        $this->link( fields : [ 'name' => 'Oak Street' ] , author : '73006' ) ;
        $this->link( fields : [ 'name' => 'Elm Street' ] , author : '73006' ) ;
        $this->link( author : '73006' ) ;
        $this->link() ;

        $this->assertSame( 403 , $this->ask( 'delete' , self::READER , null , '9001' )[ 0 ] ) ;
        $this->assertSame( [] , $this->told() , 'a refusal removes nothing' ) ;

        $this->ask( 'delete' , self::MANAGER , null , '9001' ) ;

        $this->assertSame( [ [ 'paul@example.org' , 'Votre lien « Oak Street » a été supprimé' ] ] , $this->told() , 'by a manager of the catalogue' ) ;

        $this->ask( 'delete' , [ 'links.admin' ] , null , '9002' ) ;

        $this->assertSame( [ 'paul@example.org' , 'Votre lien « Elm Street » a été supprimé' ] , $this->told()[ 1 ] ?? null , 'by who administers the links' ) ;

        $this->assertSame( 204 , $this->ask( 'delete' , self::MANAGER , null , '9003' , m2m : true )[ 0 ] ) ;
        $this->assertSame( 204 , $this->ask( 'delete' , self::MANAGER , null , '9004' )[ 0 ] ) ;
        $this->assertCount( 2 , $this->sent , 'neither for a service, nor for his own' ) ;
        $this->assertSame( [] , $this->records->links ) ;
    }

    public function testWhoMadeTheLinkOfAClosedFolderReceivesOneMail() :void
    {
        $this->ends[ 'user' ]->documents[ '73007' ] = [ 'givenName' => 'Zoe' , 'familyName' => 'Roux' , 'status' => 'active' , 'email' => 'zoe@example.org' ] ;

        $this->enter( '73006' ) ;
        $this->enter( '73007' ) ;
        $this->tellThem( false ) ;
        $this->linkToPrices( '73006' ) ;
        $this->linkToPrices( '73006' ) ;

        $this->removedNotifier = $this->linkRemovedNotifier( $this->links , $this->shares ) ;

        $this->ask( 'delete' , [ 'closed.admin' ] , null , '9001' ) ;

        $this->assertSame
        (
            [
                [ 'paul@example.org' , 'Votre lien pour jane.doe@example.org a été supprimé' ] ,
                [ 'zoe@example.org'  , 'Le lien de jane.doe@example.org vers « Prices » a été retiré' ] ,
            ] ,
            $this->told()
        ) ;

        $this->sent = [] ;

        $this->enter( self::USER ) ;
        $this->ask( 'delete' , [] , null , '9002' ) ;

        $this->assertSame( [ [ 'paul@example.org' , 'Votre lien pour jane.doe@example.org a été supprimé' ] ] , $this->told() , 'by another who manages the folder : its author only' ) ;
    }

    public function testAMailThatDoesNotLeaveNeverKeepsALink() :void
    {
        $this->tellThem( false ) ;

        $this->mailDown        = true ;
        $this->removedNotifier = $this->linkRemovedNotifier( $this->links , $this->shares ) ;

        $this->link( author : '73006' ) ;

        $this->assertSame( 204 , $this->ask( 'delete' , self::MANAGER , null , '9001' )[ 0 ] ) ;
        $this->assertSame( [] , $this->records->links ) ;
        $this->assertCount( 1 , $this->logged ) ;
    }

    public function testReadsTheLinksOfTheCaller() :void
    {
        $this->link() ;
        $this->link( author : '73006' ) ;
        $this->link( 'media' , '100042' ) ;

        [ $status , $json ] = $this->ask( 'mine' , [] ) ;

        $this->assertSame( 200 , $status ) ;
        $this->assertSame( [ '9003' , '9001' ] , array_column( (array) ( $json[ 'result' ] ?? [] ) , '_key' ) ) ;
        $this->assertSame( 401 , $this->ask( 'mine' , [] , m2m : true )[ 0 ] , 'a service makes none' ) ;
    }

    public function testWithoutASecretNoAddressIsMade() :void
    {
        $this->openLinks( '' ) ;

        $this->assertSame( 503 , $this->ask( 'post' , self::MANAGER , 'folder' , '200' )[ 0 ] ) ;
        $this->assertSame( [] , $this->records->links ) ;
    }

    /**
     * Makes a personal link to « Decks » through the controller.
     *
     * @param array<string, mixed> $body
     *
     * @return array{0: int, 1: array<mixed>}
     */
    private function invite( array $body = [] ) :array
    {
        [ $status , $json ] = $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'email' => 'jane.doe@example.org' , ...$body ] ) ;

        return [ $status , [ 'reason' => $json[ 'reason' ] ?? null , ...(array) ( $json[ 'result' ] ?? [] ) ] ] ;
    }

    public function testAPersonalLinkIsMadeAndSentWhenAsked() :void
    {
        $this->notifier = $this->linkNotifier( $this->links ) ;

        [ $status , $link ] = $this->invite() ;

        $this->assertSame( [ 201 , 'jane.doe@example.org' , null ] , [ $status , $link[ 'email' ] ?? null , $link[ 'mailStatus' ] ?? null ] ) ;
        $this->assertSame( [] , $this->sent , 'no mail was asked for' ) ;

        [ $status , $link ] = $this->invite( [ 'notify' => true , 'message' => 'The plans' ] ) ;

        $this->assertSame( [ 201 , 'sent' ] , [ $status , $link[ 'mailStatus' ] ?? null ] ) ;
        $this->assertCount( 1 , $this->sent ) ;
        $this->assertStringContainsString( "message=The plans\n" , (string) $this->sent[ 0 ]->getHtmlBody() ) ;
        $this->assertStringNotContainsString( 'The plans' , (string) json_encode( $this->records->links ) , 'the words are not kept' ) ;
    }

    public function testTheMailOfANewLinkLeavesAfterTheResponse() :void
    {
        $this->afterResponse = new AfterResponse( release : static function() :void {} ) ;
        $this->notifier      = $this->linkNotifier( $this->links ) ;

        $this->assertSame( 'pending' , $this->invite( [ 'notify' => true ] )[ 1 ][ 'mailStatus' ] ?? null ) ;
        $this->assertSame( [] , $this->sent , 'the response does not wait for the mail' ) ;

        $this->afterResponse->run() ;

        $this->assertCount( 1 , $this->sent ) ;
        $this->assertSame( 'sent' , $this->records->links[ '9001' ][ 'mailStatus' ] ?? null ) ;
    }

    public function testWhatAPersonalLinkDoesNotTakeIsRefused() :void
    {
        foreach
        (
            [
                [ [ 'email' => 'jane.doe' ]                                      , 'email'   ] ,
                [ [ 'password' => 'oak-and-pine' ]                               , 'email'   ] ,
                [ [ 'email' => null , 'notify' => true ]                         , 'notify'  ] ,
                [ [ 'notify' => 'yes' ]                                          , 'notify'  ] ,
                [ [ 'message' => 'The plans' ]                                   , 'message' ] ,
                [ [ 'notify' => true , 'message' => str_repeat( 'é' , 501 ) ]    , 'message' ] ,
            ]
            as [ $body , $reason ]
        )
        {
            [ $status , $link ] = $this->invite( $body ) ;

            $this->assertSame( [ 422 , $reason ] , [ $status , $link[ 'reason' ] ?? null ] ) ;
        }

        $this->assertSame( [] , $this->records->links ) ;
        $this->assertSame( 201 , $this->invite( [ 'notify' => false ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , self::MANAGER , null , '9001' , [ 'email' => 'john.doe@example.org' ] )[ 0 ] , 'another recipient has another link' ) ;
    }

    public function testAPersonalLinkIsSentAgainByItsAuthor() :void
    {
        $this->notifier = $this->linkNotifier( $this->links ) ;

        $this->invite() ;

        [ $status , $json ] = $this->ask( 'notify' , self::MANAGER , null , '9001' , [ 'message' => 'Again' ] ) ;

        $this->assertSame( [ 200 , 'sent' ] , [ $status , ( (array) ( $json[ 'result' ] ?? [] ) )[ 'mailStatus' ] ?? null ] ) ;
        $this->assertCount( 1 , $this->sent ) ;
        $this->assertSame( 200 , $this->ask( 'notify' , self::MANAGER , null , '9001' )[ 0 ] , 'an empty body' ) ;
        $this->assertSame( 422 , $this->ask( 'notify' , self::MANAGER , null , '9001' , [ 'notify' => true ] )[ 0 ] , 'a property the route does not take' ) ;

        $this->records->links[ '9001' ][ 'author' ] = '73006' ;

        $this->assertSame( 403 , $this->ask( 'notify' , self::MANAGER , null , '9001' )[ 0 ] , 'the link of another' ) ;
        $this->assertSame( 404 , $this->ask( 'notify' , self::MANAGER , null , '9999' )[ 0 ] ) ;
        $this->assertCount( 2 , $this->sent ) ;
    }

    public function testALinkThatOpensNothingIsNotSent() :void
    {
        $this->notifier = $this->linkNotifier( $this->links ) ;

        $this->invite( [ 'maxDownloads' => 1 ] ) ;

        $again = function( array $granted = self::MANAGER ) :array
        {
            [ $status , $json ] = $this->ask( 'notify' , $granted , null , '9001' ) ;

            return [ $status , $json[ 'reason' ] ?? null ] ;
        } ;

        $this->records->links[ '9001' ][ 'downloads' ] = 1 ;

        $this->assertSame( [ 409 , 'exhausted' ] , $again() ) ;

        $this->records->links[ '9001' ][ 'downloads' ] = 0 ;

        $this->ends[ 'folder' ]->documents[ '200' ][ 'catalogue' ] = 'flyers' ;

        $this->assertSame( [ 409 , 'paused' ] , $again( [ 'catalogue.flyers' , 'manage.flyers' ] ) ) ;

        $this->ends[ 'folder' ]->documents[ '200' ][ 'catalogue' ] = 'posters' ;

        $this->now = '2027-03-01T08:00:00Z' ;

        $this->assertSame( [ 409 , 'expired' ] , $again() ) ;
        $this->assertSame( [] , $this->sent ) ;

        $this->now = '2027-01-12T08:00:00Z' ;

        $this->link() ;

        [ $status , $json ] = $this->ask( 'notify' , self::MANAGER , null , '9002' ) ;

        $this->assertSame( [ 422 , 'notify' ] , [ $status , $json[ 'reason' ] ?? null ] , 'a link without a recipient' ) ;
    }

    public function testAMailThatDoesNotLeaveIsTold() :void
    {
        $this->assertSame( 'failed' , $this->invite( [ 'notify' => true ] )[ 1 ][ 'mailStatus' ] ?? null , 'without a notifier' ) ;

        $this->mailDown = true ;
        $this->notifier = $this->linkNotifier( $this->links ) ;

        $this->assertRefused( 502 , 'mail' , $this->ask( 'notify' , self::MANAGER , null , '9001' ) ) ;
    }

    // ------------------------------------------------------------------ the closed folders

    /**
     * Makes a personal link to « Prices » through the controller.
     *
     * @param list<string>         $granted
     * @param array<string, mixed> $body
     *
     * @return array{0: int, 1: array<mixed>}
     */
    private function invitePrices( array $granted = self::READER , array $body = [ 'email' => 'jane.doe@example.org' ] , string $key = '220' ) :array
    {
        return $this->ask( 'post' , $granted , 'folder' , $key , $body ) ;
    }

    /**
     * Tells those who manage the folders ; Paul has an address.
     */
    private function tellThem( bool $always ) :void
    {
        $this->ends[ 'user' ]->documents[ '73005' ][ 'email' ] = 'lea@example.org' ;
        $this->ends[ 'user' ]->documents[ '73006' ][ 'email' ] = 'paul@example.org' ;

        $this->closedNotifier = $this->folderNotifier( $this->shares ) ;
        $this->catalogues     = new Catalogues( [ new Catalogue( 'posters' , 'Posters' , [ 'image/*' ] , 1048576 , maxPixels : 1000000 , security : new MediaSecurity( [ 'code' , 'closed' ] , notifyManagers : $always ) ) ] ) ;
    }

    public function testWhoManagesAClosedFolderOpensItByAPersonalLink() :void
    {
        $this->assertSame( 404 , $this->invitePrices( self::MANAGER )[ 0 ] , 'whatever his capabilities' ) ;

        $this->enter( self::USER , 'contribute' ) ;

        $this->assertSame( 403 , $this->invitePrices( self::MANAGER )[ 0 ] ) ;

        $this->enter( self::USER ) ;

        $this->assertSame( 201 , $this->invitePrices()[ 0 ] , 'without any capability to manage the catalogue' ) ;

        foreach ( [ [ [] , '220' ] , [ [ 'password' => 'oak-and-pine' ] , '220' ] , [ [ 'email' => 'jane.doe@example.org' ] , '221' ] ] as [ $body , $key ] )
        {
            [ $status , $json ] = $this->invitePrices( body : $body , key : $key ) ;

            $this->assertSame( [ 409 , 'closed' ] , [ $status , $json[ 'reason' ] ?? null ] ) ;
        }

        $this->assertCount( 1 , $this->records->links ) ;
    }

    public function testWhoManagesAClosedFolderGovernsTheLinksOfTheOthers() :void
    {
        $paul = $this->enter( '73006' ) ;

        $this->linkToPrices( '73006' ) ;
        $this->enter( self::USER , 'view' ) ;

        unset( $this->edges->edges[ $paul ] ) ;

        $this->assertSame( 403 , $this->ask( 'resume' , self::MANAGER , null , '9001' )[ 0 ] , 'who only sees it' ) ;
        $this->assertSame( 403 , $this->ask( 'delete' , self::MANAGER , null , '9001' )[ 0 ] ) ;

        $this->enter( self::USER ) ;

        $served = (array) ( (array) ( $this->ask( 'list' , self::READER , 'folder' , '220' )[ 1 ][ 'result' ] ?? [] ) )[ 0 ] ;

        $this->assertSame( [ 'paused' , true , null ] , [ $served[ 'status' ] ?? null , $served[ 'canResume' ] ?? null , $served[ 'url' ] ?? null ] ) ;

        [ $status , $json ] = $this->ask( 'resume' , self::READER , null , '9001' ) ;
        $served             = (array) ( $json[ 'result' ] ?? [] ) ;

        $this->assertSame( [ 200 , 'active' , false ] , [ $status , $served[ 'status' ] ?? null , $served[ 'canResume' ] ?? null ] ) ;
        $this->assertSame( 403 , $this->ask( 'patch' , self::READER , null , '9001' , [ 'name' => 'Mine' ] )[ 0 ] , 'its author alone changes it' ) ;
        $this->assertSame( 404 , $this->ask( 'resume' , self::READER , null , '9001' , m2m : true )[ 0 ] , 'a service enters no closed folder' ) ;
        $this->assertSame( 204 , $this->ask( 'delete' , self::READER , null , '9001' )[ 0 ] ) ;
    }

    public function testWhatTheClosingDidNotPauseIsNotResumed() :void
    {
        $this->link() ;

        $this->assertSame( 200 , $this->ask( 'resume' , self::MANAGER , null , '9001' )[ 0 ] , 'it opens already' ) ;
        $this->assertSame( 403 , $this->ask( 'resume' , self::READER  , null , '9001' )[ 0 ] ) ;
        $this->assertSame( 404 , $this->ask( 'resume' , self::MANAGER , null , '1' )[ 0 ] ) ;

        $this->shareDecks() ;

        $this->assertRefused( 403 , 'manage' , $this->ask( 'resume' , [] , null , '9001' ) , 'who shares the folder, and does not manage it' ) ;

        $this->ends[ 'user' ]->documents[ '73006' ][ 'status' ] = 'disabled' ;
        $this->link( author : '73006' ) ;

        [ $status , $json ] = $this->ask( 'resume' , self::MANAGER , null , '9002' ) ;

        $this->assertSame( [ 409 , 'paused' ] , [ $status , $json[ 'reason' ] ?? null ] ) ;
    }

    public function testWhoAdministersTheClosedFoldersSeesAndRemovesTheirLinksOnly() :void
    {
        $admin = [ 'closed.admin' , ...self::MANAGER ] ;

        $this->enter( '73006' ) ;
        $this->linkToPrices( '73006' ) ;
        $this->tellThem( false ) ;

        [ $status , $json ] = $this->ask( 'list' , $admin , 'folder' , '220' ) ;
        $served             = (array) ( (array) ( $json[ 'result' ] ?? [] ) )[ 0 ] ;

        $this->assertSame( [ 200 , 'jane.doe@example.org' , null , false ] , [ $status , $served[ 'email' ] ?? null , $served[ 'url' ] ?? null , $served[ 'canResume' ] ?? null ] ) ;
        $this->assertSame( 404 , $this->ask( 'list' , self::MANAGER , 'folder' , '220' )[ 0 ] , 'without the capability' ) ;
        $this->assertSame( 404 , $this->ask( 'list' , $admin , 'folder' , '221' )[ 0 ] , 'never what the folder holds' ) ;

        $this->assertSame( 404 , $this->invitePrices( $admin )[ 0 ] ) ;
        $this->assertSame( 404 , $this->ask( 'resume' , $admin , null , '9001' )[ 0 ] ) ;
        $this->assertSame( 404 , $this->ask( 'patch' , $admin , null , '9001' , [ 'name' => 'Mine' ] )[ 0 ] ) ;
        $this->assertSame( 404 , $this->ask( 'delete' , self::MANAGER , null , '9001' )[ 0 ] ) ;
        $this->assertSame( [] , $this->sent ) ;

        $this->assertSame( 204 , $this->ask( 'delete' , $admin , null , '9001' )[ 0 ] ) ;
        $this->assertSame( [] , $this->records->links ) ;
        $this->assertCount( 1 , $this->sent , 'whatever the catalogue says' ) ;
        $this->assertSame( 'paul@example.org' , $this->sent[ 0 ]->getTo()[ 0 ]->getAddress() ) ;
        $this->assertSame( 'Le lien de jane.doe@example.org vers « Prices » a été retiré' , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertStringContainsString( 'mais ne peut pas voir ses fichiers' , (string) $this->sent[ 0 ]->getHtmlBody() ) ;
    }

    public function testTheOthersWhoManageTheFolderAreToldWhenTheCatalogueAsks() :void
    {
        $this->enter( self::USER ) ;

        $paul = $this->enter( '73006' ) ;

        $this->tellThem( false ) ;
        $this->invitePrices() ;

        $this->assertSame( [] , $this->sent ) ;

        $this->tellThem( true ) ;
        $this->invitePrices() ;

        $this->assertSame( [ 'paul@example.org' ] , array_map( static fn( object $mail ) :string => $mail->getTo()[ 0 ]->getAddress() , $this->sent ) , 'not who made it, nor who receives it' ) ;
        $this->assertStringContainsString( 'Lea Dubois a donné accès au dossier « Prices » à une personne extérieure : jane.doe@example.org.' , (string) $this->sent[ 0 ]->getHtmlBody() ) ;
        $this->assertStringContainsString( 'Son lien fonctionne jusqu’au 11 février 2027.' , (string) $this->sent[ 0 ]->getHtmlBody() ) ;

        $this->records->links[ '9001' ][ 'vouchedBy' ] = 'nobody' ;

        $this->assertSame( 200 , $this->ask( 'resume' , self::READER , null , '9001' )[ 0 ] ) ;
        $this->assertSame( 200 , $this->ask( 'resume' , self::READER , null , '9001' )[ 0 ] , 'resumed already : nobody is told twice' ) ;
        $this->assertCount( 2 , $this->sent ) ;
        $this->assertSame( 'jane.doe@example.org a de nouveau accès à « Prices »' , $this->sent[ 1 ]->getSubject() ) ;

        $this->ask( 'delete' , self::READER , null , '9001' ) ;
        $this->ask( 'post' , self::MANAGER , 'folder' , '200' , [ 'email' => 'jane.doe@example.org' ] ) ;

        $this->assertCount( 2 , $this->sent , 'neither for a removal, nor for a folder that is not closed' ) ;

        $this->mailDown = true ;

        $this->assertSame( 201 , $this->invitePrices()[ 0 ] , 'the link is made, whether the mail leaves or not' ) ;
        $this->assertStringNotContainsString( 'm.durand@example.org' , implode( $this->logged ) ) ;
        $this->assertNotSame( [] , $this->logged ) ;
        $this->assertArrayHasKey( $paul , $this->edges->edges ) ;
    }

    // ------------------------------------------------------------------ the links that take files

    public function testWhoSharesAFolderAndSendsIntoItMakesALinkThatTakesFiles() :void
    {
        $this->takeDeposits() ;

        $body   = [ 'email' => 'jane.doe@example.org' , 'role' => 'deposit' , 'maxFiles' => 3 ] ;
        $sender = [ ...self::MANAGER , 'upload.posters' ] ;

        $this->assertRefused( 403 , 'tooMuch' , $this->ask( 'post' , self::MANAGER , 'folder' , '200' , $body ) , 'he shares it, and sends nothing into it' ) ;
        $this->assertSame( 403 , $this->ask( 'post' , [ 'catalogue.posters' , 'upload.posters' ] , 'folder' , '200' , $body )[ 0 ] , 'he sends into it, and does not share it' ) ;
        $this->assertSame( [] , $this->records->links ) ;

        [ $status , $json ] = $this->ask( 'post' , $sender , 'folder' , '200' , $body ) ;

        $link = (array) ( $json[ 'result' ] ?? [] ) ;

        $this->assertSame( [ 201 , 'deposit' , 0 , 3 , 5242880 ] , [ $status , $link[ 'role' ] ?? null , $link[ 'files' ] ?? null , $link[ 'maxFiles' ] ?? null , $link[ 'maxTotalBytes' ] ?? null ] ) ;
        $this->assertSame( 200 , $this->ask( 'patch' , $sender , null , '9001' , [ 'maxFiles' => 5 ] )[ 0 ] ) ;
        $this->assertSame( 422 , $this->ask( 'patch' , $sender , null , '9001' , [ 'role' => 'view' ] )[ 0 ] , 'its role never changes' ) ;

        $this->shareDecks() ;

        $this->assertSame( 201 , $this->ask( 'post' , [] , 'folder' , '200' , $body )[ 0 ] , 'a share that lets send and share is enough' ) ;
    }

    public function testARefusalOfALinkThatTakesFilesSaysItsReason() :void
    {
        $sender = [ ...self::MANAGER , 'upload.posters' ] ;
        $jane   = [ 'email' => 'jane.doe@example.org' , 'role' => 'deposit' ] ;

        /** @param array<string, mixed> $body */
        $ask = function( array $body , string $type = 'folder' , string $key = '200' ) use ( $sender ) :array
        {
            [ $status , $json ] = $this->ask( 'post' , $sender , $type , $key , $body ) ;

            return [ $status , $json[ 'reason' ] ?? null ] ;
        } ;

        $this->assertSame( [ 503 , 'unavailable' ] , $ask( $jane ) , 'nothing examines the files' ) ;

        $this->takeDeposits() ;

        $this->assertSame( [ 422 , 'role'    ] , $ask( [ ...$jane , 'role' => 'manage' ] ) ) ;
        $this->assertSame( [ 422 , 'role'    ] , $ask( $jane , 'media' , '100042' ) ) ;
        $this->assertSame( [ 422 , 'email'   ] , $ask( [ 'role' => 'deposit' ] ) ) ;
        $this->assertSame( [ 422 , 'deposit' ] , $ask( [ ...$jane , 'maxFiles' => 21 ] ) ) ;

        $this->secure( new MediaSecurity( [ 'code' ] ) ) ;

        $this->assertSame( [ 403 , 'notAllowed' ] , $ask( $jane ) ) ;
    }

    public function testWhoManagesAClosedFolderIsToldThatALinkTakesFilesIntoIt() :void
    {
        $this->enter( self::USER ) ;
        $this->enter( '73006' ) ;

        $this->tellThem( true ) ;

        $this->deposits = new MediaDepositLimits() ;

        $this->secure( new MediaSecurity( [ 'closed' ] , notifyManagers : true , deposit : true ) ) ;

        $this->assertSame( 201 , $this->ask( 'post' , self::READER , 'folder' , '220' , [ 'email' => 'jane.doe@example.org' , 'role' => 'deposit' ] )[ 0 ] ) ;
        $this->assertCount( 1 , $this->sent ) ;
        $this->assertSame( 'jane.doe@example.org peut maintenant déposer des fichiers dans « Prices »' , $this->sent[ 0 ]->getSubject() ) ;
        $this->assertStringContainsString( 'Lea Dubois a permis à une personne extérieure de déposer des fichiers dans le dossier « Prices » : jane.doe@example.org.' , (string) $this->sent[ 0 ]->getHtmlBody() ) ;

        $this->records->links[ '9001' ][ 'vouchedBy' ] = 'nobody' ;

        $this->ask( 'resume' , self::READER , null , '9001' ) ;

        $this->assertSame( 'jane.doe@example.org peut de nouveau déposer des fichiers dans « Prices »' , $this->sent[ 1 ]->getSubject() ) ;

        unset( $this->edges->edges[ '220-' . self::USER ] ) ;

        $this->records->links[ '9001' ][ 'author' ] = '73006' ;

        $this->ask( 'delete' , [ 'closed.admin' ] , null , '9001' ) ;

        $this->assertSame( 'jane.doe@example.org ne peut plus déposer de fichiers dans « Prices »' , $this->sent[ 2 ]->getSubject() ) ;
    }
}
