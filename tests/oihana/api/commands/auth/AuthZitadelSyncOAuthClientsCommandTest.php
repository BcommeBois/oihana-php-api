<?php

namespace tests\oihana\api\commands\auth ;

use DI\Container;

use oihana\api\commands\auth\AuthZitadelSyncOAuthClientsCommand;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\commands\enums\ExitCode;
use oihana\zitadel\enums\ZitadelError;
use oihana\zitadel\enums\ZitadelOutput;
use oihana\zitadel\OAuthClientResolver;
use oihana\zitadel\ZitadelClient;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use RuntimeException;

use Symfony\Component\Console\Tester\CommandTester;

use xyz\oihana\schema\auth\OAuthClient;

/**
 * Tests of `auth:zitadel:sync:oauth-clients`, driven end to end through `execute()`.
 *
 * The Zitadel client is a real one whose transport (`requestRaw()`) answers from the test : the
 * applications come through the library's own `searchApplications()`, so a refusal of Zitadel reaches
 * the command the way it does in production. The resolver and the models record what they are asked.
 */
#[CoversClass( AuthZitadelSyncOAuthClientsCommand::class )]
final class AuthZitadelSyncOAuthClientsCommandTest extends TestCase
{
    /**
     * The container entry of the oauth_clients model : the command resolves it, and the resolver,
     * by name from its container.
     */
    private const string OAUTH_CLIENTS = 'fictionalOAuthClientsModel' ;

    /**
     * The container entry of the resolver.
     */
    private const string RESOLVER = 'fictionalOAuthClientResolver' ;

    /**
     * The container the command reads its oauth_clients model and its resolver from.
     */
    private Container $container ;

    /**
     * The clientIds the resolver was asked to forget, in order.
     *
     * @var array<int, string>
     */
    private array $forgotten = [] ;

    /**
     * The `update()` calls of the oauth_clients model, in order.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $clientUpdates = [] ;

    /**
     * The `update()` calls of the sessions model, in order.
     *
     * @var array<int, array<string, mixed>>
     */
    private array $sessionUpdates = [] ;

    /**
     * The applications the resolver was asked to write locally, in order.
     *
     * @var array<int, object>
     */
    private array $upserted = [] ;

    /**
     * A setup without Zitadel skips the sync without failing, so `auth:materialize` goes on.
     */
    public function testWithoutZitadelClientTheSyncIsSkipped() :void
    {
        [ $status , $output ] = $this->sync( [] ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'ZitadelClient is not configured — skipping sync.' , $output ) ;
    }

    public function testWithoutModelOrResolverTheCommandFails() :void
    {
        $this->container->set( self::OAUTH_CLIENTS , $this->oauthClients( [] ) ) ;

        [ $status , $output ] = $this->sync
        ([
            AuthZitadelSyncOAuthClientsCommand::ZITADEL_CLIENT      => $this->zitadel( $this->apps() ) ,
            AuthZitadelSyncOAuthClientsCommand::MODEL_OAUTH_CLIENTS => self::OAUTH_CLIENTS ,
        ]) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'OAuth clients model or resolver is not available.' , $output ) ;
    }

    /**
     * Every application carrying a clientId — OIDC or API — is written locally and forgotten by the
     * resolver ; an application without clientId is ignored.
     */
    public function testEveryApplicationWithAClientIdIsSynced() :void
    {
        [ $status , $output ] = $this->sync( $this->init( $this->apps() , [] ) ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;

        $this->assertEquals
        (
            [
                (object)
                [
                    OAuthClient::APP_ID    => '330000000000000001' ,
                    OAuthClient::CLIENT_ID => '330000000000000101@fictional' ,
                    Schema::NAME           => 'fictional-app' ,
                    Schema::DESCRIPTION    => null ,
                    Schema::ACTIVE         => true ,
                ] ,
                (object)
                [
                    OAuthClient::APP_ID    => '330000000000000002' ,
                    OAuthClient::CLIENT_ID => '330000000000000102@fictional' ,
                    Schema::NAME           => 'fictional-robot' ,
                    Schema::DESCRIPTION    => null ,
                    Schema::ACTIVE         => false ,
                ] ,
            ] ,
            $this->upserted
        ) ;

        $this->assertSame( [ '330000000000000101@fictional' , '330000000000000102@fictional' ] , $this->forgotten ) ;
        $this->assertStringContainsString( '✓ Synced fictional-app (330000000000000101@fictional)' , $output ) ;
        $this->assertStringContainsString( '✓ 2 app(s) synced' , $output ) ;
        $this->assertStringContainsString( 'Zitadel apps synchronized!' , $output ) ;
    }

    /**
     * Only an active local row whose clientId Zitadel no longer returns is deactivated — kept, flagged
     * inactive, and forgotten by the resolver.
     */
    public function testAnActiveRowMissingFromZitadelIsDeactivated() :void
    {
        $rows =
        [
            (object) [ Schema::_KEY => '100001' , 'clientId' => '330000000000000101@fictional' , Schema::NAME => 'fictional-app'     , Schema::ACTIVE => true  ] ,
            (object) [ Schema::_KEY => '100002' , 'clientId' => '330000000000000109@fictional' , Schema::NAME => 'fictional-legacy'  , Schema::ACTIVE => true  ] ,
            (object) [ Schema::_KEY => '100003' , 'clientId' => '330000000000000110@fictional' , Schema::NAME => 'fictional-retired' , Schema::ACTIVE => false ] ,
            (object) [ Schema::_KEY => '100004' , 'clientId' => '330000000000000111@fictional' , Schema::NAME => 'fictional-unknown' ] ,
            (object) [ Schema::_KEY => '100005' , Schema::NAME => 'fictional-without-client' , Schema::ACTIVE => true ] ,
        ] ;

        [ $status , $output ] = $this->sync( $this->init( $this->apps() , $rows ) ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertCount( 1 , $this->clientUpdates ) ;
        $this->assertSame( Schema::_KEY , $this->clientUpdates[ 0 ][ Arango::KEY   ] ) ;
        $this->assertSame( '100002'     , $this->clientUpdates[ 0 ][ Arango::VALUE ] ) ;
        $this->assertFalse( $this->clientUpdates[ 0 ][ Arango::DOC ][ Schema::ACTIVE ] ) ;
        $this->assertArrayHasKey( Schema::MODIFIED , $this->clientUpdates[ 0 ][ Arango::DOC ] ) ;
        $this->assertContains( '330000000000000109@fictional' , $this->forgotten ) ;
        $this->assertStringContainsString( '✓ Deactivated fictional-legacy (330000000000000109@fictional)' , $output ) ;
        $this->assertStringContainsString( '✓ 1 row(s) deactivated' , $output ) ;
    }

    /**
     * An empty answer of Zitadel deactivates nothing.
     */
    public function testNoApplicationReturnedDeactivatesNothing() :void
    {
        [ $status , $output ] = $this->sync( $this->init( [] , $this->activeRows() ) ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'No application returned by Zitadel' , $output ) ;
        $this->assertStringContainsString( 'Zitadel returned no app, skipping deactivation to avoid mass flip' , $output ) ;
        $this->assertSame( [] , $this->upserted ) ;
        $this->assertSame( [] , $this->clientUpdates ) ;
    }

    /**
     * A listing Zitadel refuses fails the command before any write : the local rows are neither
     * synchronized nor taken for gone.
     */
    public function testAListingRefusedByZitadelFailsAndWritesNothing() :void
    {
        [ $status , $output ] = $this->sync( $this->init( null , $this->activeRows() ) ) ;

        $this->assertSame( ExitCode::FAILURE , $status ) ;
        $this->assertStringContainsString( 'Zitadel refused the listing of the applications — nothing synchronized, nothing deactivated : Zitadel refused POST' , $output ) ;
        $this->assertStringNotContainsString( 'Zitadel apps synchronized!' , $output ) ;
        $this->assertSame( [] , $this->upserted ) ;
        $this->assertSame( [] , $this->clientUpdates ) ;
        $this->assertSame( [] , $this->forgotten ) ;
    }

    /**
     * Applications that all lack a clientId leave nothing seen, so nothing is deactivated.
     */
    public function testApplicationsWithoutClientIdDeactivateNothing() :void
    {
        [ , $output ] = $this->sync( $this->init( [ (object) [ 'id' => '330000000000000003' , 'name' => 'fictional-saml' ] ] , $this->activeRows() ) ) ;

        $this->assertStringContainsString( '✓ 0 app(s) synced' , $output ) ;
        $this->assertStringContainsString( 'skipping deactivation to avoid mass flip' , $output ) ;
        $this->assertSame( [] , $this->clientUpdates ) ;
    }

    public function testAFailingDeactivationPassIsReported() :void
    {
        $model = $this->getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'list' , 'update' ] )->getStub() ;
        $model->method( 'list' )->willThrowException( new RuntimeException( 'fictional database failure' ) ) ;

        $init = $this->init( $this->apps() , [] ) ;
        $this->container->set( self::OAUTH_CLIENTS , $model ) ;

        [ , $output ] = $this->sync( $init ) ;

        $this->assertStringContainsString( '✗ Deactivation pass failed: fictional database failure' , $output ) ;
    }

    /**
     * The backfill writes the application's current name on the sessions that do not carry it — none
     * yet, or a former one —, and leaves alone the sessions already carrying it, those without clientId
     * and those of an unknown application.
     */
    public function testTheBackfillNamesTheSessionsOfAKnownApplication() :void
    {
        $sessions =
        [
            (object) [ Schema::_KEY => '100011' , 'clientId' => '330000000000000101@fictional' ] ,
            (object) [ Schema::_KEY => '100012' , 'clientId' => '330000000000000101@fictional' , Schema::NAME => 'fictional-app'     ] ,
            (object) [ Schema::_KEY => '100013' , 'clientId' => '330000000000000102@fictional' , Schema::NAME => 'fictional-old-name' ] ,
            (object) [ Schema::_KEY => '100014' , 'clientId' => '330000000000000199@fictional' ] ,
            (object) [ Schema::_KEY => '100015' ] ,
        ] ;

        [ $status , $output ] = $this->sync( $this->init( $this->apps() , [] , $this->sessions( $sessions ) ) , $this->backfill() ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertSame( [ '100011' , '100013' ] , array_column( $this->sessionUpdates , Arango::VALUE ) ) ;
        $this->assertSame( 'fictional-app'   , $this->sessionUpdates[ 0 ][ Arango::DOC ][ Schema::NAME ] ) ;
        $this->assertSame( 'fictional-robot' , $this->sessionUpdates[ 1 ][ Arango::DOC ][ Schema::NAME ] ) ;
        $this->assertArrayHasKey( Schema::MODIFIED , $this->sessionUpdates[ 0 ][ Arango::DOC ] ) ;
        $this->assertStringContainsString( '✓ Updated 2 session(s), skipped 3' , $output ) ;
    }

    public function testTheBackfillWithoutSessionsModelIsSkipped() :void
    {
        [ $status , $output ] = $this->sync( $this->init( $this->apps() , [] ) , $this->backfill() ) ;

        $this->assertSame( ExitCode::SUCCESS , $status ) ;
        $this->assertStringContainsString( 'Sessions model unavailable, skipping backfill' , $output ) ;
    }

    /**
     * Applications without a name give the backfill nothing to write.
     */
    public function testTheBackfillWithoutAnyNameIsSkipped() :void
    {
        $apps = [ (object) [ 'id' => '330000000000000001' , 'state' => ZitadelClient::APP_STATE_ACTIVE , 'oidcConfig' => (object) [ 'clientId' => '330000000000000101@fictional' ] ] ] ;

        [ , $output ] = $this->sync( $this->init( $apps , [] , $this->sessions( [ (object) [ Schema::_KEY => '100011' , 'clientId' => '330000000000000101@fictional' ] ] ) ) , $this->backfill() ) ;

        $this->assertStringContainsString( 'No resolvable app name, skipping backfill' , $output ) ;
        $this->assertSame( [] , $this->sessionUpdates ) ;
    }

    public function testAFailingBackfillIsReported() :void
    {
        $sessions = $this->getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'list' , 'update' ] )->getStub() ;
        $sessions->method( 'list' )->willThrowException( new RuntimeException( 'fictional database failure' ) ) ;

        [ , $output ] = $this->sync( $this->init( $this->apps() , [] , $sessions ) , $this->backfill() ) ;

        $this->assertStringContainsString( '✗ Backfill failed: fictional database failure' , $output ) ;
    }

    protected function setUp() :void
    {
        $this->container = new Container() ;
    }

    // ------------------------------------------------------------------ helpers

    /**
     * Two local rows still flagged active.
     *
     * @return array<int, object>
     */
    private function activeRows() :array
    {
        return
        [
            (object) [ Schema::_KEY => '100001' , 'clientId' => '330000000000000101@fictional' , Schema::NAME => 'fictional-app'   , Schema::ACTIVE => true ] ,
            (object) [ Schema::_KEY => '100002' , 'clientId' => '330000000000000102@fictional' , Schema::NAME => 'fictional-robot' , Schema::ACTIVE => true ] ,
        ] ;
    }

    /**
     * The applications of the Zitadel project : an active OIDC one, an inactive API one, and one
     * without clientId.
     *
     * @return array<int, object>
     */
    private function apps() :array
    {
        return
        [
            (object) [ 'id' => '330000000000000001' , 'name' => 'fictional-app'   , 'state' => ZitadelClient::APP_STATE_ACTIVE , 'oidcConfig' => (object) [ 'clientId' => '330000000000000101@fictional' ] ] ,
            (object) [ 'id' => '330000000000000002' , 'name' => 'fictional-robot' , 'state' => 'APP_STATE_INACTIVE'            , 'apiConfig'  => (object) [ 'clientId' => '330000000000000102@fictional' ] ] ,
            (object) [ 'id' => '330000000000000003' , 'name' => 'fictional-saml' ] ,
        ] ;
    }

    /**
     * The option that asks for the sessions backfill.
     *
     * @return array<string, bool>
     */
    private function backfill() :array
    {
        return [ '--' . AuthZitadelSyncOAuthClientsCommand::OPTION_BACKFILL => true ] ;
    }

    /**
     * Builds the dependencies of the command.
     *
     * @param array<int, object>|null $apps     The applications Zitadel returns, null when it refuses the listing.
     * @param array<int, object>      $rows     The rows of the local oauth_clients collection.
     * @param Documents|null          $sessions The sessions model, none by default.
     *
     * @return array<string, mixed>
     */
    private function init( ?array $apps , array $rows , ?Documents $sessions = null ) :array
    {
        $this->container->set( self::OAUTH_CLIENTS , $this->oauthClients( $rows ) ) ;
        $this->container->set( self::RESOLVER      , $this->resolver() ) ;

        return
        [
            AuthZitadelSyncOAuthClientsCommand::ZITADEL_CLIENT      => $this->zitadel( $apps ) ,
            AuthZitadelSyncOAuthClientsCommand::MODEL_OAUTH_CLIENTS => self::OAUTH_CLIENTS ,
            AuthZitadelSyncOAuthClientsCommand::RESOLVER            => self::RESOLVER ,
            AuthZitadelSyncOAuthClientsCommand::SESSIONS_MODEL      => $sessions ,
        ] ;
    }

    /**
     * An oauth_clients model listing the given rows and recording its updates.
     *
     * @param array<int, object> $rows
     */
    private function oauthClients( array $rows ) :Documents
    {
        $model = $this->getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'list' , 'update' ] )->getStub() ;

        $model->method( 'list'   )->willReturn( $rows ) ;
        $model->method( 'update' )->willReturnCallback( function( array $init ) :?object
        {
            $this->clientUpdates[] = $init ;
            return null ;
        }) ;

        return $model ;
    }

    /**
     * A resolver recording what it is asked to write and to forget.
     */
    private function resolver() :OAuthClientResolver
    {
        $resolver = $this->getStubBuilder( OAuthClientResolver::class )->disableOriginalConstructor()->onlyMethods( [ 'forget' , 'upsertLocal' ] )->getStub() ;

        $resolver->method( 'upsertLocal' )->willReturnCallback( function( object $app ) :void { $this->upserted[]  = $app      ; } ) ;
        $resolver->method( 'forget'      )->willReturnCallback( function( string $clientId ) :void { $this->forgotten[] = $clientId ; } ) ;

        return $resolver ;
    }

    /**
     * A sessions model listing the given sessions and recording its updates.
     *
     * @param array<int, object> $rows
     */
    private function sessions( array $rows ) :Documents
    {
        $model = $this->getStubBuilder( Documents::class )->disableOriginalConstructor()->onlyMethods( [ 'list' , 'update' ] )->getStub() ;

        $model->method( 'list'   )->willReturn( $rows ) ;
        $model->method( 'update' )->willReturnCallback( function( array $init ) :?object
        {
            $this->sessionUpdates[] = $init ;
            return null ;
        }) ;

        return $model ;
    }

    /**
     * Runs the command, and returns its exit status with its output, the whitespace collapsed so a
     * line the console wrapped still reads as one.
     *
     * @param array<string, mixed> $init
     * @param array<string, mixed> $input
     *
     * @return array{ 0: int, 1: string }
     */
    private function sync( array $init , array $input = [] ) :array
    {
        $tester = new CommandTester( new AuthZitadelSyncOAuthClientsCommand( 'auth:zitadel:sync:oauth-clients' , $this->container , $init ) ) ;
        $status = $tester->execute( $input , [ 'interactive' => false ] ) ;

        return [ $status , (string) preg_replace( '/\s+/' , ' ' , $tester->getDisplay() ) ] ;
    }

    /**
     * A real Zitadel client whose transport answers from the test.
     *
     * @param array<int, object>|null $apps The applications of the project, null when Zitadel refuses the listing.
     */
    private function zitadel( ?array $apps ) :ZitadelClient
    {
        $client = $this->getStubBuilder( ZitadelClient::class )
                       ->setConstructorArgs( [ 'https://auth.example.com' , '300000000000000001' , [] ] )
                       ->onlyMethods( [ 'requestRaw' ] )
                       ->getStub() ;

        $client->method( 'requestRaw' )->willReturn
        (
            $apps === null
                ? ZitadelOutput::failure( ZitadelError::HTTP_ERROR , 503 )
                : ZitadelOutput::success( 200 , (object) [ 'result' => $apps ] )
        ) ;

        return $client ;
    }
}
